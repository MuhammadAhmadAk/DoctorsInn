<?php

namespace App\Services;

use App\Models\AdminTwoFactorCredential;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorService
{
    protected Google2FA $google;

    public function __construct()
    {
        $this->google = new Google2FA();
        $this->google->setWindow((int) config('admin_2fa.window', 1));
    }

    public function enforcement(): string
    {
        $mode = (string) config('admin_2fa.enforcement', 'optional');

        return in_array($mode, ['disabled', 'optional', 'required'], true) ? $mode : 'optional';
    }

    public function isDisabled(): bool
    {
        return $this->enforcement() === 'disabled';
    }

    public function isRequired(): bool
    {
        return $this->enforcement() === 'required';
    }

    public function credential(User $user): ?AdminTwoFactorCredential
    {
        return AdminTwoFactorCredential::query()->where('user_id', $user->id)->first();
    }

    public function hasConfirmed(User $user): bool
    {
        $credential = $this->credential($user);

        return $credential !== null && $credential->isConfirmed();
    }

    public function generateSecret(): string
    {
        return $this->google->generateSecretKey(32);
    }

    public function otpauthUrl(User $user, string $secret): string
    {
        $issuer = (string) config('admin_2fa.issuer', 'DoctorsInn Admin');

        return $this->google->getQRCodeUrl($issuer, (string) $user->email, $secret);
    }

    public function currentCode(string $secret): string
    {
        return $this->google->getCurrentOtp($secret);
    }

    public function currentStep(): int
    {
        return (int) $this->google->getTimestamp();
    }

    /**
     * Verify a TOTP code and return the matched time-step, or null when invalid.
     */
    public function verifyTotpForSecret(string $secret, string $code, ?int $lastUsedStep = null): ?int
    {
        $code = preg_replace('/\s+/', '', trim($code));

        if (! is_string($code) || ! preg_match('/^\d{6}$/', $code)) {
            return null;
        }

        try {
            $result = $this->google->verifyKey(
                $secret,
                $code,
                (int) config('admin_2fa.window', 1),
                null,
                $lastUsedStep ?? -1
            );
        } catch (\Throwable $e) {
            return null;
        }

        return $result === false ? null : (int) $result;
    }

    /**
     * @return array{ok: bool, method: ?string}
     */
    public function verify(User $user, string $input): array
    {
        $credential = $this->credential($user);
        if (! $credential || ! $credential->isConfirmed()) {
            return ['ok' => false, 'method' => null];
        }

        $trimmed = trim($input);
        $step = $this->verifyTotpForSecret($credential->secret, $trimmed, $credential->last_used_step);

        if ($step !== null) {
            $credential->last_used_step = $step;
            $credential->last_used_at = now();
            $credential->save();

            return ['ok' => true, 'method' => 'totp'];
        }

        $normalized = $this->normalizeRecoveryCode($trimmed);
        if ($normalized === '') {
            return ['ok' => false, 'method' => null];
        }

        $codes = (array) ($credential->recovery_codes ?? []);
        foreach ($codes as $index => $hash) {
            if (is_string($hash) && Hash::check($normalized, $hash)) {
                unset($codes[$index]);
                $credential->recovery_codes = array_values($codes);
                $credential->last_used_at = now();
                $credential->save();

                return ['ok' => true, 'method' => 'recovery'];
            }
        }

        return ['ok' => false, 'method' => null];
    }

    /**
     * Confirm enrollment and return the one-time plaintext recovery codes.
     *
     * @param  array<int, string>  $plainCodes
     * @return array<int, string>
     */
    public function enroll(User $user, string $secret, int $step, array $plainCodes): array
    {
        $hashed = array_map(fn (string $code) => Hash::make($this->normalizeRecoveryCode($code)), $plainCodes);

        AdminTwoFactorCredential::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'secret' => $secret,
                'recovery_codes' => $hashed,
                'confirmed_at' => now(),
                'last_used_step' => $step,
                'last_used_at' => now(),
            ]
        );

        return $plainCodes;
    }

    /**
     * @return array<int, string>
     */
    public function generateRecoveryCodes(): array
    {
        $count = max(4, (int) config('admin_2fa.recovery_codes_count', 8));
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $codes = [];

        for ($i = 0; $i < $count; $i++) {
            $raw = '';
            for ($j = 0; $j < 8; $j++) {
                $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
        }

        return $codes;
    }

    public function disable(User $user): bool
    {
        $credential = $this->credential($user);
        if (! $credential) {
            return false;
        }

        $credential->delete();

        return true;
    }

    public function remainingRecoveryCodes(User $user): int
    {
        $credential = $this->credential($user);

        return $credential ? count((array) ($credential->recovery_codes ?? [])) : 0;
    }

    public function normalizeRecoveryCode(string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($code))) ?: '';
    }
}
