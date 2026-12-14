<?php

namespace App\Http\Controllers\Auth;

use App\Actions\UpdateUserPassword;
use App\Http\Controllers\Controller;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;

/**
 * Redefinição de senha por e-mail.
 * - Resposta idêntica exista ou não a conta (sem enumeração).
 * - Token de uso único, expira em 15 minutos (config/auth.php).
 * - Ao redefinir, todas as sessões do usuário são encerradas.
 */
class PasswordResetController extends Controller
{
    private const GENERIC_SENT = 'Se existir uma conta com este e-mail, enviaremos um link para redefinir a senha.';

    public function requestForm(): View
    {
        return view('auth.forgot-password');
    }

    public function sendLink(Request $request): RedirectResponse
    {
        $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);

        $email = Str::lower($request->string('email'));

        // O broker já tem timebox interno e limite por e-mail.
        Password::sendResetLink(['email' => $email]);

        SecurityEvent::record('password.reset_requested', null, ['email_hash' => hash('sha256', $email)]);

        return back()->with('status', self::GENERIC_SENT);
    }

    public function resetForm(Request $request, string $token): View
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => (string) $request->query('email', ''),
        ]);
    }

    public function reset(Request $request, UpdateUserPassword $updatePassword): RedirectResponse
    {
        $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::defaults()],
        ]);

        $status = Password::reset(
            [
                'email' => Str::lower($request->string('email')),
                'password' => $request->string('password'),
                'password_confirmation' => $request->string('password_confirmation'),
                'token' => $request->string('token'),
            ],
            function (User $user, string $password) use ($updatePassword): void {
                $updatePassword->handle($user, $password, null, 'reset_link');
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => 'Link inválido ou expirado. Solicite um novo.']);
        }

        return redirect()->route('login')->with('status', 'Senha redefinida. Entre com a nova senha.');
    }
}
