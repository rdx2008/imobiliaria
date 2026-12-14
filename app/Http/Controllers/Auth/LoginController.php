<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\SecurityEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    /** Tentativas por combinação e-mail + IP antes do bloqueio. */
    private const MAX_ATTEMPTS = 5;

    private const LOCK_SECONDS = 900;

    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $email = Str::lower($credentials['email']);
        $throttleKey = 'login:'.$email.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            SecurityEvent::record('login.locked', null, ['email_hash' => hash('sha256', $email)]);

            throw ValidationException::withMessages([
                'email' => 'Muitas tentativas. Tente novamente em '.ceil(RateLimiter::availableIn($throttleKey) / 60).' minutos.',
            ]);
        }

        // Tempo de resposta constante: não revela se o e-mail existe.
        $authenticated = (new Timebox)->call(function (Timebox $timebox) use ($email, $credentials, $request) {
            $ok = Auth::attempt(
                ['email' => $email, 'password' => $credentials['password'], 'is_active' => true],
                $request->boolean('remember'),
            );

            if ($ok) {
                $timebox->returnEarly();
            }

            return $ok;
        }, 400_000);

        if (! $authenticated) {
            RateLimiter::hit($throttleKey, self::LOCK_SECONDS);
            SecurityEvent::record('login.failed', null, ['email_hash' => hash('sha256', $email)]);

            // Mesma mensagem para e-mail inexistente, senha errada ou conta desativada.
            throw ValidationException::withMessages(['email' => 'E-mail ou senha incorretos.']);
        }

        RateLimiter::clear($throttleKey);

        // Evita fixação de sessão.
        $request->session()->regenerate();

        $user = $request->user();

        if ($user->last_tenant_id && $user->activeMembershipIn($user->last_tenant_id)) {
            $request->session()->put('current_tenant_id', $user->last_tenant_id);
        }

        SecurityEvent::record('login.succeeded', $user, [], $request->session()->get('current_tenant_id'));

        return redirect()->intended(route('app.dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        SecurityEvent::record('logout', $request->user());

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
