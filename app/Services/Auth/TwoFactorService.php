<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Google Authenticator (RFC 6238 TOTP: 6 digits, 30 seconds, SHA1) with no extra package (the same as T5 Hisab's),
 * ten one-time backup codes, and a device remembered for 7 days (owner 2026-12-02) by a cookie that stops working
 * once the person's authenticator is reset.
 */
class TwoFactorService
{
    public const COOKIE = 'iqs_2fa';

    public const TRUST_DAYS = 7;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function newSecret(): string
    {
        // 32 characters = 160 bits, whole bytes: Google Authenticator refuses a key that does not end on a byte.
        $secret = '';
        foreach (str_split(random_bytes(32)) as $byte) {
            $secret .= self::ALPHABET[ord($byte) & 31];
        }

        return $secret;
    }

    /** The current code, a step either side allowed for a phone clock that is a little off. */
    public function verify(string $secret, string $code): bool
    {
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== 6) {
            return false;
        }
        $step = intdiv(time(), 30);
        foreach ([-1, 0, 1] as $drift) {
            if (hash_equals($this->code($secret, $step + $drift), $code)) {
                return true;
            }
        }

        return false;
    }

    public function code(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('N*', 0, $step), $this->base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** What the QR code holds: the app shows "T5 CRM (email)". */
    public function otpauthUri(User $user, string $secret): string
    {
        $issuer = config('app.name', 'T5 CRM');

        return 'otpauth://totp/'.rawurlencode($issuer).':'.str_replace('%40', '@', rawurlencode($user->email)).'?secret='.$secret.'&issuer='.rawurlencode($issuer).'&digits=6&period=30';
    }

    /** @return string[] ten one-time backup codes, shown once; stored hashed. */
    public function newRecoveryCodes(User $user): array
    {
        $codes = collect(range(1, 10))->map(fn () => Str::upper(Str::random(5).'-'.Str::random(5)))->all();
        $user->forceFill(['two_factor_recovery_codes' => encrypt(json_encode(array_map(fn ($c) => hash('sha256', $c), $codes)))])->save();

        return $codes;
    }

    /** A backup code works once. */
    public function useRecoveryCode(User $user, string $code): bool
    {
        $hashes = $user->two_factor_recovery_codes ? json_decode(decrypt($user->two_factor_recovery_codes), true) : [];
        $hash = hash('sha256', Str::upper(trim($code)));
        if (! in_array($hash, $hashes, true)) {
            return false;
        }
        $user->forceFill(['two_factor_recovery_codes' => encrypt(json_encode(array_values(array_diff($hashes, [$hash]))))])->save();

        return true;
    }

    /** The code was right: this session passes, and this device for 7 days. */
    public function pass(Request $request, User $user): void
    {
        $request->session()->put('two_factor_passed', $user->id);
        $until = now()->addDays(self::TRUST_DAYS)->timestamp;
        Cookie::queue(self::COOKIE, $user->id.'|'.$until.'|'.$this->stamp($user, $until), self::TRUST_DAYS * 24 * 60);
    }

    /** This device was trusted within 7 days by this person, with the authenticator they have now. */
    public function trusted(Request $request, User $user): bool
    {
        $parts = explode('|', (string) $request->cookie(self::COOKIE));
        if (count($parts) !== 3 || (int) $parts[0] !== $user->id || (int) $parts[1] < time()) {
            return false;
        }

        return hash_equals($this->stamp($user, (int) $parts[1]), $parts[2]);
    }

    /** Ties the cookie to the person's current secret: resetting the authenticator ends every remembered device. */
    private function stamp(User $user, int $until): string
    {
        return hash_hmac('sha256', $user->id.'|'.$until.'|'.(string) $user->two_factor_secret, (string) config('app.key'));
    }

    private function base32Decode(string $b32): string
    {
        $bits = '';
        foreach (str_split(strtoupper($b32)) as $c) {
            $i = strpos(self::ALPHABET, $c);
            if ($i !== false) {
                $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
            }
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
