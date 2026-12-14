<?php

namespace App\Http\Controllers\App;

use App\Actions\LeadWorkflow;
use App\Enums\LeadEventType;
use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LostReason;
use App\Models\Person;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Property;
use App\Models\SecurityEvent;
use App\Models\TenantUser;
use App\Support\Money;
use App\Support\Phone;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * CRM: funil, lead e linha do tempo. A lista e o kanban já saem filtrados por
 * Lead::visibleTo; cada lead é resolvido por UUID no tenant e passa pela LeadPolicy.
 * Etapa, motivo de perda, origem, imóvel, pessoa e responsável são buscados pelo
 * identificador DENTRO do tenant: id de outra imobiliária vira erro de validação.
 */
class LeadController extends Controller
{
    public function __construct(private CurrentTenant $context, private LeadWorkflow $workflow) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Lead::class);

        $filters = $request->validate([
            'pipeline' => ['nullable', 'uuid'],
            'view' => ['nullable', Rule::in(['kanban', 'list'])],
            'q' => ['nullable', 'string', 'max:80'],
            'temperature' => ['nullable', Rule::in(array_keys(Lead::TEMPERATURES))],
            'status' => ['nullable', Rule::enum(LeadStatus::class)],
            'assignee' => ['nullable', 'uuid'],
        ]);

        $pipelines = Pipeline::orderByDesc('is_default')->orderBy('id')->get();
        $pipeline = $pipelines->firstWhere('uuid', $filters['pipeline'] ?? null) ?? $pipelines->first();
        $pipeline->load('stages');

        $isManager = $this->actor()->hasRole(Role::Owner, Role::Manager);
        $assigneeId = $isManager && ! empty($filters['assignee'])
            ? TenantUser::where('uuid', $filters['assignee'])->value('user_id')
            : null;

        $view = $filters['view'] ?? 'kanban';

        $query = Lead::visibleTo($this->actor())
            ->with(['person:id,uuid,name,phone', 'property:id,uuid,code', 'assignee:id,name', 'source:id,name'])
            ->where('pipeline_id', $pipeline->id)
            ->when($filters['q'] ?? null, function ($q, string $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $digits = preg_replace('/\D/', '', $term);
                $q->whereHas('person', fn ($p) => $p->where('name', 'like', $like)
                    ->when(strlen($digits) >= 4, fn ($p) => $p->orWhere('phone', 'like', '%'.$digits.'%')));
            })
            ->when($filters['temperature'] ?? null, fn ($q, $t) => $q->where('temperature', $t))
            ->when($assigneeId, fn ($q, $id) => $q->where('assigned_user_id', $id));

        if ($view === 'kanban') {
            // No kanban, ganhos e perdidos só dos últimos 30 dias, para o quadro não crescer sem fim.
            $leads = $query->where(fn ($q) => $q->whereIn('status', LeadStatus::openValues())
                ->orWhere('updated_at', '>=', now()->subDays(30)))
                ->orderByDesc('last_activity_at')->limit(500)->get()->groupBy('stage_id');
        } else {
            $leads = $query->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
                ->with('stage:id,name')->orderByDesc('last_activity_at')->paginate(30)->withQueryString();
        }

        return view('app.leads.index', [
            'pipelines' => $pipelines,
            'pipeline' => $pipeline,
            'leads' => $leads,
            'view' => $view,
            'filters' => $filters,
            'isManager' => $isManager,
            'members' => $isManager ? $this->assignableMembers() : collect(),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Lead::class);

        $isManager = $this->actor()->hasRole(Role::Owner, Role::Manager);

        return view('app.leads.create', [
            'pipelines' => Pipeline::orderByDesc('is_default')->get(),
            'sources' => LeadSource::orderBy('name')->get(),
            'properties' => Property::whereIn('status', ['available', 'reserved'])->orderBy('code')->get(['id', 'uuid', 'code', 'title']),
            'people' => Person::visibleTo($this->actor())->orderBy('name')->limit(500)->get(['id', 'uuid', 'name']),
            'members' => $isManager ? $this->assignableMembers() : collect(),
            'isManager' => $isManager,
            'preselectedProperty' => $request->query('imovel'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Lead::class);

        $request->merge(['phone' => Phone::normalize($request->input('phone'))]);

        $v = $request->validate([
            'person' => ['nullable', 'uuid'],
            'name' => ['required_without:person', 'nullable', 'string', 'min:2', 'max:160'],
            'phone' => ['required_without_all:person,email', 'nullable', 'regex:/^\+55\d{10,11}$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'pipeline' => ['required', 'uuid'],
            'source' => ['nullable', 'integer'],
            'property' => ['nullable', 'uuid'],
            'temperature' => ['required', Rule::in(array_keys(Lead::TEMPERATURES))],
            // "roleta" (padrão da gestão), "nenhum" ou o UUID de um membro.
            'assignee' => ['nullable', 'string', 'max:36'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], [
            'phone.regex' => 'Informe um telefone brasileiro com DDD.',
            'phone.required_without_all' => 'Informe telefone ou e-mail do contato.',
            'name.required_without' => 'Informe o nome do contato.',
        ]);

        $person = null;

        if (! empty($v['person'])) {
            $person = Person::visibleTo($this->actor())->where('uuid', $v['person'])->first()
                ?? throw ValidationException::withMessages(['person' => 'Contato não encontrado.']);
        }

        $pipeline = Pipeline::where('uuid', $v['pipeline'])->first()
            ?? throw ValidationException::withMessages(['pipeline' => 'Funil não encontrado.']);

        $sourceId = isset($v['source'])
            ? (LeadSource::whereKey($v['source'])->value('id') ?? throw ValidationException::withMessages(['source' => 'Origem não encontrada.']))
            : null;

        $property = $this->findProperty($v['property'] ?? null);

        // Só a gestão escolhe o responsável; corretor sempre fica com o lead que cria.
        $assignee = null;
        $distribute = false;

        if ($this->actor()->hasRole(Role::Owner, Role::Manager)) {
            $choice = $v['assignee'] ?? 'roleta';

            if ($choice === 'roleta' || $choice === '') {
                $distribute = true;
            } elseif ($choice !== 'nenhum') {
                $assignee = $this->findAssignable($choice);
            }
        }

        $lead = $this->workflow->create(
            $this->actor(),
            $person,
            ['name' => $v['name'] ?? null, 'phone' => $v['phone'] ?? null, 'email' => isset($v['email']) ? mb_strtolower($v['email']) : null],
            $pipeline,
            $sourceId,
            $property,
            $v['temperature'],
            $assignee,
            $v['note'] ?? null,
            $distribute,
        );

        $lead->load('assignee:id,name');

        return redirect()->route('app.leads.show', $lead)->with('status', $distribute
            ? ($lead->assignee ? 'Lead criado e enviado pela roleta para '.$lead->assignee->name.'.' : 'Lead criado. Ninguém disponível na roleta: ficou sem responsável.')
            : 'Lead criado.');
    }

    /** Roleta sob demanda (só gestão, garantido na rota e na policy). */
    public function distribute(Lead $lead): RedirectResponse
    {
        Gate::authorize('assign', $lead);

        $updated = $this->workflow->distribute($lead)->load('assignee:id,name');

        return back()->with('status', $updated->assignee && $updated->assigned_user_id !== $lead->assigned_user_id
            ? 'A roleta enviou o lead para '.$updated->assignee->name.'.'
            : 'Ninguém disponível na roleta além do responsável atual.');
    }

    public function show(Lead $lead): View
    {
        Gate::authorize('view', $lead);

        // Abrir o lead dá por lidos os avisos dele para quem abriu.
        app(\App\Actions\AgentAlerts::class)->markRead(auth()->id(), $lead->id);

        $lead->load([
            'person', 'pipeline.stages', 'stage', 'source', 'property', 'assignee', 'lostReason',
            'events.actor', 'visits.property', 'visits.user', 'proposals.property', 'proposals.createdBy',
            'tasks.user', 'conversations',
        ]);

        $isManager = $this->actor()->hasRole(Role::Owner, Role::Manager);

        return view('app.leads.show', [
            'lead' => $lead,
            'isManager' => $isManager,
            'members' => $isManager ? $this->assignableMembers() : collect(),
            'lostReasons' => LostReason::orderBy('position')->get(),
            'properties' => Property::whereIn('status', ['available', 'reserved'])->orderBy('code')->get(['id', 'uuid', 'code', 'title']),
            'matches' => $this->matches($lead),
            'deal' => $deal = \App\Models\Deal::where('lead_id', $lead->id)->latest('id')->first(),
            // Corretor vê só a própria parte; a divisão completa fica na tela de negócios.
            'myCommission' => $deal ? \App\Models\CommissionSplit::where('deal_id', $deal->id)->where('user_id', auth()->id())->sum('amount_cents') : null,
        ]);
    }

    public function update(Request $request, Lead $lead): RedirectResponse
    {
        Gate::authorize('update', $lead);

        $v = $request->validate([
            'temperature' => ['required', Rule::in(array_keys(Lead::TEMPERATURES))],
            'property' => ['nullable', 'uuid'],
            'qualification' => ['nullable', 'array:purpose,budget_max,bedrooms,regions,financing,urgency'],
            'qualification.purpose' => ['nullable', Rule::in(['sale', 'rent'])],
            'qualification.budget_max' => ['nullable', 'string', 'max:20', 'regex:'.Money::INPUT_REGEX],
            'qualification.bedrooms' => ['nullable', 'integer', 'min:0', 'max:20'],
            'qualification.regions' => ['nullable', 'string', 'max:200'],
            'qualification.financing' => ['nullable', 'boolean'],
            'qualification.urgency' => ['nullable', Rule::in(['now', '3m', '6m', 'later'])],
        ]);

        $property = $this->findProperty($v['property'] ?? null);
        $q = $v['qualification'] ?? [];

        $lead->temperature = $v['temperature'];
        $lead->property_id = $property?->id;
        $lead->qualification = array_filter([
            'purpose' => $q['purpose'] ?? null,
            'budget_max_cents' => Money::toCents($q['budget_max'] ?? null),
            'bedrooms' => isset($q['bedrooms']) ? (int) $q['bedrooms'] : null,
            'regions' => isset($q['regions']) ? trim($q['regions']) : null,
            'financing' => isset($q['financing']) ? (bool) $q['financing'] : null,
            'urgency' => $q['urgency'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');
        $lead->last_activity_at = now();
        $lead->save();

        \App\Models\LeadEvent::record($lead, LeadEventType::Updated, $request->user()->id);

        return back()->with('status', 'Qualificação salva.');
    }

    public function moveStage(Request $request, Lead $lead): RedirectResponse|JsonResponse
    {
        Gate::authorize('update', $lead);

        $uuid = $request->validate(['stage' => ['required', 'uuid']])['stage'];

        $stage = PipelineStage::where('uuid', $uuid)->where('pipeline_id', $lead->pipeline_id)->first()
            ?? throw ValidationException::withMessages(['stage' => 'Etapa não encontrada neste funil.']);

        $updated = $this->workflow->moveToStage($lead, $stage, $this->actor());

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'stage' => $stage->uuid, 'status' => $updated->status->value]);
        }

        return back()->with('status', 'Lead movido para '.$stage->name.'.');
    }

    public function assign(Request $request, Lead $lead): RedirectResponse
    {
        Gate::authorize('assign', $lead);

        $member = $this->findAssignable($request->validate(['assignee' => ['required', 'uuid']])['assignee']);

        $this->workflow->assign($lead, $member, $this->actor());

        return back()->with('status', 'Lead transferido para '.$member->user->name.'.');
    }

    public function lose(Request $request, Lead $lead): RedirectResponse
    {
        Gate::authorize('update', $lead);

        $v = $request->validate([
            'reason' => ['required', 'integer'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $reason = LostReason::whereKey($v['reason'])->first()
            ?? throw ValidationException::withMessages(['reason' => 'Motivo não encontrado.']);

        $this->workflow->lose($lead, $reason, $v['note'] ?? null, $this->actor());

        return back()->with('status', 'Lead marcado como perdido.');
    }

    public function reopen(Lead $lead): RedirectResponse
    {
        Gate::authorize('update', $lead);

        $this->workflow->reopen($lead, $this->actor());

        return back()->with('status', 'Lead reaberto.');
    }

    public function interact(Request $request, Lead $lead): RedirectResponse
    {
        Gate::authorize('update', $lead);

        $v = $request->validate([
            'type' => ['required', Rule::in(array_map(fn ($t) => $t->value, LeadEventType::manual()))],
            'body' => ['required', 'string', 'max:2000'],
        ]);

        $this->workflow->interact($lead, LeadEventType::from($v['type']), $v['body'], $this->actor());

        return back()->with('status', 'Registro adicionado à linha do tempo.');
    }

    public function destroy(Lead $lead): RedirectResponse
    {
        Gate::authorize('delete', $lead);

        $lead->delete();
        SecurityEvent::record('lead.deleted', null, ['lead' => $lead->uuid]);

        return redirect()->route('app.leads.index')->with('status', 'Lead excluído.');
    }

    /** Imóveis compatíveis com a qualificação (match simples por finalidade, quartos e orçamento). */
    private function matches(Lead $lead)
    {
        $q = $lead->qualification ?? [];

        if (! $q) {
            return collect();
        }

        $purpose = $q['purpose'] ?? null;
        $budget = $q['budget_max_cents'] ?? null;

        return Property::where('status', 'available')
            ->with('type:id,name')
            ->when($purpose === 'sale', fn ($p) => $p->whereIn('purpose', ['sale', 'sale_rent'])
                ->when($budget, fn ($p) => $p->where('sale_price_cents', '<=', (int) ($budget * 1.1))))
            ->when($purpose === 'rent', fn ($p) => $p->whereIn('purpose', ['rent', 'sale_rent'])
                ->when($budget, fn ($p) => $p->where('rent_price_cents', '<=', (int) ($budget * 1.1))))
            ->when($q['bedrooms'] ?? null, fn ($p, $b) => $p->where('bedrooms', '>=', $b))
            ->when($lead->property_id, fn ($p) => $p->whereKeyNot($lead->property_id))
            ->orderByDesc('highlight')->limit(6)->get();
    }

    private function findProperty(?string $uuid): ?Property
    {
        if (! $uuid) {
            return null;
        }

        return Property::where('uuid', $uuid)->first()
            ?? throw ValidationException::withMessages(['property' => 'Imóvel não encontrado.']);
    }

    private function findAssignable(string $uuid): TenantUser
    {
        return TenantUser::with('user')->where('uuid', $uuid)->where('is_active', true)
            ->whereIn('role', [Role::Owner->value, Role::Manager->value, Role::Agent->value])->first()
            ?? throw ValidationException::withMessages(['assignee' => 'Responsável não encontrado na equipe.']);
    }

    private function assignableMembers()
    {
        return TenantUser::with('user')->where('is_active', true)
            ->whereIn('role', [Role::Owner->value, Role::Manager->value, Role::Agent->value])->get();
    }

    private function actor(): TenantUser
    {
        return $this->context->membership();
    }
}
