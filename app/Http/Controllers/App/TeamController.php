<?php

namespace App\Http\Controllers\App;

use App\Actions\ChangeMemberRole;
use App\Actions\SetMemberActive;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\SecurityEvent;
use App\Models\TenantUser;
use App\Notifications\InvitationNotification;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Gestão de equipe. Toda ação passa por três camadas:
 * 1. Rota: auth + tenant + role:owner,manager (e password.confirm nas sensíveis).
 * 2. Policy: regra fina por ator e alvo.
 * 3. Action: revalida invariantes dentro de transação.
 * O membro alvo é resolvido por UUID dentro do escopo do tenant:
 * UUID de outra imobiliária responde 404.
 */
class TeamController extends Controller
{
    public function __construct(private CurrentTenant $context) {}

    public function index(): View
    {
        Gate::authorize('viewAny', TenantUser::class);

        $actor = $this->context->membership();

        return view('app.team.index', [
            'members' => TenantUser::with('user')->orderBy('role')->orderBy('id')->get(),
            'invitations' => Invitation::with('inviter')
                ->whereNull('accepted_at')->whereNull('revoked_at')
                ->where('expires_at', '>', now())
                ->latest()->get(),
            'invitableRoles' => $actor->hasRole(Role::Owner) ? Role::cases() : Role::managedByManager(),
            'actor' => $actor,
        ]);
    }

    public function invite(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'role' => ['required', Rule::enum(Role::class)],
        ]);

        $role = Role::from($data['role']);
        Gate::authorize('invite', [TenantUser::class, $role]);

        $email = Str::lower($data['email']);

        $alreadyMember = TenantUser::whereHas('user', fn ($q) => $q->where('email', $email))->exists();

        if ($alreadyMember) {
            return back()->withErrors(['email' => 'Essa pessoa já faz parte da equipe.']);
        }

        // Um convite pendente por e-mail: os anteriores são revogados.
        Invitation::where('email', $email)->whereNull('accepted_at')->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        $plainToken = Str::random(64);

        $invitation = new Invitation(['email' => $email]);
        $invitation->role = $role;
        $invitation->token_hash = Invitation::hashToken($plainToken);
        $invitation->invited_by = $request->user()->id;
        $invitation->expires_at = now()->addHours(72);
        $invitation->save();
        $invitation->load('tenant', 'inviter');

        Notification::route('mail', $email)->notify(new InvitationNotification($invitation, $plainToken));

        SecurityEvent::record('invitation.sent', null, ['invitation' => $invitation->uuid, 'role' => $role->value]);

        return back()->with('status', 'Convite enviado para '.$email.'.');
    }

    public function revokeInvitation(Invitation $invitation): RedirectResponse
    {
        Gate::authorize('invite', [TenantUser::class, $invitation->role]);

        $invitation->forceFill(['revoked_at' => now()])->save();
        SecurityEvent::record('invitation.revoked', null, ['invitation' => $invitation->uuid]);

        return back()->with('status', 'Convite cancelado.');
    }

    public function updateRole(Request $request, TenantUser $member, ChangeMemberRole $changeRole): RedirectResponse
    {
        $data = $request->validate([
            'role' => ['required', Rule::enum(Role::class)],
        ]);

        $role = Role::from($data['role']);
        Gate::authorize('changeRole', [$member, $role]);

        $changeRole->handle($member, $role);

        return back()->with('status', 'Papel de '.$member->user->name.' alterado para '.$role->label().'.');
    }

    public function deactivate(TenantUser $member, SetMemberActive $setActive): RedirectResponse
    {
        Gate::authorize('deactivate', $member);

        $setActive->handle($member, false);

        return back()->with('status', $member->user->name.' foi desativado. O acesso foi encerrado.');
    }

    public function reactivate(TenantUser $member, SetMemberActive $setActive): RedirectResponse
    {
        Gate::authorize('reactivate', $member);

        $setActive->handle($member, true);

        return back()->with('status', $member->user->name.' foi reativado.');
    }

    /** Participação na roleta. Não mexe em papel nem acesso: só "recebe leads" e peso. */
    public function updateDistribution(Request $request, TenantUser $member): RedirectResponse
    {
        Gate::authorize('configureDistribution', $member);

        $v = $request->validate([
            'receives_leads' => ['required', 'boolean'],
            'lead_weight' => ['required', 'integer', 'between:1,10'],
        ]);

        $member->receives_leads = (bool) $v['receives_leads'];
        $member->lead_weight = (int) $v['lead_weight'];
        $member->save();

        return back()->with('status', 'Roleta de '.$member->user->name.' atualizada.');
    }
}
