<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Conversation;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Access\Response;

/**
 * Conversas de WhatsApp seguem a carteira dos leads:
 * - dono e gestor veem e respondem todas;
 * - corretor só as atribuídas a ele ou de leads dele (as demais respondem 404);
 * - financeiro não acessa.
 */
class ConversationPolicy
{
    public function __construct(private CurrentTenant $context) {}

    public function viewAny(User $user): Response
    {
        return $this->actor()?->hasRole(Role::Owner, Role::Manager, Role::Agent)
            ? Response::allow()
            : Response::deny('Seu papel não tem acesso às conversas.');
    }

    public function view(User $user, Conversation $conversation): Response
    {
        if (! $this->context->has() || $conversation->tenant_id !== $this->context->id()) {
            return Response::denyAsNotFound();
        }

        if ($this->actor()?->hasRole(Role::Owner, Role::Manager)) {
            return Response::allow();
        }

        if (! $this->actor()?->hasRole(Role::Agent)) {
            return Response::denyAsNotFound();
        }

        $conversation->loadMissing('lead');

        return $conversation->assigned_user_id === $user->id || $conversation->lead?->assigned_user_id === $user->id
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /** Responder, assumir e encerrar: quem pode ver a conversa. */
    public function reply(User $user, Conversation $conversation): Response
    {
        return $this->view($user, $conversation);
    }

    private function actor(): ?TenantUser
    {
        return $this->context->membership();
    }
}
