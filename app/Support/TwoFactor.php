<?php

namespace App\Support;

use App\Mail\StaffSignInCode;
use App\Models\User;
use App\SecurityKit\KycLog;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Two-step sign-in for staff (every role except "user"): an authenticator app gives a 6-digit code that changes
 * every 30 seconds (TOTP, RFC 6238). Backup: a one-time code sent by email (10 minutes, 5 tries). Eight one-time
 * recovery codes cover a lost phone; an admin can reset a colleague's two-step sign-in.
 * Secret and recovery codes are stored encrypted (users.two_factor_secret, two_factor_recovery_codes).
 * Every step is written to the KYC attempt log as 2fa.*; codes and secrets are never logged.
 */
final class TwoFactor
{
    public const SESSION = 'two_factor_passed_at';

    public const SENT_TTL_MINUTES = 10;

    private const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** The master switch (STAFF_TWO_FACTOR). */
    public static function active(): bool
    {
        return (bool) config('security.staff_two_factor');
    }

    /** Staff = every role except "user". */
    public static function isStaff(User $user): bool
    {
        $name = $user->role?->name;

        return $name !== null && $name !== 'user';
    }

    public static function enabled(User $user): bool
    {
        return $user->two_factor_confirmed_at !== null && filled($user->two_factor_secret);
    }

    public static function log(string $event, User $user, array $extra = []): void
    {
        KycLog::record('2fa.'.$event, $user->email, ['user_id' => $user->id] + $extra);
    }

    /** A new secret for setup (kept unconfirmed until the first code checks out). */
    public static function newSecret(): string
    {
        $bits = '';
        foreach (str_split(random_bytes(20)) as $b) {
            $bits .= str_pad(decbin(ord($b)), 8, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(fn ($chunk) => self::B32[bindec($chunk)], str_split($bits, 5)));
    }

    public static function secret(User $user): ?string
    {
        return rescue(fn () => $user->two_factor_secret ? decrypt($user->two_factor_secret) : null, null, false);
    }

    /** The code for a secret at a moment (30-second steps). */
    public static function code(string $secret, ?int $time = null): string
    {
        $key = '';
        $bits = implode('', array_map(fn ($c) => str_pad(decbin(strpos(self::B32, $c)), 5, '0', STR_PAD_LEFT), str_split(strtoupper($secret))));
        foreach (str_split($bits, 8) as $byte) {
            strlen($byte) === 8 && $key .= chr(bindec($byte));
        }
        $counter = intdiv($time ?? time(), 30);
        $hash = hash_hmac('sha1', pack('N2', $counter >> 32, $counter & 0xFFFFFFFF), $key, true);
        $o = ord($hash[19]) & 0xF;
        $n = ((ord($hash[$o]) & 0x7F) << 24) | (ord($hash[$o + 1]) << 16) | (ord($hash[$o + 2]) << 8) | ord($hash[$o + 3]);

        return str_pad((string) ($n % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** A code is good for its 30 seconds and one step either side (phone clocks drift). */
    public static function verifyCode(string $secret, string $code): bool
    {
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== 6) {
            return false;
        }
        foreach ([-30, 0, 30] as $shift) {
            if (hash_equals(self::code($secret, time() + $shift), $code)) {
                return true;
            }
        }

        return false;
    }

    public static function uri(User $user, string $secret): string
    {
        $issuer = rawurlencode((string) config('app.name', 'ndoams'));

        return 'otpauth://totp/'.$issuer.':'.rawurlencode($user->email).'?secret='.$secret.'&issuer='.$issuer.'&digits=6&period=30';
    }

    public static function qrSvg(string $uri): string
    {
        return (new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd)))->writeString($uri);
    }

    /** Turn it on after the first good code. Returns the recovery codes, shown once. */
    public static function confirm(User $user, string $secret): array
    {
        $codes = collect(range(1, 8))->map(fn () => Str::upper(Str::random(5).'-'.Str::random(5)))->all();
        $user->forceFill([
            'two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => encrypt(array_map(fn ($c) => hash('sha256', $c), $codes)),
        ])->save();
        self::log('enabled', $user);

        return $codes;
    }

    /** A code from the app, a code sent by email, or a recovery code (used once). */
    public static function check(User $user, string $input): bool
    {
        $secret = self::secret($user);
        if ($secret && self::verifyCode($secret, $input)) {
            self::log('code.ok', $user, ['by' => 'app']);

            return true;
        }
        if (self::checkSentCode($user, $input)) {
            self::log('code.ok', $user, ['by' => 'email']);

            return true;
        }
        $hash = hash('sha256', strtoupper(trim($input)));
        $left = rescue(fn () => (array) decrypt($user->two_factor_recovery_codes), [], false);
        if (in_array($hash, $left, true)) {
            $user->forceFill(['two_factor_recovery_codes' => encrypt(array_values(array_diff($left, [$hash])))])->save();
            self::log('recovery.used', $user, ['left' => count($left) - 1]);

            return true;
        }
        self::log('code.wrong', $user);

        return false;
    }

    /** Send a one-time code to the staff member's email. Returns where it went (masked), or null when no email. */
    public static function sendCode(User $user): ?string
    {
        if (! filled($user->email)) {
            self::log('send.noemail', $user);

            return null;
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put('2fa-code:'.$user->id, ['hash' => hash_hmac('sha256', $code, (string) config('app.key')), 'tries' => 0], now()->addMinutes(self::SENT_TTL_MINUTES));
        Mail::to($user->email)->send(new StaffSignInCode($code, self::SENT_TTL_MINUTES));
        self::log('send', $user, ['by' => 'email']);

        return preg_replace('/(?<=.).(?=[^@]*@)/', '•', $user->email);
    }

    public static function checkSentCode(User $user, string $input): bool
    {
        $key = '2fa-code:'.$user->id;
        $entry = Cache::get($key);
        if (! $entry || $entry['tries'] >= 5) {
            return false;
        }
        if (hash_equals($entry['hash'], hash_hmac('sha256', preg_replace('/\D/', '', $input), (string) config('app.key')))) {
            Cache::forget($key);

            return true;
        }
        $entry['tries']++;
        Cache::put($key, $entry, now()->addMinutes(self::SENT_TTL_MINUTES));

        return false;
    }

    public static function reset(User $user, User $by): void
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();
        Cache::forget('2fa-code:'.$user->id);
        self::log('reset', $user, ['by' => $by->id]);
    }
}
