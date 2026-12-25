<?php

namespace Plugin\Coinbase;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Services\GatewayPayment;
use App\Utils\Helper;
use Illuminate\Support\Facades\Http;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['Coinbase'] = [
                    'name' => $this->getConfig('display_name', 'Coinbase'),
                    'icon' => $this->getConfig('icon', '🪙'),
                    'plugin_code' => $this->getPluginCode(),
                    'type' => 'plugin'
                ];
            }
            return $methods;
        });
    }

    public function form(): array
    {
        return [
            'coinbase_url' => [
                'label' => '接口地址',
                'type' => 'string',
                'required' => true,
                'description' => 'Coinbase Commerce API地址'
            ],
            'coinbase_api_key' => [
                'label' => 'API KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Coinbase Commerce API密钥'
            ],
            'coinbase_webhook_key' => [
                'label' => 'WEBHOOK KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Webhook签名验证密钥'
            ],
        ];
    }

    public function pay($order): array
    {
        $charge = Http::asForm()->timeout(15)->withHeaders([
            'X-CC-Api-Key' => $this->getConfig('coinbase_api_key'),
            'X-CC-Version' => '2018-03-22',
        ])->post($this->getConfig('coinbase_url'), [
            'name' => '订阅套餐',
            'description' => '订单号 ' . $order['trade_no'],
            'pricing_type' => 'fixed_price',
            'local_price' => [
                'amount' => sprintf('%.2f', $order['total_amount'] / 100),
                'currency' => Helper::siteCurrency(),
            ],
            'metadata' => [
                'outTradeNo' => $order['trade_no'],
            ],
        ]);

        if (!$charge->json('data.hosted_url')) {
            throw new ApiException('error!');
        }

        return [
            'type' => 1,
            'data' => $charge->json('data.hosted_url'),
        ];
    }

    public function notify($params): array|bool
    {
        $payload = trim(request()->getContent());
        if (!Helper::validSignature(
            $payload,
            $this->getConfig('coinbase_webhook_key'),
            request()->header('X-Cc-Webhook-Signature')
        )) {
            return false;
        }

        // Coinbase also reports charges that were only created, are still pending or have failed.
        $event = json_decode($payload, true)['event'] ?? [];
        // One charge has several events, so the charge identifies the payment.
        $charge = (string) ($event['data']['code'] ?? $event['data']['id'] ?? $event['id'] ?? '');
        $price = $event['data']['pricing']['local'] ?? null;
        if (in_array($event['type'] ?? null, ['charge:confirmed', 'charge:resolved'], true)
            && (!is_array($price) || !is_numeric($price['amount'] ?? null)
                || !is_string($price['currency'] ?? null) || trim($price['currency']) === '')) {
            return false;
        }
        $confirm = match ($event['type'] ?? null) {
            'charge:confirmed', 'charge:resolved' => GatewayPayment::received(
                'Coinbase',
                (int) $this->getConfig('id'),
                $charge,
                Helper::siteCurrency(),
                $price
            ),
            'charge:pending', 'charge:delayed' => GatewayPayment::pending(),
            default => null,
        };
        if (!$confirm || !isset($event['data']['metadata']['outTradeNo'])) {
            return ['acknowledged' => true];
        }

        return [
            'trade_no' => $event['data']['metadata']['outTradeNo'],
            'callback_no' => $charge,
            'confirm' => $confirm,
        ];
    }
}
