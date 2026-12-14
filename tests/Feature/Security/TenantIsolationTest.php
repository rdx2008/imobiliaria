<?php

namespace Tests\Feature\Security;

use App\Enums\Role;
use App\Models\Invitation;
use App\Models\TenantUser;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * IDOR entre imobiliárias: UUID de outra imobiliária nunca é encontrado.
 */
class TenantIsolationTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    public function test_owner_cannot_change_role_of_member_from_another_tenant(): void
    {
        $tenantA = $this->makeTenant();
        $ownerA = $this->addMember($tenantA, Role::Owner);
        $tenantB = $this->makeTenant();
        $this->addMember($tenantB, Role::Owner);
        $agentB = $this->addMember($tenantB, Role::Agent);

        $this->actingInTenant($ownerA->user, $tenantA, true)
            ->patch(route('app.team.role', $agentB), ['role' => 'owner'])
            ->assertNotFound();

        $this->actingInTenant($ownerA->user, $tenantA, true)
            ->patch(route('app.team.deactivate', $agentB))
            ->assertNotFound();

        $this->assertSame(Role::Agent, $this->roleOf($agentB));
        $this->assertTrue(TenantUser::withoutGlobalScopes()->find($agentB->id)->is_active);
    }

    public function test_owner_cannot_revoke_invitation_from_another_tenant(): void
    {
        $tenantA = $this->makeTenant();
        $ownerA = $this->addMember($tenantA, Role::Owner);
        $tenantB = $this->makeTenant();
        $ownerB = $this->addMember($tenantB, Role::Owner);

        $this->actingInTenant($ownerB->user, $tenantB)
            ->post(route('app.team.invite'), ['email' => 'alvo@exemplo.com', 'role' => 'agent']);

        $invitation = Invitation::withoutGlobalScopes()->firstOrFail();

        $this->actingInTenant($ownerA->user, $tenantA)
            ->delete(route('app.team.invitations.destroy', $invitation))
            ->assertNotFound();

        $this->assertNull($invitation->fresh()->revoked_at);
    }

    public function test_forged_session_tenant_is_rejected(): void
    {
        // Usuário do tenant A coloca na sessão o id do tenant B.
        $tenantA = $this->makeTenant();
        $ownerA = $this->addMember($tenantA, Role::Owner);
        $tenantB = $this->makeTenant();
        $this->addMember($tenantB, Role::Owner);

        $this->actingAs($ownerA->user)
            ->withSession(['current_tenant_id' => $tenantB->id])
            ->get(route('app.dashboard'))
            ->assertOk()
            ->assertSee($tenantA->name)
            ->assertDontSee($tenantB->name);
    }

    public function test_cannot_switch_to_tenant_without_membership(): void
    {
        $tenantA = $this->makeTenant();
        $ownerA = $this->addMember($tenantA, Role::Owner);
        $tenantB = $this->makeTenant();

        $this->actingInTenant($ownerA->user, $tenantA)
            ->post(route('app.tenants.switch', $tenantB))
            ->assertNotFound();
    }

    public function test_can_switch_between_own_tenants(): void
    {
        $tenantA = $this->makeTenant();
        $ownerA = $this->addMember($tenantA, Role::Owner);
        $tenantB = $this->makeTenant();
        $this->addMember($tenantB, Role::Agent, $ownerA->user);

        $this->actingInTenant($ownerA->user, $tenantA)
            ->post(route('app.tenants.switch', $tenantB))
            ->assertRedirect(route('app.dashboard'))
            ->assertSessionHas('current_tenant_id', $tenantB->id);
    }

    public function test_suspended_tenant_blocks_access(): void
    {
        $tenant = $this->makeTenant(['status' => 'suspended']);
        $owner = $this->addMember($tenant, Role::Owner);

        $this->actingInTenant($owner->user, $tenant)
            ->get(route('app.dashboard'))
            ->assertRedirect(route('login'));
    }

    public function test_tenant_scope_fails_closed_without_context(): void
    {
        $tenant = $this->makeTenant();
        $this->addMember($tenant, Role::Owner);

        app(CurrentTenant::class)->clear();

        $this->assertSame(0, TenantUser::count());
    }

    public function test_creating_tenant_model_without_context_throws(): void
    {
        $this->expectException(RuntimeException::class);

        $member = new TenantUser;
        $member->user_id = 1;
        $member->role = Role::Agent;
        $member->save();
    }

    public function test_tenant_id_cannot_be_changed_after_creation(): void
    {
        $tenantA = $this->makeTenant();
        $tenantB = $this->makeTenant();
        $member = $this->addMember($tenantA, Role::Agent);

        $this->expectException(RuntimeException::class);

        app(CurrentTenant::class)->runAs($tenantA, function () use ($member, $tenantB): void {
            $member->tenant_id = $tenantB->id;
            $member->save();
        });
    }
}
