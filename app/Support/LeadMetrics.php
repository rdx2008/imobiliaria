<?php

namespace App\Support;

use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\LeadAssignment;
use App\Models\Proposal;
use App\Models\TenantUser;
use App\Models\Visit;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Métricas do CRM para o painel do gestor e os relatórios. Todas as consultas
 * passam pelos models com escopo de tenant: nada de SQL cru entre imobiliárias.
 */
class LeadMetrics
{
    /** @return Collection<int, array> uma linha por membro que atende leads */
    public function byMember(CarbonInterface $from, CarbonInterface $to): Collection
    {
        $members = TenantUser::with('user:id,name')->where('is_active', true)
            ->whereIn('role', [Role::Owner->value, Role::Manager->value, Role::Agent->value])->get();

        $assignments = LeadAssignment::whereBetween('assigned_at', [$from, $to])->get(['user_id', 'assigned_at', 'responded_at', 'release_reason']);
        $userIds = $members->pluck('user_id');

        $open = Lead::whereIn('status', LeadStatus::openValues())->whereIn('assigned_user_id', $userIds)
            ->selectRaw('assigned_user_id, count(*) as total')->groupBy('assigned_user_id')->pluck('total', 'assigned_user_id');
        $won = Lead::where('status', LeadStatus::Won->value)->whereBetween('won_at', [$from, $to])
            ->selectRaw('assigned_user_id, count(*) as total')->groupBy('assigned_user_id')->pluck('total', 'assigned_user_id');
        $lost = Lead::where('status', LeadStatus::Lost->value)->whereBetween('lost_at', [$from, $to])
            ->selectRaw('assigned_user_id, count(*) as total')->groupBy('assigned_user_id')->pluck('total', 'assigned_user_id');
        $visits = Visit::where('status', 'done')->whereBetween('scheduled_at', [$from, $to])
            ->selectRaw('user_id, count(*) as total')->groupBy('user_id')->pluck('total', 'user_id');
        $proposals = Proposal::whereBetween('created_at', [$from, $to])
            ->selectRaw('created_by_user_id, count(*) as total')->groupBy('created_by_user_id')->pluck('total', 'created_by_user_id');

        return $members->map(function (TenantUser $member) use ($assignments, $open, $won, $lost, $visits, $proposals) {
            $mine = $assignments->where('user_id', $member->user_id);
            $responded = $mine->filter(fn ($a) => $a->responded_at !== null);
            $avg = $responded->isEmpty() ? null
                : (int) round($responded->avg(fn ($a) => max(0, $a->assigned_at->diffInMinutes($a->responded_at))));

            return [
                'member' => $member,
                'received' => $mine->count(),
                'open' => (int) ($open[$member->user_id] ?? 0),
                'avg_response_min' => $avg,
                'breaches' => $mine->where('release_reason', 'sla_breach')->count(),
                'visits' => (int) ($visits[$member->user_id] ?? 0),
                'proposals' => (int) ($proposals[$member->user_id] ?? 0),
                'won' => (int) ($won[$member->user_id] ?? 0),
                'lost' => (int) ($lost[$member->user_id] ?? 0),
                'light' => $avg === null ? 'dark' : ($avg <= 15 ? 'success' : ($avg <= 60 ? 'warning' : 'danger')),
            ];
        })->sortByDesc('received')->values();
    }

    /** @return Collection<int, array> uma linha por origem */
    public function bySource(CarbonInterface $from, CarbonInterface $to): Collection
    {
        $leads = Lead::with('source:id,name,cost_cents_month')->whereBetween('created_at', [$from, $to])
            ->get(['id', 'source_id', 'status']);

        return $leads->groupBy(fn ($l) => $l->source?->name ?? 'Não informada')
            ->map(function ($group, $name) {
                $won = $group->where('status', LeadStatus::Won)->count();

                return [
                    'source' => $name,
                    'leads' => $group->count(),
                    'won' => $won,
                    'lost' => $group->where('status', LeadStatus::Lost)->count(),
                    'conversion' => $group->count() ? round($won / $group->count() * 100, 1) : 0,
                ];
            })->sortByDesc('leads')->values();
    }
}
