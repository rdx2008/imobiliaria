<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Person;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Access\Response;

/**
 * Regras de pessoas (S-21):
 * - Dono, gestor e financeiro veem todas as pessoas da imobiliária.
 * - Corretor vê e edita só quem ele cadastrou ou quem é proprietário de imóvel captado por ele.
 *   Fora disso a resposta é 404, para não confirmar que a pessoa existe.
 * - Excluir: só dono e gestor.
 */
class PersonPolicy
{
    public function __construct(private CurrentTenant $context) {}

    public function viewAny(User $user): bool
    {
        return $this->actor() !== null;
    }

    public function view(User $user, Person $person): Response
    {
        if (! $this->sameTenant($person)) {
            return Response::denyAsNotFound();
        }

        $actor = $this->actor();

        if (! $actor?->hasRole(Role::Agent)) {
            return $actor ? Response::allow() : Response::denyAsNotFound();
        }

        return Person::visibleTo($actor)->whereKey($person->getKey())->exists()
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function create(User $user): Response
    {
        return $this->actor()?->hasRole(Role::Owner, Role::Manager, Role::Agent)
            ? Response::allow()
            : Response::deny('Seu papel não permite cadastrar pessoas.');
    }

    public function update(User $user, Person $person): Response
    {
        $view = $this->view($user, $person);

        if ($view->denied()) {
            return $view;
        }

        return $this->actor()->hasRole(Role::Owner, Role::Manager, Role::Agent)
            ? Response::allow()
            : Response::deny('Seu papel só permite consultar pessoas.');
    }

    public function manageConsents(User $user, Person $person): Response
    {
        return $this->update($user, $person);
    }

    public function delete(User $user, Person $person): Response
    {
        if (! $this->sameTenant($person)) {
            return Response::denyAsNotFound();
        }

        return $this->actor()?->hasRole(Role::Owner, Role::Manager)
            ? Response::allow()
            : Response::deny('Só o dono ou o gestor podem excluir pessoas.');
    }

    private function actor(): ?TenantUser
    {
        return $this->context->membership();
    }

    private function sameTenant(Person $person): bool
    {
        return $this->context->has() && $person->tenant_id === $this->context->id();
    }
}
