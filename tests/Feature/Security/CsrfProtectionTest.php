<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Tests\TestCase;

/**
 * Nos testes HTTP o Laravel desliga o CSRF. Aqui o middleware roda de verdade,
 * com a checagem de "testes unitários" desativada, para provar as regras.
 */
class CsrfProtectionTest extends TestCase
{
    private function middleware(): PreventRequestForgery
    {
        return new class($this->app, $this->app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        };
    }

    private function handleWith(Request $request): string
    {
        $request->setLaravelSession($session = $this->app['session']->driver());
        $session->start();

        return $this->middleware()->handle($request, fn () => response('ok'))->getContent();
    }

    public function test_cross_site_post_without_token_is_rejected(): void
    {
        $request = Request::create('/app/perfil/senha', 'POST', ['password' => 'x']);
        $request->headers->set('Sec-Fetch-Site', 'cross-site');

        $this->expectException(TokenMismatchException::class);
        $this->handleWith($request);
    }

    public function test_sibling_subdomain_post_without_token_is_rejected(): void
    {
        // Ex.: um site público de imobiliária em outro subdomínio do mesmo domínio.
        $request = Request::create('/app/equipe/x/papel', 'PATCH', ['role' => 'owner']);
        $request->headers->set('Sec-Fetch-Site', 'same-site');

        $this->expectException(TokenMismatchException::class);
        $this->handleWith($request);
    }

    public function test_request_without_fetch_metadata_and_without_token_is_rejected(): void
    {
        $request = Request::create('/app/perfil/senha', 'PUT', ['password' => 'x']);

        $this->expectException(TokenMismatchException::class);
        $this->handleWith($request);
    }

    public function test_same_origin_post_is_accepted(): void
    {
        $request = Request::create('/app/perfil', 'PATCH', ['name' => 'x']);
        $request->headers->set('Sec-Fetch-Site', 'same-origin');

        $this->assertSame('ok', $this->handleWith($request));
    }
}
