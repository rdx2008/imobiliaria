<?php

namespace Tests\Feature\Security;

use App\Enums\Role;
use App\Models\SecurityEvent;
use App\Models\TenantUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * Escalada de privilégio: ninguém deve conseguir trocar papéis fora das regras.
 */
class RoleChangeTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    public function test_agent_cannot_open_team_or_change_any_role(): void
    {
        $tenant = $this->makeTenant();
        $this->addMember($tenant, Role::Owner);
        $agent = $this->addMember($tenant, Role::Agent);
        $other = $this->addMember($tenant, Role::Agent);

        $this->actingInTenant($agent->user, $tenant, true)->get(route('app.team.index'))->assertForbidden();

        // Tenta se promover a dono e promover um colega.
        foreach ([$agent, $other] as $target) {
            $this->actingInTenant($agent->user, $tenant, true)
                ->patch(route('app.team.role', $target), ['role' => 'owner'])
                ->assertForbidden();
        }

        $this->assertSame(Role::Agent, $this->roleOf($agent));
        $this->assertSame(Role::Agent, $this->roleOf($other));
    }

    public function test_finance_cannot_change_roles(): void
    {
        $tenant = $this->makeTenant();
        $this->addMember($tenant, Role::Owner);
        $finance = $this->addMember($tenant, Role::Finance);

        $this->actingInTenant($finance->user, $tenant, true)
            ->patch(route('app.team.role', $finance), ['role' => 'owner'])
            ->assertForbidden();

        $this->assertSame(Role::Finance, $this->roleOf($finance));
    }

    public function test_manager_cannot_change_roles_even_of_agents(): void
    {
        $tenant = $this->makeTenant();
        $this->addMember($tenant, Role::Owner);
        $manager = $this->addMember($tenant, Role::Manager);
        $agent = $this->addMember($tenant, Role::Agent);

        $this->actingInTenant($manager->user, $tenant, true)
            ->patch(route('app.team.role', $agent), ['role' => 'manager'])
            ->assertForbidden();

        $this->actingInTenant($manager->user, $tenant, true)
            ->patch(route('app.team.role', $manager), ['role' => 'owner'])
            ->assertForbidden();

        $this->assertSame(Role::Agent, $this->roleOf($agent));
        $this->assertSame(Role::Manager, $this->roleOf($manager));
    }

    public function test_manager_cannot_invite_owner_or_manager(): void
    {
        $tenant = $this->makeTenant();
        $this->addMember($tenant, Role::Owner);
        $manager = $this->addMember($tenant, Role::Manager);

        foreach (['owner', 'manager'] as $role) {
            $this->actingInTenant($manager->user, $tenant)
                ->post(route('app.team.invite'), ['email' => "novo-{$role}@exemplo.com", 'role' => $role])
                ->assertForbidden();
        }

        $this->actingInTenant($manager->user, $tenant)
            ->post(route('app.team.invite'), ['email' => 'corretor@exemplo.com', 'role' => 'agent'])
            ->assertRedirect();

        $this->assertDatabaseCount('invitations', 1);
    }

    public function test_owner_cannot_change_own_role(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $this->addMember($tenant, Role::Owner);

        $this->actingInTenant($owner->user, $tenant, true)
            ->patch(route('app.team.role', $owner), ['role' => 'agent'])
            ->assertForbidden();

        $this->assertSame(Role::Owner, $this->roleOf($owner));
    }

    public function test_role_change_requires_recent_password_confirmation(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $agent = $this->addMember($tenant, Role::Agent);

        $this->actingInTenant($owner->user, $tenant, passwordConfirmed: false)
            ->patch(route('app.team.role', $agent), ['role' => 'manager'])
            ->assertRedirect(route('password.confirm'));

        $this->assertSame(Role::Agent, $this->roleOf($agent));
    }

    public function test_owner_changes_role_and_it_is_audited(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $agent = $this->addMember($tenant, Role::Agent);

        $this->actingInTenant($owner->user, $tenant, true)
            ->patch(route('app.team.role', $agent), ['role' => 'manager'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(Role::Manager, $this->roleOf($agent));
        $this->assertDatabaseHas('security_events', [
            'event' => 'member.role_changed',
            'actor_id' => $owner->user_id,
            'subject_user_id' => $agent->user_id,
            'tenant_id' => $tenant->id,
        ]);
    }

    public function test_last_owner_cannot_be_demoted_or_deactivated(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $secondOwner = $this->addMember($tenant, Role::Owner);

        // Com dois donos, um rebaixa o outro.
        $this->actingInTenant($owner->user, $tenant, true)
            ->patch(route('app.team.role', $secondOwner), ['role' => 'agent'])
            ->assertSessionHasNoErrors();
        $this->assertSame(Role::Agent, $this->roleOf($secondOwner));

        // Agora há um único dono. Ninguém consegue removê-lo, nem ele mesmo.
        $this->actingInTenant($owner->user, $tenant, true)
            ->patch(route('app.team.role', $owner), ['role' => 'agent'])
            ->assertForbidden();
        $this->actingInTenant($owner->user, $tenant, true)
            ->patch(route('app.team.deactivate', $owner))
            ->assertForbidden();

        $this->assertSame(Role::Owner, $this->roleOf($owner));
    }

    public function test_invalid_or_unknown_roles_are_rejected(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $agent = $this->addMember($tenant, Role::Agent);

        foreach (['super_admin', 'admin', 'OWNER', '', 'owner; DROP TABLE users', ['owner']] as $payload) {
            $this->actingInTenant($owner->user, $tenant, true)
                ->patch(route('app.team.role', $agent), ['role' => $payload])
                ->assertSessionHasErrors('role');
        }

        $this->assertSame(Role::Agent, $this->roleOf($agent));
    }

    public function test_demotion_takes_effect_on_the_next_request(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $manager = $this->addMember($tenant, Role::Manager);

        $this->actingInTenant($manager->user, $tenant)->get(route('app.team.index'))->assertOk();

        $this->actingInTenant($owner->user, $tenant, true)
            ->patch(route('app.team.role', $manager), ['role' => 'agent']);

        // O papel é lido do banco a cada requisição, nunca da sessão.
        $this->actingInTenant($manager->user, $tenant)->get(route('app.team.index'))->assertForbidden();
    }

    public function test_deactivated_member_is_logged_out_on_next_request(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $agent = $this->addMember($tenant, Role::Agent);

        $this->actingInTenant($owner->user, $tenant, true)
            ->patch(route('app.team.deactivate', $agent))
            ->assertSessionHasNoErrors();

        $this->actingInTenant($agent->user, $tenant)
            ->get(route('app.dashboard'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_manager_can_only_deactivate_agents_and_finance(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $manager = $this->addMember($tenant, Role::Manager);
        $otherManager = $this->addMember($tenant, Role::Manager);
        $agent = $this->addMember($tenant, Role::Agent);

        $this->actingInTenant($manager->user, $tenant, true)->patch(route('app.team.deactivate', $owner))->assertForbidden();
        $this->actingInTenant($manager->user, $tenant, true)->patch(route('app.team.deactivate', $otherManager))->assertForbidden();
        $this->actingInTenant($manager->user, $tenant, true)->patch(route('app.team.deactivate', $agent))->assertSessionHasNoErrors();

        $this->assertFalse(TenantUser::withoutGlobalScopes()->find($agent->id)->is_active);
        $this->assertTrue(TenantUser::withoutGlobalScopes()->find($owner->id)->is_active);
    }

    public function test_security_events_cannot_be_altered(): void
    {
        $event = SecurityEvent::record('test.event');

        $this->expectException(\LogicException::class);
        $event->forceFill(['event' => 'forjado'])->save();
    }
}
