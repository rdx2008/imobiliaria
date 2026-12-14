<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Task;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Access\Response;

/** Tarefa: o responsável ou a gestão. Para os demais a tarefa não existe (404). */
class TaskPolicy
{
    public function __construct(private CurrentTenant $context) {}

    public function update(User $user, Task $task): Response
    {
        if (! $this->context->has() || $task->tenant_id !== $this->context->id()) {
            return Response::denyAsNotFound();
        }

        $actor = $this->context->membership();

        if ($actor?->hasRole(Role::Owner, Role::Manager)) {
            return Response::allow();
        }

        return $actor?->hasRole(Role::Agent) && $task->user_id === $user->id
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function delete(User $user, Task $task): Response
    {
        return $this->update($user, $task);
    }
}
