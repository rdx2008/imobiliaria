<?php

namespace Tests\Feature\Security;

use App\Enums\Role;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Support\Security\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * Verificação em duas etapas (S-13): senha sozinha não abre sessão, código não
 * se repete, tentativas são limitadas e dono/gestor não usam o painel sem ela.
 */
class TwoFactorTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    protected function setUp(): void
    {
        parent::setUp();
        config(['security.mfa_required_roles' => ['owner', 'manager']]);
    }

    /** @return array{0: User, 1: list<string>} usuário com a verificação ativa e os códigos de recuperação */
    private function enrolled(Role $role = Role::Owner): array
    {
        $tenant = $this->makeTenant();
        $user = $this->addMember($tenant, $role)->user;
        $codes = app(TwoFactor::class)->enable($user, self::SECRET, 0);
        $user->forceFill(['last_tenant_id' => $tenant->id])->save();

        return [$user->fresh(), $codes];
    }

    private function otp(): string
    {
        return (new Google2FA)->getCurrentOtp(self::SECRET);
    }

    private function password(User $user)
    {
        return $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    }

    public function test_password_alone_does_not_open_a_session(): void
    {
        [$user] = $this->enrolled();

        $this->password($user)->assertRedirect(route('two-factor.challenge'));

        $this->assertGuest();
        $this->get(route('app.dashboard'))->assertRedirect(route('login'));
        $this->get(route('two-factor.challenge'))->assertOk()->assertDontSee(self::SECRET);
    }

    public function test_correct_code_completes_login_and_cannot_be_replayed(): void
    {
        [$user] = $this->enrolled();
        $code = $this->otp();

        $this->password($user);
        $this->post(route('two-factor.verify'), ['code' => $code])->assertRedirect(route('app.dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->get(route('app.dashboard'))->assertOk();

        // Quem viu o código por cima do ombro não entra com ele.
        $this->post(route('logout'));
        $this->password($user);
        $this->post(route('two-factor.verify'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_wrong_codes_lock_the_account_even_for_the_right_code(): void
    {
        [$user] = $this->enrolled();
        $this->password($user);

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('two-factor.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
        }

        $this->post(route('two-factor.verify'), ['code' => $this->otp()])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertSame(5, SecurityEvent::where('event', 'mfa.failed')->count());
        $this->assertSame(1, SecurityEvent::where('event', 'mfa.locked')->count());
    }

    public function test_recovery_code_works_exactly_once(): void
    {
        [$user, $codes] = $this->enrolled();

        $this->password($user);
        $this->post(route('two-factor.verify'), ['code' => strtoupper($codes[0])])->assertRedirect(route('app.dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertCount(7, $user->fresh()->two_factor_recovery_codes);

        $this->post(route('logout'));
        $this->password($user);
        $this->post(route('two-factor.verify'), ['code' => $codes[0]])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_challenge_expires_and_cannot_be_reached_without_the_password_step(): void
    {
        [$user] = $this->enrolled();

        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
        $this->post(route('two-factor.verify'), ['code' => $this->otp()])->assertRedirect(route('login'));

        // Forjar o pendente não é possível pelo cliente; aqui só confere a expiração.
        $this->password($user);
        $this->travel(11)->minutes();
        $this->post(route('two-factor.verify'), ['code' => $this->otp()])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_deactivated_user_cannot_finish_the_second_step(): void
    {
        [$user] = $this->enrolled();
        $this->password($user);

        $user->forceFill(['is_active' => false])->save();

        $this->post(route('two-factor.verify'), ['code' => $this->otp()])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_owner_and_manager_without_two_factor_only_reach_the_setup_page(): void
    {
        $tenant = $this->makeTenant();

        foreach ([Role::Owner, Role::Manager] as $role) {
            $user = $this->addMember($tenant, $role)->user;

            $this->actingInTenant($user, $tenant)->get(route('app.dashboard'))->assertRedirect(route('app.two-factor.show'));
            $this->actingInTenant($user, $tenant)->get(route('app.leads.index'))->assertRedirect(route('app.two-factor.show'));
            $this->actingInTenant($user, $tenant)->post(route('app.team.invite'), ['email' => 'x@example.com', 'role' => 'agent'])
                ->assertRedirect(route('app.two-factor.show'));
            $this->actingInTenant($user, $tenant)->getJson(route('app.dashboard'))->assertForbidden();
            $this->actingInTenant($user, $tenant)->get(route('app.two-factor.show'))->assertOk();
        }

        $agent = $this->addMember($tenant, Role::Agent)->user;
        $this->actingInTenant($agent, $tenant)->get(route('app.dashboard'))->assertOk();
    }

    public function test_enrolling_needs_password_confirmation_and_a_valid_code(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->addMember($tenant, Role::Owner)->user;

        $this->actingInTenant($user, $tenant)->post(route('app.two-factor.start'))->assertRedirect(route('password.confirm'));
        $this->assertNull(session('two_factor.pending_secret'));

        $this->actingInTenant($user, $tenant, passwordConfirmed: true)->post(route('app.two-factor.start'))->assertRedirect(route('app.two-factor.show'));
        $secret = session('two_factor.pending_secret');
        $this->assertNotEmpty($secret);

        $this->post(route('app.two-factor.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertFalse($user->fresh()->hasTwoFactor());

        $response = $this->post(route('app.two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)]);
        $response->assertRedirect(route('app.two-factor.show'))->assertSessionHas('recovery_codes');
        $codes = session('recovery_codes');

        $this->assertTrue($user->fresh()->hasTwoFactor());
        $this->assertCount(TwoFactor::RECOVERY_CODES, $codes);
        $this->assertSame(1, SecurityEvent::where('event', 'mfa.enabled')->count());

        // No banco: segredo criptografado e códigos só como hash.
        $raw = DB::table('users')->where('id', $user->id)->first();
        $this->assertStringNotContainsString($secret, $raw->two_factor_secret);
        $this->assertStringNotContainsString($codes[0], json_encode($user->fresh()->two_factor_recovery_codes));

        // Depois de ativa, a tela não mostra mais o segredo; e o painel abre.
        $this->get(route('app.two-factor.show'))->assertOk()->assertSee($codes[0]);
        $this->get(route('app.two-factor.show'))->assertOk()->assertDontSee($codes[0])->assertDontSee($secret);
        $this->get(route('app.dashboard'))->assertOk();
    }

    public function test_required_roles_cannot_disable_and_agents_need_the_current_code(): void
    {
        [$owner] = $this->enrolled();
        $this->actingAs($owner)->withSession(['current_tenant_id' => $owner->last_tenant_id, 'auth.password_confirmed_at' => time()])
            ->delete(route('app.two-factor.destroy'), ['code' => $this->otp()])->assertForbidden();
        $this->assertTrue($owner->fresh()->hasTwoFactor());

        $this->flushSession(); // a senha confirmada do dono não vale para o próximo usuário
        [$agent] = $this->enrolled(Role::Agent);
        $session = ['current_tenant_id' => $agent->last_tenant_id];

        $this->actingAs($agent)->withSession($session)->delete(route('app.two-factor.destroy'), ['code' => $this->otp()])
            ->assertRedirect(route('password.confirm'));

        $session['auth.password_confirmed_at'] = time();
        $this->actingAs($agent)->withSession($session)->delete(route('app.two-factor.destroy'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertTrue($agent->fresh()->hasTwoFactor());

        $this->actingAs($agent)->withSession($session)->delete(route('app.two-factor.destroy'), ['code' => $this->otp()])
            ->assertRedirect(route('app.two-factor.show'));
        $this->assertFalse($agent->fresh()->hasTwoFactor());
        $this->assertNull(DB::table('users')->where('id', $agent->id)->value('two_factor_secret'));
    }

    public function test_regenerating_recovery_codes_invalidates_the_old_ones(): void
    {
        [$user, $old] = $this->enrolled();
        $twoFactor = app(TwoFactor::class);

        $this->actingAs($user)->withSession(['current_tenant_id' => $user->last_tenant_id, 'auth.password_confirmed_at' => time()])
            ->post(route('app.two-factor.codes'))->assertSessionHas('recovery_codes');

        $this->assertFalse($twoFactor->useRecoveryCode($user, $old[0]));
        $this->assertTrue($twoFactor->useRecoveryCode($user, session('recovery_codes')[0]));
    }

    public function test_user_without_two_factor_still_logs_in_with_password_only(): void
    {
        $tenant = $this->makeTenant();
        $agent = $this->addMember($tenant, Role::Agent)->user;

        $this->password($agent)->assertRedirect(route('app.dashboard'));
        $this->assertAuthenticatedAs($agent);
    }

    public function test_two_factor_fields_never_serialize(): void
    {
        [$user] = $this->enrolled();
        $json = $user->toJson();

        $this->assertStringNotContainsString('two_factor_secret', $json);
        $this->assertStringNotContainsString('two_factor_recovery_codes', $json);
    }
}
