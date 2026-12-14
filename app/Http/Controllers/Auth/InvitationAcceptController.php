<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\SecurityEvent;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;

/**
 * Aceite de convite. Regras:
 * - O token só existe em hash no banco; uso único; expira em 72 horas.
 * - O e-mail e o papel vêm do convite, nunca do formulário.
 * - Se já existe conta com o e-mail, a pessoa precisa estar logada nela.
 */
class InvitationAcceptController extends Controller
{
    public function show(Request $request, string $token): View|RedirectResponse
    {
        $invitation = $this->findPending($token);

        $existingUser = User::where('email', $invitation->email)->exists();

        if ($existingUser && $request->user()?->email !== $invitation->email) {
            if ($request->user()) {
                abort(403, 'Este convite foi enviado para outro e-mail.');
            }

            session()->put('url.intended', $request->fullUrl());

            return redirect()->route('login')->with('status', 'Entre com a conta '.$invitation->email.' para aceitar o convite.');
        }

        return view('auth.accept-invitation', [
            'invitation' => $invitation,
            'token' => $token,
            'needsAccount' => ! $existingUser,
        ]);
    }

    public function store(Request $request, string $token, CurrentTenant $context): RedirectResponse
    {
        $invitation = $this->findPending($token);
        $user = User::where('email', $invitation->email)->first();
        $data = [];

        if ($user) {
            abort_unless($request->user()?->is($user), 403, 'Este convite foi enviado para outro e-mail.');
        } else {
            $data = $request->validate([
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'password' => ['required', 'string', 'confirmed', PasswordRule::defaults()],
            ]);
        }

        $user = DB::transaction(function () use ($invitation, $user, $context, $data) {
            // Revalida dentro da transação: protege contra aceite duplo simultâneo.
            $fresh = Invitation::withoutGlobalScope(TenantScope::class)->lockForUpdate()->findOrFail($invitation->id);
            abort_unless($fresh->isPending(), 404);

            if (! $user) {
                $user = User::create([
                    'name' => $data['name'],
                    'email' => $invitation->email,
                    'password' => $data['password'],
                ]);
                // A posse do e-mail foi provada pelo token.
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            $context->runAs($invitation->tenant, function () use ($user, $invitation): void {
                $exists = TenantUser::where('user_id', $user->id)->exists();
                abort_if($exists, 409, 'Você já faz parte desta imobiliária.');

                $membership = new TenantUser;
                $membership->user_id = $user->id;
                $membership->role = $invitation->role;
                $membership->save();
            });

            $fresh->forceFill(['accepted_at' => now()])->save();
            $user->forceFill(['last_tenant_id' => $invitation->tenant_id])->save();

            SecurityEvent::record('invitation.accepted', $user, [
                'invitation' => $invitation->uuid,
                'role' => $invitation->role->value,
            ], $invitation->tenant_id);

            return $user;
        });

        if (! Auth::check()) {
            Auth::login($user);
        }

        $request->session()->regenerate();
        $request->session()->put('current_tenant_id', $invitation->tenant_id);

        return redirect()->route('app.dashboard')->with('status', 'Bem-vindo à '.$invitation->tenant->name.'.');
    }

    private function findPending(string $token): Invitation
    {
        abort_unless(strlen($token) === 64 && ctype_alnum($token), 404);

        // Rota pública: não há tenant no contexto, então a busca é pelo hash do token.
        $invitation = Invitation::withoutGlobalScope(TenantScope::class)
            ->with('tenant')
            ->where('token_hash', Invitation::hashToken($token))
            ->first();

        abort_unless($invitation && $invitation->isPending() && $invitation->tenant?->isUsable(), 404);

        return $invitation;
    }
}
