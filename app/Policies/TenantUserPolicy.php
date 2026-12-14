<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Access\Response;

/**
 * Regras de equipe. Princípios:
 * - Ninguém altera o próprio papel nem se desativa.
 * - Só o dono troca papéis.
 * - Gestor só convida, desativa e reativa corretor e financeiro.
 * - A imobiliária nunca fica sem dono ativo.
 * - Alvo de outra imobiliária responde 404 (defesa além do escopo global).
 */
class TenantUserPolicy
{
    public function __construct(private CurrentTenant $context) {}

    public function viewAny(User $user): bool
    {
        return $this->actor()?->hasRole(Role::Owner, Role::Manager) ?? false;
    }

    public function invite(User $user, Role $role): Response
    {
        $actor = $this->actor();

        if ($actor?->hasRole(Role::Owner)) {
            return Response::allow();
        }

        if ($actor?->hasRole(Role::Manager) && in_array($role, Role::managedByManager(), true)) {
            return Response::allow();
        }

        return Response::deny('Você não pode convidar alguém com esse papel.');
    }

    public function changeRole(User $user, TenantUser $target, Role $newRole): Response
    {
        if (! $this->sameTenant($target)) {
            return Response::denyAsNotFound();
        }

        if (! $this->actor()?->hasRole(Role::Owner)) {
            return Response::deny('Só o dono da imobiliária pode alterar papéis.');
        }

        if ($target->user_id === $user->id) {
            return Response::deny('Você não pode alterar o seu próprio papel.');
        }

        if ($target->role === Role::Owner && $newRole !== Role::Owner && $this->isLastActiveOwner($target)) {
            return Response::deny('A imobiliária precisa de pelo menos um dono ativo.');
        }

        return Response::allow();
    }

    public function deactivate(User $user, TenantUser $target): Response
    {
        if (! $this->sameTenant($target)) {
            return Response::denyAsNotFound();
        }

        if ($target->user_id === $user->id) {
            return Response::deny('Você não pode desativar a si mesmo.');
        }

        $actor = $this->actor();

        if ($actor?->hasRole(Role::Owner)) {
            return $target->role === Role::Owner && $this->isLastActiveOwner($target)
                ? Response::deny('A imobiliária precisa de pelo menos um dono ativo.')
                : Response::allow();
        }

        if ($actor?->hasRole(Role::Manager) && in_array($target->role, Role::managedByManager(), true)) {
            return Response::allow();
        }

        return Response::deny('Você não pode desativar este membro.');
    }

    public function reactivate(User $user, TenantUser $target): Response
    {
        if (! $this->sameTenant($target)) {
            return Response::denyAsNotFound();
        }

        if ($target->user_id === $user->id) {
            return Response::deny('Você não pode reativar a si mesmo.');
        }

        $actor = $this->actor();

        if ($actor?->hasRole(Role::Owner)
            || ($actor?->hasRole(Role::Manager) && in_array($target->role, Role::managedByManager(), true))) {
            return Response::allow();
        }

        return Response::deny('Você não pode reativar este membro.');
    }

    private function actor(): ?TenantUser
    {
        return $this->context->membership();
    }

    private function sameTenant(TenantUser $target): bool
    {
        return $this->context->has() && $target->tenant_id === $this->context->id();
    }

    /** Recebe leads e peso na roleta: dono e gestor, para qualquer membro da própria imobiliária. */
    public function configureDistribution(User $user, TenantUser $target): Response
    {
        if (! $this->sameTenant($target)) {
            return Response::denyAsNotFound();
        }

        return $this->actor()?->hasRole(Role::Owner, Role::Manager)
            ? Response::allow()
            : Response::deny('Só o dono ou o gestor configuram a roleta.');
    }

    private function isLastActiveOwner(TenantUser $target): bool
    {
        return ! TenantUser::query()
            ->where('role', Role::Owner->value)
            ->where('is_active', true)
            ->whereKeyNot($target->getKey())
            ->exists();
    }
}
