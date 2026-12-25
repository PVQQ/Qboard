<?php

namespace Plugin\Btcpay;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Services\GatewayPayment;
use App\Utils\Helper;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['BTCPay'] = [
                    'name' => $this->getConfig('display_name', 'BTCPay'),
                    'icon' => $this->getConfig('icon', '₿'),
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
            'btcpay_url' => [
                'label' => 'API接口所在网址',
                'type' => 'string',
                'required' => true,
                'description' => '包含最后的斜杠，例如：https://your-btcpay.com/'
            ],
            'btcpay_storeId' => [
                'label' => 'Store ID',
                'type' => 'string',
                'required' => true,
                'description' => 'BTCPay商店标识符'
            ],
            'btcpay_api_key' => [
                'label' => 'API KEY',
                'type' => 'string',
                'required' => true,
                'description' => '个人设置中的API KEY(非商店设置中的)'
            ],
            'btcpay_webhook_key' => [
                'label' => 'WEBHOOK KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Webhook通知密钥'
            ],
        ];
    }

    public function pay($order): array
    {
        $invoice = $this->api()->post($this->invoicesUrl(), [
            'jsonResponse' => true,
            'amount' => sprintf('%.2f', $order['total_amount'] / 100),
            'currency' => Helper::siteCurrency(),
            'metadata' => [
                'orderId' => $order['trade_no'],
            ],
        ]);

        if (!$invoice->json('checkoutLink')) {
            throw new ApiException('error!');
        }

        return [
            'type' => 1,
            'data' => $invoice->json('checkoutLink'),
        ];
    }

    public function notify($params): array|bool
    {
        $payload = trim(request()->getContent());
        if (!Helper::validSignature(
            $payload,
            $this->getConfig('btcpay_webhook_key'),
            request()->header('BTCPay-Sig'),
            'sha256='
        )) {
            return false;
        }

        $invoiceId = json_decode($payload, true)['invoiceId'] ?? null;
        if (!is_string($invoiceId) || $invoiceId === '') {
            return ['acknowledged' => true];
        }

        // BTCPay reports every step of an invoice, starting with its creation. Only "Settled" is money received.
        $invoice = $this->api()->get($this->invoicesUrl() . '/' . rawurlencode($invoiceId))->throw()->json();
        $status = $invoice['status'] ?? null;
        $problem = $invoice['additionalStatus'] ?? null;
        $price = ['amount' => $invoice['amount'] ?? null, 'currency' => $invoice['currency'] ?? null];
        $confirm = match (true) {
            $status === 'Settled' => GatewayPayment::received(
                'BTCPay', (int) $this->getConfig('id'), $invoiceId, Helper::siteCurrency(), $price
            ),
            $status === 'Processing' => GatewayPayment::pending(),
            $status === 'Expired' && in_array($problem, ['PaidLate', 'PaidPartial'], true)
                => GatewayPayment::unusable('BTCPay', $invoiceId, $price, $problem),
            default => null,
        };
        if (!$confirm || !isset($invoice['metadata']['orderId'])) {
            return ['acknowledged' => true];
        }

        return [
            'trade_no' => $invoice['metadata']['orderId'],
            'callback_no' => $invoiceId,
            'confirm' => $confirm,
        ];
    }

    private function api(): PendingRequest
    {
        return Http::timeout(15)->withToken($this->getConfig('btcpay_api_key'), 'token');
    }

    private function invoicesUrl(): string
    {
        return rtrim($this->getConfig('btcpay_url'), '/') . '/api/v1/stores/'
            . $this->getConfig('btcpay_storeId') . '/invoices';
    }
}
