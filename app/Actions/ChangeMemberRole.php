<?php

namespace App\Actions;

use App\Enums\Role;
use App\Models\SecurityEvent;
use App\Models\TenantUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Único caminho do sistema que altera o papel de um membro.
 * A autorização acontece antes, na policy. Aqui a regra do último dono
 * é revalidada dentro de transação com lock, para evitar corrida entre
 * dois donos rebaixando um ao outro ao mesmo tempo.
 */
class ChangeMemberRole
{
    public function handle(TenantUser $target, Role $newRole): void
    {
        DB::transaction(function () use ($target, $newRole): void {
            $activeOwnerIds = TenantUser::query()
                ->where('role', Role::Owner->value)
                ->where('is_active', true)
                ->lockForUpdate()
                ->pluck('id');

            $target->refresh();
            $oldRole = $target->role;

            if ($oldRole === $newRole) {
                return;
            }

            if ($oldRole === Role::Owner && $activeOwnerIds->reject(fn ($id) => $id === $target->id)->isEmpty()) {
                throw ValidationException::withMessages([
                    'role' => 'A imobiliária precisa de pelo menos um dono ativo.',
                ]);
            }

            $target->role = $newRole;
            $target->save();

            SecurityEvent::record('member.role_changed', $target->user, [
                'member' => $target->uuid,
                'from' => $oldRole->value,
                'to' => $newRole->value,
            ]);
        });
    }
}
