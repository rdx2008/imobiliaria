<?php

namespace App\Support\Ai;

use App\Enums\PropertyStatus;
use App\Models\AiSession;
use App\Models\AiSetting;
use App\Models\Lead;
use App\Models\Property;
use App\Models\Task;
use App\Support\Money;
use Illuminate\Support\Str;

/**
 * Ferramentas que a IA pode chamar (S-43 a S-47).
 *
 * - Rodam no contexto da imobiliária (job com CurrentTenant::runAs). Nenhuma
 *   recebe tenant, usuário ou id interno do modelo.
 * - Devolvem só dados de imóvel disponível: nada de proprietário, endereço
 *   completo, chaves ou comissão, e nunca dados de outras pessoas.
 * - A única ferramenta com efeito cria uma tarefa para o corretor confirmar a
 *   visita; nada é apagado nem alterado.
 */
class AiTools
{
    public const CODE_PATTERN = '/\b[A-Z]{2}\d{4}\b/';

    private const MAX_RESULTS = 5;

    public function __construct(private AiSetting $settings, private AiSession $session, private Lead $lead) {}

    /** @return list<array<string, mixed>> */
    public function definitions(): array
    {
        $tools = [
            [
                'name' => 'search_properties',
                'description' => 'Busca imóveis disponíveis desta imobiliária. Use antes de citar qualquer imóvel. Devolve no máximo 5.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'purpose' => ['type' => 'string', 'enum' => ['sale', 'rent'], 'description' => 'sale = compra, rent = aluguel'],
                        'type' => ['type' => 'string', 'description' => 'Tipo, como apartamento, casa, terreno, sala'],
                        'neighborhood' => ['type' => 'string'],
                        'city' => ['type' => 'string'],
                        'max_price' => ['type' => 'number', 'description' => 'Valor máximo em reais'],
                        'min_bedrooms' => ['type' => 'integer'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_property',
                'description' => 'Detalhes de um imóvel pelo código (por exemplo AP0001).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['code' => ['type' => 'string']],
                    'required' => ['code'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'update_qualification',
                'description' => 'Registra o que o interessado procura, conforme ele for contando.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'purpose' => ['type' => 'string', 'enum' => ['sale', 'rent']],
                        'budget_max' => ['type' => 'number', 'description' => 'Orçamento máximo em reais'],
                        'neighborhoods' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'bedrooms' => ['type' => 'integer'],
                        'timeline' => ['type' => 'string', 'description' => 'Prazo para mudar ou comprar'],
                        'financing' => ['type' => 'boolean'],
                        'notes' => ['type' => 'string'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'handoff',
                'description' => 'Passa a conversa para um corretor humano. Use quando o interessado pedir, quando quiser negociar, ou quando você não puder ajudar.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['reason' => ['type' => 'string']],
                    'required' => ['reason'],
                    'additionalProperties' => false,
                ],
            ],
        ];

        if ($this->settings->may_schedule_visits) {
            $tools[] = [
                'name' => 'request_visit',
                'description' => 'Pede uma visita a um imóvel que você já mostrou. O corretor confirma o horário depois.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'code' => ['type' => 'string'],
                        'preferred_times' => ['type' => 'string', 'description' => 'Dias e horários que o interessado prefere'],
                    ],
                    'required' => ['code', 'preferred_times'],
                    'additionalProperties' => false,
                ],
            ];
        }

        return $tools;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function run(string $name, array $input): array
    {
        return match ($name) {
            'search_properties' => $this->search($input),
            'get_property' => $this->get((string) ($input['code'] ?? '')),
            'update_qualification' => $this->qualify($input),
            'request_visit' => $this->settings->may_schedule_visits
                ? $this->requestVisit((string) ($input['code'] ?? ''), (string) ($input['preferred_times'] ?? ''))
                : ['error' => 'Agendamento não permitido.'],
            'handoff' => ['ok' => true],
            default => ['error' => 'Ferramenta desconhecida.'],
        };
    }

    /** @param  array<string, mixed>  $f */
    private function search(array $f): array
    {
        $query = Property::with('type')->where('status', PropertyStatus::Available->value);

        if (in_array($f['purpose'] ?? null, ['sale', 'rent'], true)) {
            $query->whereIn('purpose', [$f['purpose'], 'sale_rent']);
        }

        if (! empty($f['type'])) {
            $term = Str::limit((string) $f['type'], 40, '');
            $query->whereHas('type', fn ($q) => $q->where('name', 'like', '%'.$term.'%'));
        }

        foreach (['neighborhood', 'city'] as $field) {
            if (! empty($f[$field])) {
                $query->where('address->'.$field, 'like', '%'.Str::limit((string) $f[$field], 60, '').'%');
            }
        }

        if (! empty($f['min_bedrooms'])) {
            $query->where('bedrooms', '>=', (int) $f['min_bedrooms']);
        }

        if (! empty($f['max_price']) && is_numeric($f['max_price'])) {
            $cents = (int) round((float) $f['max_price'] * 100);
            $column = ($f['purpose'] ?? 'sale') === 'rent' ? 'rent_price_cents' : 'sale_price_cents';
            $query->whereNotNull($column)->where($column, '<=', $cents);
        }

        $items = $query->orderByDesc('highlight')->latest('id')->limit(self::MAX_RESULTS)->get()
            ->map(fn (Property $p) => $this->present($p))->all();

        $this->remember(array_column($items, 'code'));

        return ['count' => count($items), 'properties' => $items];
    }

    private function get(string $code): array
    {
        $property = Property::with('type')->where('status', PropertyStatus::Available->value)
            ->where('code', Str::upper(Str::limit($code, 12, '')))->first();

        if (! $property) {
            return ['error' => 'Imóvel não encontrado ou indisponível.'];
        }

        $this->remember([$property->code]);

        return $this->present($property, withDescription: true);
    }

    /** @param  array<string, mixed>  $input */
    private function qualify(array $input): array
    {
        $allowed = ['purpose', 'budget_max', 'neighborhoods', 'bedrooms', 'timeline', 'financing', 'notes'];
        $clean = [];

        foreach (array_intersect_key($input, array_flip($allowed)) as $key => $value) {
            $clean[$key] = match (true) {
                is_array($value) => array_slice(array_map(fn ($v) => Str::limit((string) $v, 60, ''), $value), 0, 10),
                is_string($value) => Str::limit(self::mask($value), 300, ''),
                default => $value,
            };
        }

        $this->session->qualification = array_merge($this->session->qualification ?? [], $clean);
        $this->session->save();

        return ['ok' => true];
    }

    private function requestVisit(string $code, string $times): array
    {
        $code = Str::upper(Str::limit($code, 12, ''));

        // Só imóvel que a própria IA mostrou nesta sessão (S-47).
        if (! in_array($code, $this->session->shown_codes ?? [], true)) {
            return ['error' => 'Mostre o imóvel com search_properties ou get_property antes de pedir a visita.'];
        }

        $property = Property::where('code', $code)->where('status', PropertyStatus::Available->value)->first();

        if (! $property) {
            return ['error' => 'Imóvel indisponível.'];
        }

        if ($this->lead->assigned_user_id) {
            $task = new Task([
                'title' => Str::limit('Confirmar visita pedida pela IA: '.$code.' ('.self::mask($times).')', 160, ''),
                'type' => 'visit',
                'due_at' => now()->addHour(),
            ]);
            $task->lead_id = $this->lead->id;
            $task->property_id = $property->id;
            $task->user_id = $this->lead->assigned_user_id;
            $task->save();
        }

        $this->qualify(['notes' => 'Quer visitar '.$code.': '.$times]);

        return ['ok' => true, 'message' => 'Pedido registrado. O corretor vai confirmar o horário.'];
    }

    /** @return array<string, mixed> */
    private function present(Property $p, bool $withDescription = false): array
    {
        $a = $p->address ?? [];
        $data = [
            'code' => $p->code,
            'title' => $p->title,
            'type' => $p->type?->name,
            'purpose' => $p->purpose->value,
            'neighborhood' => $a['neighborhood'] ?? null,
            'city' => $a['city'] ?? null,
            'bedrooms' => $p->bedrooms,
            'suites' => $p->suites,
            'parking' => $p->parking,
            'area_m2' => $p->area_useful ? (float) $p->area_useful : null,
        ];

        if ($this->settings->may_quote_prices) {
            $data['sale_price'] = $p->sale_price_cents ? Money::format($p->sale_price_cents) : null;
            $data['rent_price'] = $p->rent_price_cents ? Money::format($p->rent_price_cents) : null;
            $data['condo_fee'] = $p->condo_fee_cents ? Money::format($p->condo_fee_cents) : null;
        }

        if ($withDescription && $p->description) {
            $data['description'] = Str::limit(strip_tags($p->description), 600);
        }

        return array_filter($data, fn ($v) => $v !== null);
    }

    /** @param  list<string>  $codes */
    private function remember(array $codes): void
    {
        $this->session->shown_codes = array_values(array_unique(array_merge($this->session->shown_codes ?? [], $codes)));
        $this->session->save();
    }

    /** Mascara sequências longas de dígitos (telefone, documento) em logs e notas (S-50). */
    public static function mask(string $text): string
    {
        return (string) preg_replace('/(?<![A-Z])\d[\d .-]{6,}\d|(?<![A-Z\d])\d{4,}/', '****', $text);
    }
}
