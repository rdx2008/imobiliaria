<?php

namespace App\Actions;

use App\Enums\Role;
use App\Models\SecurityEvent;
use App\Models\TenantUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ativa ou desativa um membro. A desativação vale na próxima requisição
 * do membro, porque o ResolveTenant revalida o vínculo a cada requisição.
 */
class SetMemberActive
{
    public function handle(TenantUser $target, bool $active): void
    {
        DB::transaction(function () use ($target, $active): void {
            $target->refresh();

            if ($target->is_active === $active) {
                return;
            }

            if (! $active && $target->role === Role::Owner) {
                $otherOwners = TenantUser::query()
                    ->where('role', Role::Owner->value)
                    ->where('is_active', true)
                    ->whereKeyNot($target->id)
                    ->lockForUpdate()
                    ->count();

                if ($otherOwners === 0) {
                    throw ValidationException::withMessages([
                        'member' => 'A imobiliária precisa de pelo menos um dono ativo.',
                    ]);
                }
            }

            $target->is_active = $active;

            if (! $active) {
                $target->receives_leads = false;
            }

            $target->save();

            SecurityEvent::record($active ? 'member.reactivated' : 'member.deactivated', $target->user, [
                'member' => $target->uuid,
            ]);
        });
    }
}
