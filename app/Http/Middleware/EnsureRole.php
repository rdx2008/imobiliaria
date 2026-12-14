<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uso: ->middleware('role:owner,manager')
 * Camada grossa de proteção por rota. As policies fazem a checagem fina.
 */
class EnsureRole
{
    public function __construct(private CurrentTenant $context) {}

    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $allowed = array_map(fn (string $r) => Role::from($r), $roles);
        $membership = $this->context->membership();

        abort_unless($membership && $membership->hasRole(...$allowed), 403);

        return $next($request);
    }
}
