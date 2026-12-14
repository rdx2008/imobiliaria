<?php

namespace App\Actions;

use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Troca a senha e encerra as outras sessões do usuário.
 * Único caminho de alteração de senha: perfil (com senha atual)
 * e redefinição por e-mail (com token). Não existe rota em que um
 * usuário define a senha de outro, nem o dono da imobiliária.
 */
class UpdateUserPassword
{
    public function handle(User $user, string $newPassword, ?string $keepSessionId, string $reason): void
    {
        $user->password = $newPassword; // cast 'hashed'
        $user->password_changed_at = now();
        $user->setRememberToken(Str::random(60)); // invalida cookies "lembrar de mim"
        $user->save();

        DB::table('sessions')
            ->where('user_id', $user->id)
            ->when($keepSessionId, fn ($q) => $q->where('id', '!=', $keepSessionId))
            ->delete();

        SecurityEvent::record('password.changed', $user, ['reason' => $reason]);
    }
}
