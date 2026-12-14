<?php

namespace App\Http\Controllers\App;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Enums\LeadStatus;
use App\Models\Invitation;
use App\Models\Lead;
use App\Models\Task;
use App\Models\Visit;
use App\Models\SecurityEvent;
use App\Models\TenantUser;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(CurrentTenant $context): View
    {
        $membership = $context->membership();
        $isManager = $membership->hasRole(Role::Owner, Role::Manager);

        $crm = ! $membership->hasRole(Role::Finance);
        $mine = fn ($q, string $column) => $isManager ? $q : $q->where($column, $membership->user_id);

        return view('app.dashboard', [
            'crm' => $crm,
            'isManager' => $isManager,
            'awaiting' => $crm ? Lead::visibleTo($membership)->with(['person:id,uuid,name', 'assignee:id,name'])
                ->whereIn('status', [LeadStatus::New->value, LeadStatus::Assigned->value])
                ->orderBy('first_response_due_at')->limit(8)->get() : collect(),
            'todayVisits' => $crm ? $mine(Visit::with(['lead.person:id,uuid,name', 'property:id,uuid,code', 'user:id,name']), 'user_id')
                ->whereDate('scheduled_at', today())->whereIn('status', ['scheduled', 'confirmed'])
                ->orderBy('scheduled_at')->get() : collect(),
            'unreadConversations' => $crm ? \App\Models\Conversation::visibleTo($membership)
                ->where('unread_count', '>', 0)->where('status', '!=', 'closed')->count() : 0,
            'overdueTasks' => $crm ? Task::where('user_id', $membership->user_id)->whereNull('done_at')
                ->where('due_at', '<', now())->count() : 0,
            'tenant' => $context->get(),
            'membership' => $membership,
            'stats' => [
                'members' => TenantUser::where('is_active', true)->count(),
                'agents' => TenantUser::where('is_active', true)->where('role', Role::Agent->value)->count(),
                'pendingInvites' => Invitation::whereNull('accepted_at')->whereNull('revoked_at')
                    ->where('expires_at', '>', now())->count(),
                'trialDaysLeft' => $context->get()->trial_ends_at
                    ? max(0, (int) now()->diffInDays($context->get()->trial_ends_at, false))
                    : null,
            ],
            // Trilha de segurança visível só para dono e gestor.
            'securityEvents' => $isManager
                ? SecurityEvent::where('tenant_id', $context->id())->latest('id')->limit(10)->get()
                : collect(),
        ]);
    }
}
