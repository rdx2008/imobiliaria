<?php

namespace App\Policies;

use App\Enums\PropertyStatus;
use App\Enums\Role;
use App\Models\Property;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Access\Response;

/**
 * Regras de imóveis:
 * - Todos os membros veem a carteira de imóveis da imobiliária.
 * - Dono, gestor e corretor cadastram. Financeiro só consulta.
 * - Corretor edita, muda status e gerencia fotos só dos imóveis que captou.
 * - Captador, comissão e destaque só são definidos por dono e gestor (S-20).
 * - Arquivar e excluir: só dono e gestor.
 * - Dados do proprietário: dono, gestor, financeiro e o corretor captador.
 * - Imóvel de outra imobiliária responde 404.
 */
class PropertyPolicy
{
    public function __construct(private CurrentTenant $context) {}

    public function viewAny(User $user): bool
    {
        return $this->actor() !== null;
    }

    public function view(User $user, Property $property): Response
    {
        return $this->sameTenant($property) ? Response::allow() : Response::denyAsNotFound();
    }

    public function create(User $user): Response
    {
        return $this->actor()?->hasRole(Role::Owner, Role::Manager, Role::Agent)
            ? Response::allow()
            : Response::deny('Seu papel não permite cadastrar imóveis.');
    }

    public function update(User $user, Property $property): Response
    {
        if (! $this->sameTenant($property)) {
            return Response::denyAsNotFound();
        }

        $actor = $this->actor();

        if ($actor?->hasRole(Role::Owner, Role::Manager)) {
            return Response::allow();
        }

        if ($actor?->hasRole(Role::Agent) && $property->captured_by_user_id === $user->id) {
            return Response::allow();
        }

        return Response::deny('Só o captador, o gestor ou o dono podem alterar este imóvel.');
    }

    public function changeStatus(User $user, Property $property, string $action): Response
    {
        $base = $this->update($user, $property);

        if ($base->denied()) {
            return $base;
        }

        if (in_array($action, PropertyStatus::managerOnlyActions(), true) && ! $this->isManager()) {
            return Response::deny('Só o dono ou o gestor podem arquivar imóveis.');
        }

        return Response::allow();
    }

    public function delete(User $user, Property $property): Response
    {
        if (! $this->sameTenant($property)) {
            return Response::denyAsNotFound();
        }

        return $this->isManager()
            ? Response::allow()
            : Response::deny('Só o dono ou o gestor podem excluir imóveis.');
    }

    /** Captador, comissão e destaque. */
    public function managePrivileged(User $user): bool
    {
        return $this->isManager();
    }

    public function viewOwner(User $user, Property $property): bool
    {
        if (! $this->sameTenant($property)) {
            return false;
        }

        $actor = $this->actor();

        return $actor?->hasRole(Role::Owner, Role::Manager, Role::Finance)
            || ($actor?->hasRole(Role::Agent) && $property->captured_by_user_id === $user->id);
    }

    private function actor(): ?TenantUser
    {
        return $this->context->membership();
    }

    private function isManager(): bool
    {
        return $this->actor()?->hasRole(Role::Owner, Role::Manager) ?? false;
    }

    private function sameTenant(Property $property): bool
    {
        return $this->context->has() && $property->tenant_id === $this->context->id();
    }
}
