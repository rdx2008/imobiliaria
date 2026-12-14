<?php

use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureTwoFactorEnrolled;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Webhooks fora do grupo web: sem sessão, cookie ou CSRF; autenticação própria.
            \Illuminate\Support\Facades\Route::middleware('throttle:webhooks')
                ->group(base_path('routes/webhooks.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);

        $middleware->alias([
            'tenant' => ResolveTenant::class,
            'role' => EnsureRole::class,
            'mfa' => EnsureTwoFactorEnrolled::class,
        ]);

        // O tenant precisa estar resolvido ANTES do route model binding,
        // para que {member} e {invitation} sejam buscados dentro do escopo
        // da imobiliária. Sem isso, UUID de outro tenant poderia ser carregado.
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveTenant::class);

        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('app.dashboard'));

        // Cookies de sessão e XSRF criptografados (padrão), nenhum cookie liberado.
        $middleware->encryptCookies(except: []);

        // CSRF: o Laravel 13 aceita sem token só o que o navegador marca como
        // Sec-Fetch-Site: same-origin. Requisições de subdomínios irmãos (same-site),
        // como os sites públicos das imobiliárias, continuam exigindo token.
        PreventRequestForgery::allowSameSite(false);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Nunca registrar senhas, tokens ou confirmações nos logs de validação.
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation', 'token']);
    })->create();
