<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Regra da roleta. Avaliadas por prioridade (menor primeiro); a primeira cuja
 * condição e horário batem e que tenha alguém disponível decide o responsável.
 *
 * conditions: {purposes[], source_kinds[], property_type_ids[], price_min_cents, price_max_cents, neighborhoods[]}
 * schedule:   {days: [1..7 ISO], start: "08:00", end: "18:00"} ou null (sempre)
 */
class LeadDistributionRule extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    public const STRATEGIES = [
        'round_robin' => 'Rodízio (quem recebeu há mais tempo)',
        'weighted' => 'Sorteio por peso',
        'least_open' => 'Quem tem menos leads em aberto',
        'fixed_user' => 'Primeiro disponível da lista',
    ];

    public const SOURCE_KINDS = [
        'portal' => 'Portais', 'site' => 'Site', 'whatsapp' => 'WhatsApp', 'social' => 'Redes sociais',
        'referral' => 'Indicação', 'manual' => 'Manual', 'import' => 'Importação',
    ];

    protected function casts(): array
    {
        return [
            'conditions' => 'array',
            'target_user_ids' => 'array',
            'schedule' => 'array',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (LeadDistributionRule $r) => $r->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function isInSchedule(CarbonInterface $at): bool
    {
        $s = $this->schedule;

        if (! $s) {
            return true;
        }

        if (! empty($s['days']) && ! in_array($at->isoWeekday(), array_map('intval', $s['days']), true)) {
            return false;
        }

        $time = $at->format('H:i');

        return (empty($s['start']) || $time >= $s['start']) && (empty($s['end']) || $time < $s['end']);
    }

    public function matches(Lead $lead): bool
    {
        $c = $this->conditions ?? [];

        if (! empty($c['purposes']) && ! in_array($lead->pipeline?->purpose, $c['purposes'], true)) {
            return false;
        }

        if (! empty($c['source_kinds']) && ! in_array($lead->source?->kind, $c['source_kinds'], true)) {
            return false;
        }

        $property = $lead->property;
        $needsProperty = ! empty($c['property_type_ids']) || isset($c['price_min_cents']) || isset($c['price_max_cents']) || ! empty($c['neighborhoods']);

        if ($needsProperty && ! $property) {
            return false;
        }

        if (! empty($c['property_type_ids']) && ! in_array($property->type_id, array_map('intval', $c['property_type_ids']), true)) {
            return false;
        }

        if (isset($c['price_min_cents']) || isset($c['price_max_cents'])) {
            $price = $lead->pipeline?->purpose === 'rent' ? $property->rent_price_cents : $property->sale_price_cents;

            if ($price === null
                || (isset($c['price_min_cents']) && $price < $c['price_min_cents'])
                || (isset($c['price_max_cents']) && $price > $c['price_max_cents'])) {
                return false;
            }
        }

        if (! empty($c['neighborhoods'])) {
            $neighborhood = mb_strtolower(trim($property->address['neighborhood'] ?? ''));

            if (! in_array($neighborhood, array_map(fn ($n) => mb_strtolower(trim($n)), $c['neighborhoods']), true)) {
                return false;
            }
        }

        return true;
    }

    public function describe(): string
    {
        $c = $this->conditions ?? [];
        $parts = [];

        if (! empty($c['purposes'])) {
            $parts[] = implode(' ou ', array_map(fn ($p) => $p === 'rent' ? 'locação' : 'venda', $c['purposes']));
        }
        if (! empty($c['source_kinds'])) {
            $parts[] = 'origem '.implode(', ', array_map(fn ($k) => mb_strtolower(self::SOURCE_KINDS[$k] ?? $k), $c['source_kinds']));
        }
        if (! empty($c['neighborhoods'])) {
            $parts[] = 'bairros '.implode(', ', $c['neighborhoods']);
        }
        if (isset($c['price_min_cents']) || isset($c['price_max_cents'])) {
            $parts[] = 'preço '.(isset($c['price_min_cents']) ? 'a partir de '.\App\Support\Money::format($c['price_min_cents']) : '')
                .(isset($c['price_min_cents'], $c['price_max_cents']) ? ' ' : '')
                .(isset($c['price_max_cents']) ? 'até '.\App\Support\Money::format($c['price_max_cents']) : '');
        }
        if (! empty($c['property_type_ids'])) {
            $parts[] = count($c['property_type_ids']).' tipo(s) de imóvel';
        }

        return $parts ? implode(' · ', $parts) : 'Qualquer lead';
    }
}
