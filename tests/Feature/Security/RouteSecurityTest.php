<?php

namespace Tests\Feature\Security;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * Trava estrutural das rotas. Uma rota nova que esqueça autenticação,
 * tenant, CSRF ou reconfirmação de senha quebra este teste.
 */
class RouteSecurityTest extends TestCase
{
    /** Rotas acessíveis sem login. */
    private const PUBLIC = [
        'login', 'login.store', 'register', 'register.store',
        'password.request', 'password.email', 'password.reset', 'password.update',
        'invitations.show', 'invitations.accept',
        'two-factor.challenge', 'two-factor.verify',
    ];

    /** Rotas do painel liberadas sem verificação em duas etapas: só a própria ativação. */
    private const MFA_EXEMPT = [
        'app.two-factor.show', 'app.two-factor.start', 'app.two-factor.confirm', 'app.two-factor.cancel',
        'app.two-factor.codes', 'app.two-factor.destroy',
    ];

    /** Webhooks: fora do grupo web (sem sessão, cookie e CSRF), com autenticação própria. */
    private const WEBHOOKS = ['webhooks.whatsapp.verify', 'webhooks.whatsapp.receive'];

    /** Rotas que exigem login, mas rodam antes de o tenant ser resolvido. */
    private const AUTH_ONLY = ['logout', 'password.confirm', 'password.confirm.store'];

    /** Rotas que alteram papel ou acesso de terceiros. */
    private const SENSITIVE = ['app.team.role', 'app.team.deactivate', 'app.team.reactivate'];

    /** @return iterable<Route> */
    private function appRoutes(): iterable
    {
        foreach (RouteFacade::getRoutes() as $route) {
            $action = $route->getActionName();

            // Ignora rotas internas do framework (/up, armazenamento local, redirecionamento da raiz).
            if (! str_starts_with($action, 'App\\')) {
                continue;
            }

            yield $route;
        }
    }

    public function test_every_application_route_is_named(): void
    {
        foreach ($this->appRoutes() as $route) {
            $this->assertNotNull($route->getName(), 'Rota sem nome: '.$route->uri());
        }
    }

    public function test_every_route_is_public_by_allowlist_or_requires_auth_and_tenant(): void
    {
        foreach ($this->appRoutes() as $route) {
            $name = $route->getName();
            $middleware = $route->gatherMiddleware();

            if (in_array($name, self::WEBHOOKS, true)) {
                $this->assertNotContains('web', $middleware, "Webhook {$name} não pode abrir sessão.");
                $this->assertContains('throttle:webhooks', $middleware, "Webhook {$name} sem limite de frequência.");

                continue;
            }

            $this->assertContains('web', $middleware, "Rota {$name} fora do grupo web (sem sessão e CSRF).");

            if (in_array($name, self::PUBLIC, true)) {
                continue;
            }

            $this->assertContains('auth', $middleware, "Rota {$name} não exige login.");

            if (! in_array($name, self::AUTH_ONLY, true)) {
                $this->assertContains('tenant', $middleware, "Rota {$name} não resolve a imobiliária.");

                if (! in_array($name, self::MFA_EXEMPT, true)) {
                    $this->assertContains('mfa', $middleware, "Rota {$name} não exige verificação em duas etapas.");
                }
            }
        }
    }

    public function test_only_read_only_pages_accept_get(): void
    {
        // Lista fechada de páginas de leitura. Toda ação que muda estado usa POST/PATCH/PUT/DELETE
        // e passa pela verificação de CSRF do grupo web.
        $readOnly = [
            'login', 'two-factor.challenge', 'app.two-factor.show', 'register', 'password.request', 'password.reset', 'invitations.show',
            'password.confirm', 'app.dashboard', 'app.team.index', 'app.profile.edit',
            'app.properties.index', 'app.properties.create', 'app.properties.show', 'app.properties.edit',
            'app.properties.photos.show', 'app.properties.documents.show',
            'app.people.index', 'app.people.duplicates', 'app.people.merge.preview', 'app.people.create', 'app.people.show', 'app.people.edit',
            'app.leads.index', 'app.leads.create', 'app.leads.show', 'app.agenda.index',
            'app.management.dashboard', 'app.reports.index', 'app.reports.export', 'app.distribution.index', 'app.pipelines.index', 'app.commission.edit', 'app.deals.index', 'app.deals.show', 'app.commissions.mine',
            'app.inbox.index', 'app.inbox.show', 'app.settings.ai', 'app.settings.whatsapp',
            'webhooks.whatsapp.verify',
        ];

        foreach ($this->appRoutes() as $route) {
            if (in_array('GET', $route->methods(), true)) {
                $this->assertContains($route->getName(), $readOnly, "Rota {$route->getName()} aceita GET fora da lista de leitura.");
            } else {
                $this->assertNotContains($route->getName(), $readOnly);
            }
        }
    }

