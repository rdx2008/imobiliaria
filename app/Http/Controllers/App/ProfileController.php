<?php

namespace App\Http\Controllers\App;

use App\Actions\UpdateUserPassword;
use App\Http\Controllers\Controller;
use App\Models\SecurityEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;

/**
 * Perfil do próprio usuário. Não há parâmetro de usuário nas rotas:
 * o alvo é sempre o usuário autenticado, então não existe IDOR possível.
 * E-mail, papel e flags administrativas não são editáveis aqui.
 */
class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        $sessions = DB::table('sessions')
            ->where('user_id', $request->user()->id)
            ->orderByDesc('last_activity')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity']);

        return view('app.profile.edit', [
            'user' => $request->user(),
            'sessions' => $sessions,
            'currentSessionId' => $request->session()->getId(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ()-]{8,20}$/'],
        ]);

        // Só os campos validados. Qualquer outro campo enviado é ignorado.
        $request->user()->fill($data)->save();

        return back()->with('status', 'Perfil atualizado.');
    }

    public function updatePassword(Request $request, UpdateUserPassword $updatePassword): RedirectResponse
    {
        $request->validate([
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', PasswordRule::defaults()],
        ]);

        $updatePassword->handle(
            $request->user(),
            $request->string('password'),
            $request->session()->getId(),
            'profile',
        );

        // Nova identidade de sessão após a troca.
        $request->session()->migrate(true);

        return back()->with('status', 'Senha alterada. As outras sessões foram encerradas.');
    }

    public function destroySession(Request $request, string $sessionId): RedirectResponse
    {
        abort_if($sessionId === $request->session()->getId(), 422, 'Use "Sair" para encerrar a sessão atual.');

        // Só apaga se a sessão for do próprio usuário. Sessão alheia responde 404.
        $deleted = DB::table('sessions')
            ->where('id', $sessionId)
            ->where('user_id', $request->user()->id)
            ->delete();

        abort_if($deleted === 0, 404);

        SecurityEvent::record('session.revoked', $request->user());

        return back()->with('status', 'Sessão encerrada.');
    }
}
