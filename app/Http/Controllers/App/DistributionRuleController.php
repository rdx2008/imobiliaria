<?php

namespace App\Http\Controllers\App;

use App\Actions\LeadDistributor;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadDistributionRule;
use App\Models\LeadSource;
use App\Models\Pipeline;
use App\Models\Property;
use App\Models\PropertyType;
use App\Models\SecurityEvent;
use App\Models\TenantUser;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Regras da roleta (só dono e gestor, garantido na rota). Membros-alvo são
 * informados por UUID e convertidos para usuários DA imobiliária: UUID alheio
 * é recusado. O simulador só lê: nada é gravado.
 */
class DistributionRuleController extends Controller
{
    public function index(Request $request, LeadDistributor $distributor): View
    {
        $rules = LeadDistributionRule::orderBy('priority')->orderBy('id')->get();
        $members = TenantUser::with('user')->where('is_active', true)
            ->whereIn('role', [Role::Owner->value, Role::Manager->value, Role::Agent->value])->get();

        $simulation = null;

        if ($request->boolean('simular')) {
            $simulation = $this->simulate($request, $distributor);
        }

        $editing = $request->query('editar') ? $rules->firstWhere('uuid', $request->query('editar')) : null;

        return view('app.distribution.index', [
            'rules' => $rules,
            'editing' => $editing,
            'members' => $members,
            'membersByUser' => $members->keyBy('user_id'),
            'types' => PropertyType::orderBy('name')->get(),
            'pipelines' => Pipeline::orderByDesc('is_default')->get(),
            'sources' => LeadSource::orderBy('name')->get(),
            'properties' => Property::whereIn('status', ['available', 'reserved'])->orderBy('code')->get(['id', 'uuid', 'code', 'title']),
            'simulation' => $simulation,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $rule = new LeadDistributionRule;
        $this->fill($rule, $request);
        $rule->save();

        SecurityEvent::record('distribution.rule_created', null, ['rule' => $rule->uuid, 'name' => $rule->name]);

        return redirect()->route('app.distribution.index')->with('status', 'Regra criada.');
    }

    public function update(Request $request, LeadDistributionRule $rule): RedirectResponse
    {
        $this->fill($rule, $request);
        $rule->save();

        SecurityEvent::record('distribution.rule_updated', null, ['rule' => $rule->uuid, 'name' => $rule->name]);

        return redirect()->route('app.distribution.index')->with('status', 'Regra atualizada.');
    }

    public function toggle(LeadDistributionRule $rule): RedirectResponse
    {
        $rule->is_active = ! $rule->is_active;
        $rule->save();

        return back()->with('status', 'Regra '.($rule->is_active ? 'ativada' : 'pausada').'.');
    }

    public function destroy(LeadDistributionRule $rule): RedirectResponse
    {
        $rule->delete();
        SecurityEvent::record('distribution.rule_deleted', null, ['rule' => $rule->uuid, 'name' => $rule->name]);

        return back()->with('status', 'Regra excluída.');
    }

    private function fill(LeadDistributionRule $rule, Request $request): void
    {
        $money = ['nullable', 'string', 'max:20', 'regex:'.Money::INPUT_REGEX];

        $v = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'priority' => ['required', 'integer', 'between:1,999'],
            'strategy' => ['required', Rule::in(array_keys(LeadDistributionRule::STRATEGIES))],
            'sla_minutes' => ['required', 'integer', 'between:1,1440'],
            'purposes' => ['nullable', 'array'],
            'purposes.*' => [Rule::in(['sale', 'rent'])],
            'source_kinds' => ['nullable', 'array'],
            'source_kinds.*' => [Rule::in(array_keys(LeadDistributionRule::SOURCE_KINDS))],
            'property_type_ids' => ['nullable', 'array'],
            'property_type_ids.*' => ['integer', 'exists:property_types,id'],
            'neighborhoods' => ['nullable', 'string', 'max:300'],
            'price_min' => $money,
            'price_max' => $money,
            'targets' => ['nullable', 'array', 'max:100'],
            'targets.*' => ['uuid'],
            'days' => ['nullable', 'array'],
            'days.*' => ['integer', 'between:1,7'],
            'start' => ['nullable', 'date_format:H:i'],
            'end' => ['nullable', 'date_format:H:i', 'after:start'],
        ]);

        $targets = [];

        if (! empty($v['targets'])) {
            $members = TenantUser::whereIn('uuid', $v['targets'])->where('is_active', true)
                ->whereIn('role', [Role::Owner->value, Role::Manager->value, Role::Agent->value])
                ->pluck('user_id', 'uuid');

            if ($members->count() !== count(array_unique($v['targets']))) {
                throw ValidationException::withMessages(['targets' => 'Um dos membros escolhidos não está ativo na equipe.']);
            }

            // Mantém a ordem escolhida (importa na estratégia "primeiro disponível").
            $targets = array_values(array_map(fn ($uuid) => $members[$uuid], array_unique($v['targets'])));
        }

        if ($v['strategy'] === 'fixed_user' && ! $targets) {
            throw ValidationException::withMessages(['targets' => 'Escolha ao menos um membro para "primeiro disponível da lista".']);
        }

        $min = Money::toCents($v['price_min'] ?? null);
        $max = Money::toCents($v['price_max'] ?? null);

        if ($min !== null && $max !== null && $min > $max) {
            throw ValidationException::withMessages(['price_max' => 'O preço máximo precisa ser maior que o mínimo.']);
        }

        $neighborhoods = array_values(array_filter(array_map(
            fn ($n) => mb_substr(trim($n), 0, 80),
            explode(',', (string) ($v['neighborhoods'] ?? '')),
        )));

        $rule->name = $v['name'];
        $rule->priority = (int) $v['priority'];
        $rule->strategy = $v['strategy'];
        $rule->sla_minutes = (int) $v['sla_minutes'];
        $rule->target_user_ids = $targets ?: null;
        $rule->conditions = array_filter([
            'purposes' => array_values(array_unique($v['purposes'] ?? [])),
            'source_kinds' => array_values(array_unique($v['source_kinds'] ?? [])),
            'property_type_ids' => array_values(array_unique(array_map('intval', $v['property_type_ids'] ?? []))),
            'neighborhoods' => $neighborhoods,
            'price_min_cents' => $min,
            'price_max_cents' => $max,
        ], fn ($value) => $value !== null && $value !== []) ?: null;

        $schedule = array_filter([
            'days' => array_values(array_unique(array_map('intval', $v['days'] ?? []))),
            'start' => $v['start'] ?? null,
            'end' => $v['end'] ?? null,
        ], fn ($value) => $value !== null && $value !== []);

        $rule->schedule = $schedule ?: null;
    }

    /** Monta um lead em memória (não salvo) e pergunta à roleta quem receberia. */
    private function simulate(Request $request, LeadDistributor $distributor): array
    {
        $v = $request->validate([
            'sim_pipeline' => ['required', 'uuid'],
            'sim_source' => ['nullable', 'integer'],
            'sim_property' => ['nullable', 'uuid'],
            'sim_at' => ['nullable', 'date'],
        ]);

        $lead = new Lead;
        $lead->setRelation('pipeline', Pipeline::where('uuid', $v['sim_pipeline'])->first()
            ?? throw ValidationException::withMessages(['sim_pipeline' => 'Funil não encontrado.']));
        $lead->setRelation('source', isset($v['sim_source']) ? LeadSource::whereKey($v['sim_source'])->first() : null);
        $lead->setRelation('property', isset($v['sim_property']) ? Property::where('uuid', $v['sim_property'])->first() : null);

        $at = isset($v['sim_at']) ? Carbon::parse($v['sim_at']) : now();
        $choice = $distributor->pick($lead, [], $at);

        return $choice + ['at' => $at, 'input' => $v];
    }
}
