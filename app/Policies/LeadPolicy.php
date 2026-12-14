<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Lead;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Access\Response;

/**
 * Regras de leads (S-21, carteira fechada):
 * - Dono e gestor veem e operam todos os leads da imobiliária.
 * - Corretor vê e opera só os leads atribuídos a ele. Os demais respondem 404.
 * - Financeiro não acessa o CRM.
 * - Transferir e excluir: só dono e gestor.
 */
class LeadPolicy
{
    public function __construct(private CurrentTenant $context) {}

    public function viewAny(User $user): Response
    {
        return $this->actor()?->hasRole(Role::Owner, Role::Manager, Role::Agent)
            ? Response::allow()
            : Response::deny('Seu papel não tem acesso ao CRM.');
    }

    public function view(User $user, Lead $lead): Response
    {
        if (! $this->sameTenant($lead)) {
            return Response::denyAsNotFound();
        }

        if ($this->isManager()) {
            return Response::allow();
        }

        return $this->actor()?->hasRole(Role::Agent) && $lead->assigned_user_id === $user->id
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function create(User $user): Response
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Lead $lead): Response
    {
        return $this->view($user, $lead);
    }

    public function assign(User $user, Lead $lead): Response
    {
        if (! $this->sameTenant($lead)) {
            return Response::denyAsNotFound();
        }

        return $this->isManager() ? Response::allow() : Response::deny('Só o dono ou o gestor podem transferir leads.');
    }

    public function delete(User $user, Lead $lead): Response
    {
        if (! $this->sameTenant($lead)) {
            return Response::denyAsNotFound();
        }

        return $this->isManager() ? Response::allow() : Response::deny('Só o dono ou o gestor podem excluir leads.');
    }

    private function actor(): ?TenantUser
    {
        return $this->context->membership();
    }

    private function isManager(): bool
    {
        return $this->actor()?->hasRole(Role::Owner, Role::Manager) ?? false;
    }

    private function sameTenant(Lead $lead): bool
    {
        return $this->context->has() && $lead->tenant_id === $this->context->id();
    }
}
