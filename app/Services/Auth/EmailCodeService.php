<?php

namespace App\Services\Auth;

use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The six digit codes sent by mail for registration and password resets.
 *
 * Both forms check the same code, so they share one count of wrong guesses.
 */
class EmailCodeService
{
    private const LIFETIME = 300;
    private const MAX_FAILURES = 10;
    private const FAILURE_WINDOW = 3600;

    public function issue(string $email): string
    {
        $code = (string) random_int(100000, 999999);
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', $email), $code, self::LIFETIME);

        return $code;
    }

    public function tooManyFailures(string $email): bool
    {
        return RateLimiter::tooManyAttempts(CacheKey::get('EMAIL_VERIFY_FAILURES', $email), self::MAX_FAILURES);
    }

    public function check(string $email, string $code): bool
    {
        // Count first, so that guesses sent at the same moment cannot slip past the limit.
        $failures = CacheKey::get('EMAIL_VERIFY_FAILURES', $email);
        if (RateLimiter::hit($failures, self::FAILURE_WINDOW) > self::MAX_FAILURES) {
            return false;
        }

        $expected = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $email));
        if ($expected === null || !hash_equals((string) $expected, $code)) {
            return false;
        }
        RateLimiter::clear($failures);

        return true;
    }

    public function forget(string $email): void
    {
        Cache::forget(CacheKey::get('EMAIL_VERIFY_CODE', $email));
    }
}
