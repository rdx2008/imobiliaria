<?php

namespace Tests\Feature\Security;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * Troca e redefinição de senha, login, sessões e mass assignment.
 */
class PasswordAndAccountTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private const NEW_PASSWORD = 'NovaSenhaForte2026';

    private function insertSession(User $user, string $id): void
    {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $user->id, 'ip_address' => '10.0.0.1',
            'user_agent' => 'Teste', 'payload' => '', 'last_activity' => time(),
        ]);
    }

    public function test_password_change_requires_correct_current_password(): void
    {
        $tenant = $this->makeTenant();
        $member = $this->addMember($tenant, Role::Agent);

        $this->actingInTenant($member->user, $tenant)
            ->put(route('app.profile.password'), [
                'current_password' => 'senha-errada',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check('password', $member->user->fresh()->password));
    }

    public function test_password_change_enforces_strength(): void
    {
        $tenant = $this->makeTenant();
        $member = $this->addMember($tenant, Role::Agent);

        foreach (['curta1A', 'somenteletrasminusculas', '123456789012', 'SemNumerosAqui'] as $weak) {
            $this->actingInTenant($member->user, $tenant)
                ->put(route('app.profile.password'), [
                    'current_password' => 'password',
                    'password' => $weak,
                    'password_confirmation' => $weak,
                ])
                ->assertSessionHasErrors('password');
        }
    }

    public function test_password_change_ends_other_sessions_and_rotates_remember_token(): void
    {
        $tenant = $this->makeTenant();
        $member = $this->addMember($tenant, Role::Agent);
        $user = $member->user;
        $oldRememberToken = $user->remember_token;
        $this->insertSession($user, str_repeat('a', 40));
        $this->insertSession($user, str_repeat('b', 40));

        $this->actingInTenant($user, $tenant)
            ->put(route('app.profile.password'), [
                'current_password' => 'password',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->password));
        $this->assertNotSame($oldRememberToken, $user->remember_token);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertDatabaseHas('security_events', ['event' => 'password.changed', 'subject_user_id' => $user->id]);
    }

    public function test_profile_update_ignores_privileged_fields(): void
    {
        $tenant = $this->makeTenant();
        $member = $this->addMember($tenant, Role::Agent);
        $user = $member->user;

        $this->actingInTenant($user, $tenant)->patch(route('app.profile.update'), [
            'name' => 'Nome Novo',
            'email' => 'sequestro@exemplo.com',
            'password' => 'Hackeado12345',
            'is_super_admin' => 1,
            'is_active' => 1,
            'role' => 'owner',
            'tenant_id' => 999,
        ])->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertSame('Nome Novo', $user->name);
        $this->assertNotSame('sequestro@exemplo.com', $user->email);
        $this->assertFalse($user->is_super_admin);
        $this->assertTrue(Hash::check('password', $user->password));
        $this->assertSame(Role::Agent, $this->roleOf($member));
    }

    public function test_user_cannot_revoke_someone_elses_session(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $agent = $this->addMember($tenant, Role::Agent);
        $sessionId = str_repeat('c', 40);
        $this->insertSession($agent->user, $sessionId);

        $this->actingInTenant($owner->user, $tenant)
            ->delete(route('app.profile.sessions.destroy', $sessionId))
            ->assertNotFound();

        $this->assertDatabaseHas('sessions', ['id' => $sessionId]);
    }

    public function test_reset_link_response_is_identical_for_unknown_email(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'existe@exemplo.com']);

        $known = $this->post(route('password.email'), ['email' => 'existe@exemplo.com']);
        $unknown = $this->post(route('password.email'), ['email' => 'nao-existe@exemplo.com']);

        $this->assertSame($known->getSession()->get('status'), $unknown->getSession()->get('status'));
        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_reset_with_valid_token_changes_password_and_ends_sessions(): void
    {
        $user = User::factory()->create();
        $this->insertSession($user, str_repeat('d', 40));
        $token = Password::createToken($user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());

        // Token de uso único.
        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'OutraSenhaForte2026',
            'password_confirmation' => 'OutraSenhaForte2026',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    public function test_reset_token_of_one_user_does_not_work_for_another(): void
    {
        $victim = User::factory()->create();
        $attacker = User::factory()->create();
        $attackerToken = Password::createToken($attacker);

        $this->post(route('password.update'), [
            'token' => $attackerToken,
            'email' => $victim->email,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('password', $victim->fresh()->password));
    }

    public function test_login_uses_generic_error_and_locks_after_repeated_failures(): void
    {
        $tenant = $this->makeTenant();
        $member = $this->addMember($tenant, Role::Agent);

        // Mesma mensagem para e-mail inexistente e senha errada.
        $generic = ['email' => 'E-mail ou senha incorretos.'];
        $this->post(route('login.store'), ['email' => 'ninguem@exemplo.com', 'password' => 'x'])->assertSessionHasErrors($generic);
        $this->post(route('login.store'), ['email' => $member->user->email, 'password' => 'x'])->assertSessionHasErrors($generic);

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login.store'), ['email' => $member->user->email, 'password' => 'errada']);
        }

        // Mesmo com a senha certa, a conta está bloqueada temporariamente.
        $this->post(route('login.store'), ['email' => $member->user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseHas('security_events', ['event' => 'login.locked']);
    }

    public function test_inactive_user_cannot_log_in(): void
    {
        $tenant = $this->makeTenant();
        $member = $this->addMember($tenant, Role::Agent);
        $member->user->forceFill(['is_active' => false])->save();

        $this->post(route('login.store'), ['email' => $member->user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_successful_login_regenerates_session(): void
    {
        $tenant = $this->makeTenant();
        $member = $this->addMember($tenant, Role::Agent);

        $this->startSession();
        $before = session()->getId();

        $this->post(route('login.store'), ['email' => $member->user->email, 'password' => 'password'])
            ->assertRedirect(route('app.dashboard'));

        $this->assertAuthenticatedAs($member->user);
        $this->assertNotSame($before, session()->getId());
    }

    public function test_logout_requires_post(): void
    {
        $tenant = $this->makeTenant();
        $member = $this->addMember($tenant, Role::Agent);

        $this->actingInTenant($member->user, $tenant)->get('/sair')->assertStatus(405);
        $this->actingInTenant($member->user, $tenant)->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_signup_cannot_grant_super_admin_or_choose_status(): void
    {
        $this->post(route('register.store'), [
            'company' => 'Imobiliária Teste',
            'name' => 'Fulano',
            'email' => 'fulano@exemplo.com',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
            'terms' => '1',
            'is_super_admin' => '1',
            'status' => 'active',
            'role' => 'agent',
        ])->assertRedirect(route('app.dashboard'));

        $user = User::where('email', 'fulano@exemplo.com')->firstOrFail();
        $this->assertFalse($user->is_super_admin);
        $membership = $user->memberships()->with('tenant')->firstOrFail();
        $this->assertSame(Role::Owner, $membership->role);
        $this->assertSame('trial', $membership->tenant->status);
    }

    public function test_guest_is_redirected_from_panel(): void
    {
        foreach (['/app', '/app/equipe', '/app/perfil'] as $uri) {
            $this->get($uri)->assertRedirect(route('login'));
        }
        $this->patch('/app/perfil', ['name' => 'x'])->assertRedirect(route('login'));
    }

    public function test_security_headers_are_present(): void
    {
        $response = $this->get(route('login'));

        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString("script-src 'self'", $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
    }
}
