<?php

namespace App\Actions;

use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\LeadAssignment;
use App\Models\LeadDistributionRule;
use App\Models\TenantUser;
use Illuminate\Support\Collection;

/**
 * Decide quem recebe um lead. Não grava nada: devolve a escolha para o
 * LeadWorkflow, que aplica dentro da transação com lock na imobiliária.
 *
 * Elegível: membro ativo da imobiliária, com "recebe leads" ligado, papel de
 * dono, gestor ou corretor, e usuário ativo. Sem regra que bata, vale o rodízio
 * entre os corretores elegíveis.
 */
class LeadDistributor
{
    public const DEFAULT_SLA_MINUTES = 15;

    /**
     * @param  list<int>  $excludeUserIds  quem já teve o lead (redistribuição por SLA)
     * @return array{member: ?TenantUser, rule: ?LeadDistributionRule, sla_minutes: int}
     */
    public function pick(Lead $lead, array $excludeUserIds = [], ?\Carbon\CarbonInterface $at = null): array
    {
        $at ??= now();
        $lead->loadMissing(['pipeline', 'source', 'property']);

        $rules = LeadDistributionRule::where('is_active', true)->orderBy('priority')->orderBy('id')->get();

        foreach ($rules as $rule) {
            if (! $rule->matches($lead) || ! $rule->isInSchedule($at)) {
                continue;
            }

            // Sem lista na regra: só corretores. Dono e gestor recebem apenas se escolhidos na regra.
            $candidates = $this->eligible($rule->target_user_ids ?: null, $excludeUserIds);

            if (! $rule->target_user_ids) {
                $candidates = $candidates->filter(fn (TenantUser $m) => $m->hasRole(Role::Agent))->values();
            }

            if ($rule->strategy === 'fixed_user' && $rule->target_user_ids) {
                $order = array_flip(array_map('intval', $rule->target_user_ids));
                $candidates = $candidates->sortBy(fn (TenantUser $m) => $order[$m->user_id] ?? PHP_INT_MAX)->values();
            }

            if ($candidates->isNotEmpty()) {
                return ['member' => $this->choose($rule->strategy, $candidates), 'rule' => $rule, 'sla_minutes' => $rule->sla_minutes];
            }
        }

        // Sem regra aplicável: rodízio entre corretores elegíveis.
        $agents = $this->eligible(null, $excludeUserIds)->filter(fn (TenantUser $m) => $m->hasRole(Role::Agent))->values();

        return [
            'member' => $agents->isNotEmpty() ? $this->choose('round_robin', $agents) : null,
            'rule' => null,
            'sla_minutes' => self::DEFAULT_SLA_MINUTES,
        ];
    }

    /** @return Collection<int, TenantUser> */
    public function eligible(?array $userIds, array $excludeUserIds = []): Collection
    {
        return TenantUser::with('user')
            ->where('is_active', true)
            ->where('receives_leads', true)
            ->whereIn('role', [Role::Owner->value, Role::Manager->value, Role::Agent->value])
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->when($userIds, fn ($q) => $q->whereIn('user_id', array_map('intval', $userIds)))
            ->when($excludeUserIds, fn ($q) => $q->whereNotIn('user_id', $excludeUserIds))
            ->orderBy('id')
            ->get();
    }

    /** @param  Collection<int, TenantUser>  $candidates */
    private function choose(string $strategy, Collection $candidates): TenantUser
    {
        return match ($strategy) {
            'weighted' => $this->weighted($candidates),
            'least_open' => $this->leastOpen($candidates),
            'fixed_user' => $candidates->first(),
            default => $this->roundRobin($candidates),
        };
    }

    /** Quem recebeu lead há mais tempo (ou nunca recebeu) vem primeiro. */
    private function roundRobin(Collection $candidates): TenantUser
    {
        // Usa o id da atribuição (sempre crescente), não o horário: vários leads no
        // mesmo segundo empatariam no timestamp e repetiriam o mesmo corretor.
        $last = LeadAssignment::whereIn('user_id', $candidates->pluck('user_id'))
            ->selectRaw('user_id, max(id) as last_id')->groupBy('user_id')
            ->pluck('last_id', 'user_id');

        return $candidates->sortBy(fn (TenantUser $m) => [(int) ($last[$m->user_id] ?? 0), $m->id])->first();
    }

    private function weighted(Collection $candidates): TenantUser
    {
        $total = $candidates->sum(fn (TenantUser $m) => max(1, (int) $m->lead_weight));
        $ticket = random_int(1, $total);

        foreach ($candidates as $member) {
            $ticket -= max(1, (int) $member->lead_weight);

            if ($ticket <= 0) {
                return $member;
            }
        }

        return $candidates->last();
    }

    private function leastOpen(Collection $candidates): TenantUser
    {
        $open = Lead::whereIn('assigned_user_id', $candidates->pluck('user_id'))
            ->whereIn('status', LeadStatus::openValues())
            ->selectRaw('assigned_user_id, count(*) as total')->groupBy('assigned_user_id')
            ->pluck('total', 'assigned_user_id');

        return $candidates->sortBy(fn (TenantUser $m) => [(int) ($open[$m->user_id] ?? 0), $m->id])->first();
    }
}