    public function test_sensitive_routes_require_password_confirmation_and_rate_limit(): void
    {
        foreach (self::SENSITIVE as $name) {
            $middleware = RouteFacade::getRoutes()->getByName($name)->gatherMiddleware();

            $this->assertContains('password.confirm', $middleware, "{$name} sem reconfirmação de senha.");
            $this->assertContains('throttle:sensitive', $middleware, "{$name} sem limite de frequência.");
            $this->assertContains('role:owner,manager', $middleware, "{$name} sem restrição de papel na rota.");
        }
    }

    public function test_whatsapp_webhook_requires_meta_signature(): void
    {
        $middleware = RouteFacade::getRoutes()->getByName('webhooks.whatsapp.receive')->gatherMiddleware();

        $this->assertContains(\App\Http\Middleware\VerifyMetaSignature::class, $middleware);
    }

    public function test_whatsapp_numbers_are_owner_only_with_password_confirmation(): void
    {
        foreach (['app.settings.whatsapp.numbers.store', 'app.settings.whatsapp.numbers.destroy'] as $name) {
            $middleware = RouteFacade::getRoutes()->getByName($name)->gatherMiddleware();

            $this->assertContains('role:owner', $middleware, "{$name} deveria ser só do dono.");
            $this->assertContains('password.confirm', $middleware, "{$name} sem reconfirmação de senha.");
            $this->assertContains('throttle:sensitive', $middleware, "{$name} sem limite de frequência.");
        }
    }

    public function test_credential_routes_are_rate_limited(): void
    {
        $expected = [
            'login.store' => 'throttle:login',
            'two-factor.verify' => 'throttle:login',
            'register.store' => 'throttle:signup',
            'password.email' => 'throttle:password-reset',
            'password.update' => 'throttle:password-reset',
            'password.confirm.store' => 'throttle:sensitive',
            'app.profile.password' => 'throttle:sensitive',
            'invitations.accept' => 'throttle:invitation',
        ];

        foreach ($expected as $name => $throttle) {
            $this->assertContains($throttle, RouteFacade::getRoutes()->getByName($name)->gatherMiddleware(), "{$name} sem {$throttle}.");
        }
    }

    public function test_deletions_are_restricted_to_owner_and_manager_on_the_route(): void
    {
        foreach (['app.properties.destroy', 'app.people.destroy', 'app.leads.destroy', 'app.leads.assign', 'app.leads.distribute', 'app.reports.export'] as $name) {
            $middleware = RouteFacade::getRoutes()->getByName($name)->gatherMiddleware();

            $this->assertContains('role:owner,manager', $middleware, "{$name} sem restrição de papel na rota.");
            $this->assertContains('throttle:sensitive', $middleware, "{$name} sem limite de frequência.");
        }
    }

    public function test_management_routes_are_restricted_to_owner_and_manager(): void
    {
        foreach (RouteFacade::getRoutes() as $route) {
            $name = (string) $route->getName();

            if (str_starts_with($name, 'app.management.') || str_starts_with($name, 'app.reports.') || str_starts_with($name, 'app.distribution.')
                || str_starts_with($name, 'app.settings.') || $name === 'app.team.distribution') {
                $roles = array_intersect(['role:owner,manager', 'role:owner'], $route->gatherMiddleware());
                $this->assertNotEmpty($roles, "{$name} sem restrição de papel na rota.");
            }
        }
    }

    public function test_nested_resources_are_scoped_to_their_parent(): void
    {
        foreach (RouteFacade::getRoutes() as $route) {
            $params = $route->parameterNames();

            if (array_intersect(['photo', 'consent', 'visit', 'proposal'], $params) !== []) {
                $this->assertTrue($route->enforcesScopedBindings(), "Rota {$route->getName()} sem scopeBindings.");
            }
        }
    }

    public function test_no_route_takes_a_user_identifier(): void
    {
        // Perfil e senha sempre agem sobre o usuário logado. Nenhuma rota recebe {user}.
        foreach ($this->appRoutes() as $route) {
            $this->assertNotContains('user', $route->parameterNames(), "Rota {$route->getName()} recebe {user}.");
        }
    }

    public function test_changing_two_factor_requires_password_confirmation(): void
    {
        foreach (['app.two-factor.start', 'app.two-factor.codes', 'app.two-factor.destroy'] as $name) {
            $middleware = RouteFacade::getRoutes()->getByName($name)->gatherMiddleware();

            $this->assertContains('password.confirm', $middleware, "{$name} sem reconfirmação de senha.");
            $this->assertContains('throttle:sensitive', $middleware, "{$name} sem limite de frequência.");
        }
    }
}
