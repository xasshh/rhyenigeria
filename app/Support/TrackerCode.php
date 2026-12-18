<?php

namespace App\Support;

use App\Models\User;

/**
 * The code a coordinator or canvasser types into a GPS tracking app (Traccar Client)
 * as its "device identifier". Ten characters without look-alikes (no 0/O, 1/I/L);
 * only its SHA-256 is stored, so the code is shown once and a new one replaces it.
 */
class TrackerCode
{
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** Give the user a new code and return it. Any older code stops working. */
    public static function issue(User $user): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while (User::where('tracker_code_hash', self::hash($code))->exists());

        $user->forceFill(['tracker_code_hash' => self::hash($code), 'tracker_code_created_at' => now()])->save();

        return $code;
    }

    public static function revoke(User $user): void
    {
        $user->forceFill(['tracker_code_hash' => null, 'tracker_code_created_at' => null])->save();
    }

    /** Spaces, dashes and lower case are forgiven. */
    public static function normalise(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    public static function hash(string $code): string
    {
        return hash('sha256', self::normalise($code));
    }

    public static function findUser(string $code): ?User
    {
        $code = self::normalise($code);

        return strlen($code) === 10 ? User::where('tracker_code_hash', self::hash($code))->first() : null;
    }
}
