<?php

namespace App\Http\Middleware;

use App\Support\Security\TwoFactor;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dono, gestor e super admin só usam o painel com a verificação em duas etapas
 * ativa (S-13). Sem ela, tudo leva à tela de ativação. Quem já ativou passou
 * pelo código no login, então aqui basta conferir o cadastro.
 */
class EnsureTwoFactorEnrolled
{
    public function __construct(private CurrentTenant $context, private TwoFactor $twoFactor) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->hasTwoFactor() && $this->twoFactor->requiredFor($user)) {
            abort_if($request->expectsJson(), 403, 'Ative a verificação em duas etapas.');

            return redirect()->route('app.two-factor.show')
                ->with('warning', 'Seu papel exige a verificação em duas etapas. Ative para continuar.');
        }

        return $next($request);
    }
}
