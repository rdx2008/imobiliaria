<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;

trait BuildsTenants
{
    protected function makeTenant(array $attributes = []): Tenant
    {
        return Tenant::factory()->create($attributes);
    }

    protected function addMember(Tenant $tenant, Role $role, ?User $user = null, bool $active = true): TenantUser
    {
        $user ??= User::factory()->create();

        return app(CurrentTenant::class)->runAs($tenant, function () use ($user, $role, $active) {
            $member = new TenantUser;
            $member->user_id = $user->id;
            $member->role = $role;
            $member->is_active = $active;
            $member->save();

            return $member->fresh(['user']);
        });
    }

    /** Requisições do painel no contexto de uma imobiliária. */
    protected function actingInTenant(User $user, Tenant $tenant, bool $passwordConfirmed = false): static
    {
        $session = ['current_tenant_id' => $tenant->id];

        if ($passwordConfirmed) {
            $session['auth.password_confirmed_at'] = time();
        }

        return $this->actingAs($user)->withSession($session);
    }

    protected function roleOf(TenantUser $member): Role
    {
        return TenantUser::withoutGlobalScopes()->findOrFail($member->id)->role;
    }
}
