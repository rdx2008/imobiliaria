<?php

namespace App\Support\Security;

use App\Models\TenantUser;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * Verificação em duas etapas por aplicativo autenticador (TOTP, S-13).
 *
 * - O segredo fica criptografado no banco e nunca volta para a tela depois de confirmado.
 * - Cada código vale uma vez: o passo de tempo usado fica gravado (sem replay).
 * - Códigos de recuperação: guardados só como hash, cada um vale uma vez.
 */
class TwoFactor
{
    public const RECOVERY_CODES = 8;

    private const WINDOW = 1; // aceita 30 s de diferença de relógio

    private Google2FA $engine;

    public function __construct()
    {
        $this->engine = new Google2FA;
        $this->engine->setWindow(self::WINDOW);
    }

    public function newSecret(): string
    {
        return $this->engine->generateSecretKey(32);
    }

    public function qrSvg(User $user, string $secret): string
    {
        $url = $this->engine->getQRCodeUrl((string) config('app.name'), $user->email, $secret);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(192, 1), new SvgImageBackEnd)))->writeString($url);

        return trim(substr($svg, (int) strpos($svg, '<svg')));
    }

    /** Código de 6 dígitos contra um segredo ainda não salvo (ativação). Devolve o passo usado. */
    public function checkSecret(string $secret, string $code): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';

        if (! preg_match('/^\d{6}$/', $code)) {
            return null;
        }

        $step = $this->engine->verifyKeyNewer($secret, $code, 0);

        return is_int($step) ? $step : null;
    }

    /** Ativa (ou troca de aparelho) e devolve os códigos de recuperação em texto, mostrados uma única vez. */
    public function enable(User $user, string $secret, int $step): array
    {
        $codes = $this->freshCodes();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => array_map($this->hash(...), $codes),
            'two_factor_confirmed_at' => now(),
            'two_factor_last_step' => $step,
        ])->save();

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();
    }

    public function regenerateRecoveryCodes(User $user): array
    {
        $codes = $this->freshCodes();
        $user->forceFill(['two_factor_recovery_codes' => array_map($this->hash(...), $codes)])->save();

        return $codes;
    }

    /** Confere o código do aplicativo. Trava a linha para que o mesmo código não passe duas vezes em paralelo. */
    public function verify(User $user, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';

        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        return DB::transaction(function () use ($user, $code) {
            $fresh = User::whereKey($user->id)->lockForUpdate()->first();

            if (! $fresh?->hasTwoFactor()) {
                return false;
            }

            $step = $this->engine->verifyKeyNewer($fresh->two_factor_secret, $code, (int) $fresh->two_factor_last_step);

            if (! is_int($step)) {
                return false;
            }

            $fresh->forceFill(['two_factor_last_step' => $step])->save();

            return true;
        });
    }

    /** Gasta um código de recuperação. */
    public function useRecoveryCode(User $user, string $code): bool
    {
        $hash = $this->hash($code);

        return DB::transaction(function () use ($user, $hash) {
            $fresh = User::whereKey($user->id)->lockForUpdate()->first();
            $stored = $fresh?->hasTwoFactor() ? ($fresh->two_factor_recovery_codes ?? []) : [];
            $left = [];
            $found = false;

            foreach ($stored as $item) {
                if (! $found && hash_equals((string) $item, $hash)) {
                    $found = true;
                } else {
                    $left[] = $item;
                }
            }

            if ($found) {
                $fresh->forceFill(['two_factor_recovery_codes' => $left])->save();
            }

            return $found;
        });
    }

    /** O usuário é obrigado a ter a verificação? Vale se for em qualquer imobiliária ativa dele. */
    public function requiredFor(User $user): bool
    {
        if ($user->is_super_admin) {
            return true;
        }

        $roles = (array) config('security.mfa_required_roles');

        return $roles !== [] && TenantUser::withoutGlobalScopes()
            ->where('user_id', $user->id)->where('is_active', true)->whereIn('role', $roles)->exists();
    }

    /** @return list<string> */
    private function freshCodes(): array
    {
        return array_map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)), range(1, self::RECOVERY_CODES));
    }

    private function hash(string $code): string
    {
        return hash('sha256', Str::lower(preg_replace('/\s+/', '', $code) ?? ''));
    }
}
