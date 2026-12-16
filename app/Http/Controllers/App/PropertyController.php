<?php

namespace App\Http\Controllers\App;

use App\Actions\ChangePropertyStatus;
use App\Actions\DescribeProperty;
use App\Actions\SaveProperty;
use App\Enums\PropertyPurpose;
use App\Enums\PropertyStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Models\Property;
use App\Models\PropertyType;
use App\Models\SecurityEvent;
use App\Models\TenantUser;
use App\Support\Ai\AiUnavailableException;
use App\Support\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Imóveis. Camadas: rota (auth + tenant), policy (PropertyPolicy) e actions
 * transacionais. Imóvel é resolvido por UUID dentro do tenant: UUID alheio = 404.
 */
class PropertyController extends Controller
{
    public const UFS = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];

    public function __construct(private CurrentTenant $context) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Property::class);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'status' => ['nullable', Rule::enum(PropertyStatus::class)],
            'purpose' => ['nullable', Rule::enum(PropertyPurpose::class)],
            'type' => ['nullable', 'integer', 'exists:property_types,id'],
            'mine' => ['nullable', 'boolean'],
        ]);

        $properties = Property::query()
            ->with(['type', 'capturedBy', 'photos' => fn ($q) => $q->where('is_cover', true)])
            ->when($filters['q'] ?? null, function ($query, string $term) {
                // Bindings sempre (S-24): o termo nunca entra cru no SQL.
                $like = '%'.addcslashes($term, '%_\\').'%';
                $query->where(fn ($q) => $q->where('code', 'like', $like)
                    ->orWhere('title', 'like', $like)
                    ->orWhere('address->neighborhood', 'like', $like)
                    ->orWhere('address->city', 'like', $like));
            })
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s), fn ($q) => $q->where('status', '!=', PropertyStatus::Archived->value))
            ->when($filters['purpose'] ?? null, fn ($q, $p) => $q->where('purpose', $p))
            ->when($filters['type'] ?? null, fn ($q, $t) => $q->where('type_id', $t))
            ->when($filters['mine'] ?? false, fn ($q) => $q->where('captured_by_user_id', $request->user()->id))
            ->latest('updated_at')
            ->paginate(20)
            ->withQueryString();

        return view('app.properties.index', [
            'properties' => $properties,
            'filters' => $filters,
            'types' => PropertyType::orderBy('name')->get(),
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', Property::class);

        return view('app.properties.form', $this->formData(new Property([
            'purpose' => PropertyPurpose::Sale,
            'show_address_level' => 'neighborhood',
            'address' => [],
        ])));
    }

    public function store(Request $request, SaveProperty $save): RedirectResponse
    {
        Gate::authorize('create', Property::class);

        [$data, $privileged, $ownerId] = $this->validated($request);

        $property = $save->create($data, $privileged, $ownerId, $this->context->membership());

        return redirect()->route('app.properties.show', $property)
            ->with('status', 'Imóvel '.$property->code.' cadastrado como rascunho. Envie as fotos e publique quando estiver pronto.');
    }

    public function show(Property $property): View
    {
        Gate::authorize('view', $property);

        $property->load(['type', 'capturedBy', 'photos', 'priceHistory.changedBy']);
        $canSeeOwner = Gate::allows('viewOwner', $property);

        if ($canSeeOwner) {
            $property->load('ownerPerson');
        }

        return view('app.properties.show', [
            'property' => $property,
            'canSeeOwner' => $canSeeOwner,
            'canUpdate' => Gate::allows('update', $property),
            'canDelete' => Gate::allows('delete', $property),
            'actions' => collect($property->status->availableActions())
                ->filter(fn ($action) => Gate::allows('changeStatus', [$property, $action]))
                ->values(),
        ]);
    }

    public function edit(Property $property): View
    {
        Gate::authorize('update', $property);

        $property->load('ownerPerson');

        return view('app.properties.form', $this->formData($property));
    }

    public function update(Request $request, Property $property, SaveProperty $save): RedirectResponse
    {
        Gate::authorize('update', $property);

        [$data, $privileged, $ownerId] = $this->validated($request, $property);

        $save->update($property, $data, $privileged, $ownerId, $this->context->membership(), $request->input('price_change_reason'));

        return redirect()->route('app.properties.show', $property)->with('status', 'Imóvel atualizado.');
    }

    /**
     * Sugere uma descrição com IA a partir do formulário de edição, sem salvar nada:
     * volta ao formulário com o que a pessoa já tinha digitado e a sugestão no campo.
     */
    public function describe(Request $request, Property $property, DescribeProperty $describe): RedirectResponse
    {
        Gate::authorize('update', $property);

        $back = redirect()->route('app.properties.edit', $property);
        // Devolve ao formulário só os campos dele (nada de _token/_method nem chaves inventadas).
        $fields = ['title', 'purpose', 'type_id', 'sale_price', 'rent_price', 'condo_fee', 'iptu', 'area_total', 'area_useful',
            'bedrooms', 'suites', 'bathrooms', 'parking', 'floor', 'features', 'description', 'address', 'latitude', 'longitude',
            'show_address_level', 'exclusivity_until', 'keys_location', 'published_on_site', 'owner_person', 'price_change_reason',
            'captured_by', 'commission_percent', 'highlight'];
        $input = $request->only($fields);

        try {
            $text = $describe->generate($describe->facts($property, $input));
        } catch (AiUnavailableException) {
            return $back->withInput($input)->with('warning', 'Não foi possível gerar a descrição agora. Tente de novo em instantes ou escreva manualmente.');
        }

        SecurityEvent::record('property.description_generated', null, ['property' => $property->uuid]);

        return $back->withInput(['description' => $text] + $input)
            ->with('status', 'Descrição sugerida pela IA. Revise o texto e clique em Salvar alterações para usá-la.');
    }

    public function changeStatus(Request $request, Property $property, ChangePropertyStatus $change): RedirectResponse
    {
        $action = (string) $request->validate([
            'action' => ['required', Rule::in(array_keys(PropertyStatus::transitions()))],
        ])['action'];

        Gate::authorize('changeStatus', [$property, $action]);

        $updated = $change->handle($property, $action);

        return back()->with('status', 'Situação alterada para '.$updated->status->label().'.');
    }

    public function destroy(Property $property): RedirectResponse
    {
        Gate::authorize('delete', $property);

        $property->delete();
        SecurityEvent::record('property.deleted', null, ['property' => $property->uuid, 'code' => $property->code]);

        return redirect()->route('app.properties.index')->with('status', 'Imóvel '.$property->code.' excluído.');
    }

    /**
     * Valida e separa os dados em três grupos. Campos privilegiados enviados por
     * quem não pode defini-los são descartados (S-20), nunca aplicados.
     *
     * @return array{0: array, 1: array, 2: ?int}
     */
    private function validated(Request $request, ?Property $property = null): array
    {
        $moneyRule = ['nullable', 'string', 'max:20', 'regex:'.Money::INPUT_REGEX];

        $v = $request->validate([
            'title' => ['required', 'string', 'min:5', 'max:160'],
            'purpose' => ['required', Rule::enum(PropertyPurpose::class)],
            'type_id' => ['required', 'integer', 'exists:property_types,id'],
            'sale_price' => $moneyRule,
            'rent_price' => $moneyRule,
            'condo_fee' => $moneyRule,
            'iptu' => $moneyRule,
            'area_total' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'area_useful' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'bedrooms' => ['nullable', 'integer', 'min:0', 'max:99'],
            'suites' => ['nullable', 'integer', 'min:0', 'max:99'],
            'bathrooms' => ['nullable', 'integer', 'min:0', 'max:99'],
            'parking' => ['nullable', 'integer', 'min:0', 'max:99'],
            'floor' => ['nullable', 'integer', 'min:0', 'max:300'],
            'features' => ['nullable', 'array', 'max:'.count(Property::FEATURES)],
            'features.*' => ['string', Rule::in(array_keys(Property::FEATURES))],
            'description' => ['nullable', 'string', 'max:5000'],
            'address' => ['required', 'array:street,number,complement,neighborhood,city,state,zip'],
            'address.street' => ['nullable', 'string', 'max:160'],
            'address.number' => ['nullable', 'string', 'max:20'],
            'address.complement' => ['nullable', 'string', 'max:80'],
            'address.neighborhood' => ['required', 'string', 'max:80'],
            'address.city' => ['required', 'string', 'max:80'],
            'address.state' => ['required', Rule::in(self::UFS)],
            'address.zip' => ['nullable', 'regex:/^\d{5}-?\d{3}$/'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'show_address_level' => ['required', Rule::in(['full', 'street', 'neighborhood'])],
            'exclusivity_until' => ['nullable', 'date'],
            'keys_location' => ['nullable', 'string', 'max:120'],
            'published_on_site' => ['nullable', 'boolean'],
            'owner_person' => ['nullable', 'uuid'],
            'price_change_reason' => ['nullable', 'string', 'max:200'],
            // Privilegiados: validados sempre, aplicados só para dono e gestor.
            'captured_by' => ['nullable', 'uuid'],
            'commission_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'highlight' => ['nullable', 'boolean'],
        ]);

        $purpose = PropertyPurpose::from($v['purpose']);

        $data = [
            'title' => $v['title'],
            'purpose' => $purpose,
            'type_id' => (int) $v['type_id'],
            'sale_price_cents' => $purpose->forSale() ? Money::toCents($v['sale_price'] ?? null) : null,
            'rent_price_cents' => $purpose->forRent() ? Money::toCents($v['rent_price'] ?? null) : null,
            'condo_fee_cents' => Money::toCents($v['condo_fee'] ?? null),
            'iptu_cents' => Money::toCents($v['iptu'] ?? null),
            'area_total' => $v['area_total'] ?? null,
            'area_useful' => $v['area_useful'] ?? null,
            'bedrooms' => (int) ($v['bedrooms'] ?? 0),
            'suites' => (int) ($v['suites'] ?? 0),
            'bathrooms' => (int) ($v['bathrooms'] ?? 0),
            'parking' => (int) ($v['parking'] ?? 0),
            'floor' => $v['floor'] ?? null,
            'features' => array_values(array_unique($v['features'] ?? [])),
            'description' => $v['description'] ?? null,
            'address' => array_map(fn ($value) => is_string($value) ? trim($value) : $value, array_filter($v['address'], fn ($value) => $value !== null && $value !== '')),
            'latitude' => $v['latitude'] ?? null,
            'longitude' => $v['longitude'] ?? null,
            'show_address_level' => $v['show_address_level'],
            'exclusivity_until' => $v['exclusivity_until'] ?? null,
            'keys_location' => $v['keys_location'] ?? null,
            'published_on_site' => $request->boolean('published_on_site'),
        ];

        $ownerId = $this->resolveOwner($v['owner_person'] ?? null, $property);

        $privileged = [];

        if (Gate::allows('managePrivileged', Property::class)) {
            $privileged = [
                'commission_percent' => $v['commission_percent'] ?? null,
                'highlight' => $request->boolean('highlight'),
            ];

            if (! empty($v['captured_by'])) {
                $privileged['captured_by_user_id'] = $this->resolveCaptor($v['captured_by']);
            }
        }

        return [$data, $privileged, $ownerId];
    }

    /** Proprietário só pode ser uma pessoa visível ao usuário, na mesma imobiliária. */
    private function resolveOwner(?string $uuid, ?Property $property): ?int
    {
        if (! $uuid) {
            return null;
        }

        // Mantém o proprietário atual mesmo que o usuário não o enxergue (não é uma troca).
        if ($property?->ownerPerson?->uuid === $uuid) {
            return $property->owner_person_id;
        }

        $person = Person::visibleTo($this->context->membership())->where('uuid', $uuid)->first();

        if (! $person) {
            throw ValidationException::withMessages(['owner_person' => 'Proprietário não encontrado.']);
        }

        return $person->id;
    }

    private function resolveCaptor(string $uuid): int
    {
        $member = TenantUser::where('uuid', $uuid)
            ->where('is_active', true)
            ->whereIn('role', [Role::Owner->value, Role::Manager->value, Role::Agent->value])
            ->first();

        if (! $member) {
            throw ValidationException::withMessages(['captured_by' => 'Captador não encontrado na equipe.']);
        }

        return $member->user_id;
    }

    private function formData(Property $property): array
    {
        $actor = $this->context->membership();
        $privileged = Gate::allows('managePrivileged', Property::class);

        return [
            'property' => $property,
            'types' => PropertyType::orderBy('name')->get(),
            'owners' => Person::visibleTo($actor)->orderBy('name')->limit(500)->get(['id', 'uuid', 'name', 'phone']),
            'canManagePrivileged' => $privileged,
            'captors' => $privileged
                ? TenantUser::with('user')->where('is_active', true)
                    ->whereIn('role', [Role::Owner->value, Role::Manager->value, Role::Agent->value])->get()
                : collect(),
            'ufs' => self::UFS,
        ];
    }
}
