<?php

namespace Plugin\Stripe;

use App\Exceptions\ApiException;

final class Amount
{
    // Xboard stores hundredths of the site currency, even for JPY.
    private const ZERO_DECIMAL = [
        'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga',
        'pyg', 'rwf', 'vnd', 'vuv', 'xaf', 'xof', 'xpf',
    ];

    public static function forStripe(int $hundredths, string $currency): int
    {
        if ($hundredths <= 0 || !preg_match('/^[a-z]{3}$/D', $currency)) {
            throw new ApiException('Stripe 收款金额或币种无效');
        }
        $zero = in_array($currency, self::ZERO_DECIMAL, true);
        // Stripe still expects multiples of 100 for ISK and UGX.
        if (($zero || in_array($currency, ['isk', 'ugx'], true)) && $hundredths % 100 !== 0) {
            throw new ApiException('此币种的应付金额（含手续费）必须为整数');
        }
        return $zero ? intdiv($hundredths, 100) : $hundredths;
    }

    public static function format(int $amount, string $currency): string
    {
        return strtoupper($currency) . ' ' . (in_array($currency, self::ZERO_DECIMAL, true)
            ? $amount : sprintf('%d.%02d', intdiv($amount, 100), $amount % 100));
    }
}
