<?php

namespace Plugin\Stripe;

use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Services\Plugin\AbstractPlugin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Stripe\Webhook;

require_once __DIR__ . '/Amount.php';
require_once __DIR__ . '/Notification.php';

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function (array $methods) {
            $methods['Stripe'] = [
                'name' => 'Stripe',
                'icon' => '💳',
                'plugin_code' => $this->getPluginCode(),
                'type' => 'plugin',
            ];
            return $methods;
        });
    }

    public function form(): array
    {
        return [
            'mode' => [
                'label' => 'Stripe 环境',
                'type' => 'select',
                'default' => 'live',
                'select_options' => [
                    ['value' => 'live', 'label' => '正式收款'],
                    ['value' => 'test', 'label' => '测试（仅限测试站点）'],
                ],
                'description' => '生产站点只接受正式付款。两套环境使用各自的 API 和 Webhook 密钥。',
            ],
            'currency' => [
                'label' => '收款币种',
                'type' => 'string',
                'default' => strtoupper((string) admin_setting('currency', 'CNY')),
                'description' => '与站点币种一致，例如 USD、GBP 或 JPY。不会自动换汇。',
            ],
            'description' => ['label' => '商品名称', 'type' => 'string', 'default' => '订单支付'],
            'payment_method' => [
                'label' => '付款方式', 'type' => 'string', 'default' => 'card',
                'description' => '用英文逗号分隔，例如 card,alipay。请先在 Stripe 启用。',
            ],
            'stripe_sk_live' => ['label' => '正式 API 密钥', 'type' => 'string'],
            'stripe_webhook_secret' => ['label' => '正式 Webhook 签名密钥', 'type' => 'string'],
            'stripe_sk_test' => ['label' => '测试 API 密钥', 'type' => 'string'],
            'stripe_test_webhook_secret' => ['label' => '测试 Webhook 签名密钥', 'type' => 'string'],
        ];
    }

    private function live(): bool
    {
        $mode = $this->getConfig('mode', 'live');
        if ($mode === 'live') {
            return true;
        }
        if ($mode === 'test' && app()->environment('local', 'testing', 'staging')) {
            return false;
        }
        throw new ApiException('请检查 Stripe 环境，生产站点禁止测试付款');
    }

    private function client(bool $live): StripeClient
    {
        $key = trim((string) $this->getConfig($live ? 'stripe_sk_live' : 'stripe_sk_test'));
        if (!preg_match($live ? '/^[sr]k_live_.+/' : '/^[sr]k_test_.+/', $key)) {
            throw new ApiException('Stripe API 密钥与当前环境不匹配');
        }
        // Octane workers can serve different Stripe accounts on the same process.
        return new StripeClient($key);
    }

    private function secret(bool $live): string
    {
        $secret = trim((string) $this->getConfig($live ? 'stripe_webhook_secret' : 'stripe_test_webhook_secret'));
        if (!str_starts_with($secret, 'whsec_') || strlen($secret) <= 6) {
            throw new ApiException('请配置 Stripe Webhook 签名密钥');
        }
        return $secret;
    }

    public function pay($order): array
    {
        $live = $this->live();
        $client = $this->client($live);
        $this->secret($live);
        $currency = strtolower(trim((string) $this->getConfig('currency', 'USD')));
        if ($currency !== strtolower(trim((string) admin_setting('currency', $currency)))) {
            throw new ApiException('Stripe 收款币种必须与站点币种一致');
        }
        $amount = Amount::forStripe($order['total_amount'], $currency);
        $methods = array_values(array_unique(array_filter(array_map(
            'trim', explode(',', (string) $this->getConfig('payment_method', 'card'))
        ))));
        if (!$methods) {
            throw new ApiException('请配置 Stripe 付款方式');
        }
        $paymentId = (int) $this->getConfig('id');
        $site = rtrim((string) admin_setting('app_url'), '/');
        if (!filter_var($site, FILTER_VALIDATE_URL) || !in_array(parse_url($site, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new ApiException('请设置站点地址');
        }
        $returnUrl = $site . '/#/order/' . rawurlencode($order['trade_no']);
        $params = [
            'mode' => 'payment',
            'payment_method_types' => $methods,
            'client_reference_id' => $order['trade_no'],
            'line_items' => [[
                'price_data' => [
                    'currency' => $currency,
                    'product_data' => ['name' => $this->getConfig('description') ?: '订单支付'],
                    'unit_amount' => $amount,
                ],
                'quantity' => 1,
            ]],
            'success_url' => $returnUrl,
            'cancel_url' => $returnUrl,
        ];

        // Reserve an attempt under the row lock, then release it before the HTTP call.
        [$attempt, $email] = DB::transaction(function () use ($order, $paymentId, $live, $params) {
            $row = Order::where('trade_no', $order['trade_no'])->lockForUpdate()->firstOrFail();
            if ((int) $row->status !== Order::STATUS_PENDING || $row->awaitingPaymentResult()
                || (int) $row->payment_id !== $paymentId || (int) $row->user_id !== (int) $order['user_id']
                || $row->total_amount + $row->handling_amount !== $order['total_amount']
                || $row->total_amount <= 0 || $row->handling_amount < 0) {
                throw new ApiException('订单已发生变化，请刷新后重试');
            }
            $email = $row->user()->firstOrFail()->email;
            $fingerprint = hash('sha256', json_encode([$params, $live, $paymentId, $email], JSON_THROW_ON_ERROR));
            $attempt = $row->payment_attempt;
            if (($attempt['state'] ?? null) !== 'open' || $attempt['fingerprint'] !== $fingerprint
                || $attempt['expires_at'] <= time()) {
                if ((int) $row->created_at <= time() - 7200) {
                    throw new ApiException('订单已过期，请重新下单');
                }
                $attempt = [
                    'id' => (string) Str::uuid(),
                    'state' => 'open',
                    'fingerprint' => $fingerprint,
                    'expires_at' => time() + 3600,
                    'currency' => $params['line_items'][0]['price_data']['currency'],
                    'amount' => $params['line_items'][0]['price_data']['unit_amount'],
                    'live' => $live,
                ];
                $row->payment_attempt = $attempt;
                $row->saveOrFail();
            }
            return [$attempt, $email];
        });
        $params['customer_email'] = $email;
        $params['expires_at'] = $attempt['expires_at'];
        $params['metadata'] = [
            'trade_no' => $order['trade_no'],
            'user_id' => (string) $order['user_id'],
            'payment_id' => (string) $paymentId,
            'attempt' => $attempt['id'],
        ];
        $params['payment_intent_data'] = ['metadata' => $params['metadata']];

        try {
            $session = $client->checkout->sessions->create($params, ['idempotency_key' => $attempt['id']]);
        } catch (ApiErrorException $e) {
            Log::warning('Stripe Checkout creation failed', ['status' => $e->getHttpStatus()]);
            throw new ApiException('Stripe 暂时无法创建付款页面，请稍后重试');
        }
        if ($session->livemode !== $live || !$session->url || !$session->id) {
            throw new ApiException('Stripe 付款页面无效');
        }
        // A channel change during the network request must not return a stale payment URL.
        DB::transaction(function () use ($order, $attempt, $session) {
            $row = Order::where('trade_no', $order['trade_no'])->lockForUpdate()->firstOrFail();
            $current = $row->payment_attempt;
            if ((int) $row->status !== Order::STATUS_PENDING
                || ($current['id'] ?? null) !== $attempt['id'] || $current['state'] !== 'open'
                || (isset($current['session']) && $current['session'] !== $session->id)) {
                throw new ApiException('结账状态已更新，请刷新订单');
            }
            if (!isset($current['session'])) {
                $row->payment_attempt = $current + ['session' => $session->id];
                $row->saveOrFail();
            }
        });
        return ['type' => 1, 'data' => $session->url];
    }

    public function notify($params): array|bool
    {
        $live = $this->live();
        try {
            $event = Webhook::constructEvent(
                request()->getContent(), (string) request()->header('Stripe-Signature'), $this->secret($live)
            );
        } catch (\Stripe\Exception\SignatureVerificationException | \UnexpectedValueException $e) {
            return false;
        }
        if (($event->livemode ?? null) !== $live || !is_string($event->type ?? null)) {
            return false;
        }
        if (!in_array($event->type, [
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded',
            'checkout.session.async_payment_failed',
        ], true)) {
            return ['acknowledged' => true];
        }
        $session = $event->data->object ?? null;
        if (!$session instanceof \Stripe\Checkout\Session || ($session->mode ?? null) !== 'payment'
            || ($session->livemode ?? null) !== $live || !is_string($session->id ?? null) || $session->id === '') {
            return false;
        }
        $metadata = $session->metadata ?? null;
        if (empty($metadata->trade_no)) {
            // Version 1.0.27 put the order reference only on the PaymentIntent.
            if (!is_string($session->payment_intent ?? null) || !$session->payment_intent) {
                return false;
            }
            try {
                $intent = $this->client($live)->paymentIntents->retrieve($session->payment_intent);
            } catch (ApiErrorException $e) {
                Log::warning('Stripe PaymentIntent unavailable', ['status' => $e->getHttpStatus()]);
                return false;
            }
            $metadata = $intent->metadata;
        }
        $trade = $metadata->trade_no ?? null;
        if (!is_string($trade) || $trade === '' || ($session->client_reference_id ?? null) !== $trade) {
            return false;
        }
        $notification = new Notification(
            $event->type, $session, $metadata, (int) $this->getConfig('id'),
            strtolower(trim((string) $this->getConfig('currency', 'USD')))
        );
        return [
            'trade_no' => $trade,
            'callback_no' => $session->id,
            'confirm' => $notification->confirm(...),
        ];
    }
}
