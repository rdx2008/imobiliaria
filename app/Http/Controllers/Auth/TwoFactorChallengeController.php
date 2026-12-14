<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Support\Security\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Segunda etapa do login. A senha já foi conferida; o usuário só entra de
 * fato depois do código. O "pendente" vive na sessão e expira em minutos.
 */
class TwoFactorChallengeController extends Controller
{
    public const SESSION_KEY = 'login.two_factor';

    private const MAX_ATTEMPTS = 5;

    private const LOCK_SECONDS = 900;

    public function create(Request $request): View|RedirectResponse
    {
        if (! $this->pendingUser($request)) {
            return redirect()->route('login');
        }

        return view('auth.two-factor-challenge');
    }

    public function store(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $user = $this->pendingUser($request);

        if (! $user) {
            return redirect()->route('login')->with('status', 'O tempo para digitar o código acabou. Entre de novo.');
        }

        $data = $request->validate(['code' => ['required', 'string', 'max:32']]);

        // Bloqueio por conta, não por IP: trocar de IP não dá mais tentativas.
        $throttleKey = 'two-factor:'.$user->id;

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            SecurityEvent::record('mfa.locked', $user);

            throw ValidationException::withMessages([
                'code' => 'Muitas tentativas. Tente novamente em '.ceil(RateLimiter::availableIn($throttleKey) / 60).' minutos.',
            ]);
        }

        $usedRecovery = false;
        $ok = $twoFactor->verify($user, $data['code']);

        if (! $ok && $twoFactor->useRecoveryCode($user, $data['code'])) {
            $ok = $usedRecovery = true;
        }

        if (! $ok) {
            RateLimiter::hit($throttleKey, self::LOCK_SECONDS);
            SecurityEvent::record('mfa.failed', $user);

            throw ValidationException::withMessages(['code' => 'Código incorreto ou já usado.']);
        }

        RateLimiter::clear($throttleKey);

        $remember = (bool) ($request->session()->pull(self::SESSION_KEY)['remember'] ?? false);

        if ($usedRecovery) {
            SecurityEvent::record('mfa.recovery_code_used', $user, ['left' => count($user->fresh()->two_factor_recovery_codes ?? [])]);
        }

        $response = LoginController::completeLogin($request, $user, $remember);

        return $usedRecovery
            ? $response->with('warning', 'Você entrou com um código de recuperação. Ele não vale mais; confira quantos restam em Perfil.')
            : $response;
    }

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::SESSION_KEY);

        if (! is_array($pending) || ($pending['at'] ?? 0) < now()->subMinutes((int) config('security.mfa_challenge_minutes'))->timestamp) {
            $request->session()->forget(self::SESSION_KEY);

            return null;
        }

        $user = User::whereKey($pending['id'] ?? 0)->where('is_active', true)->first();

        return $user?->hasTwoFactor() ? $user : null;
    }
}
