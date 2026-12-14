<?php

namespace App\Http\Middleware;

use App\Models\SecurityEvent;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve a imobiliária do painel a partir da sessão e REVALIDA o vínculo
 * a cada requisição. Se o membro foi desativado ou o tenant suspenso,
 * a sessão é encerrada na próxima requisição, sem esperar expirar.
 */
class ResolveTenant
{
    public function __construct(private CurrentTenant $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user->is_active) {
            return $this->endSession($request, 'Sua conta está desativada.');
        }

        $tenantId = (int) $request->session()->get('current_tenant_id');
        $membership = $tenantId ? $user->activeMembershipIn($tenantId) : null;

        if (! $membership) {
            // Sem tenant na sessão ou vínculo perdido: cai para outro vínculo ativo, se houver.
            $membership = $user->memberships()
                ->where('is_active', true)
                ->whereHas('tenant', fn ($q) => $q->whereIn('status', \App\Models\Tenant::USABLE_STATUSES))
                ->orderByRaw('tenant_id = ? desc', [(int) $user->last_tenant_id])
                ->first();

            if (! $membership) {
                SecurityEvent::record('access.no_active_membership', $user);

                return $this->endSession($request, 'Você não tem acesso ativo a nenhuma imobiliária.');
            }

            $request->session()->put('current_tenant_id', $membership->tenant_id);
        }

        $this->context->set($membership->tenant, $membership);

        return $next($request);
    }

    private function endSession(Request $request, string $message): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors(['email' => $message]);
    }
}
