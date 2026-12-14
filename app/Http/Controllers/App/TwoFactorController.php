<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\SecurityEvent;
use App\Support\Security\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Verificação em duas etapas do próprio usuário. Sem parâmetro de usuário nas
 * rotas: o alvo é sempre quem está logado. Ativar, trocar de aparelho, gerar
 * códigos e desativar exigem a senha reconfirmada.
 */
class TwoFactorController extends Controller
{
    private const PENDING = 'two_factor.pending_secret';

    public function show(Request $request, TwoFactor $twoFactor): View
    {
        $user = $request->user();
        $pending = $request->session()->get(self::PENDING);

        return view('app.profile.two-factor', [
            'user' => $user,
            'enabled' => $user->hasTwoFactor(),
            'required' => $twoFactor->requiredFor($user),
            'pendingSecret' => $pending,
            'qr' => $pending ? $twoFactor->qrSvg($user, $pending) : null,
            'recoveryLeft' => count($user->two_factor_recovery_codes ?? []),
            'newCodes' => $request->session()->get('recovery_codes'),
        ]);
    }

    /** Gera um segredo novo. Só passa a valer depois de confirmado com um código. */
    public function start(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $request->session()->put(self::PENDING, $twoFactor->newSecret());

        return redirect()->route('app.two-factor.show');
    }

    public function confirm(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $secret = $request->session()->get(self::PENDING);

        if (! is_string($secret)) {
            return redirect()->route('app.two-factor.show');
        }

        $step = $twoFactor->checkSecret($secret, $data['code']);

        if ($step === null) {
            throw ValidationException::withMessages(['code' => 'Código incorreto. Confira a hora do celular e tente o próximo código.']);
        }

        $user = $request->user();
        $replaced = $user->hasTwoFactor();
        $codes = $twoFactor->enable($user, $secret, $step);

        $request->session()->forget(self::PENDING);
        SecurityEvent::record($replaced ? 'mfa.device_replaced' : 'mfa.enabled', $user);

        return redirect()->route('app.two-factor.show')
            ->with('recovery_codes', $codes)
            ->with('status', 'Verificação em duas etapas ativada.');
    }

    public function cancel(Request $request): RedirectResponse
    {
        $request->session()->forget(self::PENDING);

        return redirect()->route('app.two-factor.show');
    }

    public function regenerate(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasTwoFactor(), 404);

        $codes = $twoFactor->regenerateRecoveryCodes($user);
        SecurityEvent::record('mfa.recovery_codes_regenerated', $user);

        return redirect()->route('app.two-factor.show')->with('recovery_codes', $codes)
            ->with('status', 'Novos códigos gerados. Os antigos não valem mais.');
    }

    public function destroy(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasTwoFactor(), 404);
        abort_if($twoFactor->requiredFor($user), 403, 'Seu papel exige a verificação em duas etapas.');

        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);

        if (! $twoFactor->verify($user, $data['code'])) {
            SecurityEvent::record('mfa.failed', $user);

            throw ValidationException::withMessages(['code' => 'Código incorreto ou já usado.']);
        }

        $twoFactor->disable($user);
        SecurityEvent::record('mfa.disabled', $user);

        return redirect()->route('app.two-factor.show')->with('status', 'Verificação em duas etapas desativada.');
    }
}
