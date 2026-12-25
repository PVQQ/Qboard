<?php

namespace App\Models;

use App\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    protected $table = 'v2_payment';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'config' => 'array',
        'enable' => 'boolean'
    ];

    protected $hidden = [
        'config',
    ];

    private const SECRET_MASK = '••••••••';
    private const SECRET_FIELDS = [
        'Stripe' => [
            'stripe_sk_live', 'stripe_webhook_secret',
            'stripe_sk_test', 'stripe_test_webhook_secret',
        ],
        'PayPal' => ['live_secret', 'sandbox_secret'],
        'EPay' => ['key'],
        'MGate' => ['mgate_app_secret'],
        'AlipayF2F' => ['private_key'],
        'Coinbase' => ['coinbase_api_key', 'coinbase_webhook_key'],
        'BTCPay' => ['btcpay_api_key', 'btcpay_webhook_key'],
        'CoinPayments' => ['coinpayments_ipn_secret'],
    ];

    public static function maskConfig(?string $method, array $config): array
    {
        foreach (self::SECRET_FIELDS[$method] ?? [] as $field) {
            if (isset($config[$field]) && $config[$field] !== '') {
                $config[$field] = self::SECRET_MASK;
            }
        }
        return $config;
    }

    public static function resolveConfig(string $method, mixed $config, ?self $previous = null): mixed
    {
        if (!isset(self::SECRET_FIELDS[$method])) {
            // The form copies masked values over when the administrator changes the type of a channel.
            if (is_array($config) && in_array(self::SECRET_MASK, $config, true)) {
                throw new ApiException('请为此渠道填写密钥');
            }
            return $config;
        }
        if (!is_array($config)) {
            throw new ApiException('请检查支付配置');
        }
        foreach (self::SECRET_FIELDS[$method] as $field) {
            if (($config[$field] ?? null) !== self::SECRET_MASK) {
                continue;
            }
            if ($previous?->payment !== $method || empty($previous->config[$field])) {
                throw new ApiException('请为此渠道填写密钥');
            }
            $config[$field] = $previous->config[$field];
        }
        return $config;
    }
}
