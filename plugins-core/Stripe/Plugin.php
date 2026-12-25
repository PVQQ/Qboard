<?php

namespace Plugin\Stripe;

use App\Contracts\PaymentInterface;
use App\Contracts\SettlesCheckout;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Payment;
use App\Services\CheckoutSettlement;
use App\Services\Plugin\AbstractPlugin;
use App\Services\Plugin\HookManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\ExceptionInterface;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use Stripe\StripeObject;
use Stripe\Webhook;

require_once __DIR__ . '/Amount.php';
require_once __DIR__ . '/Notification.php';

class Plugin extends AbstractPlugin implements PaymentInterface, SettlesCheckout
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
        // Buyers and queue workers wait for these calls. The library allows 80 seconds.
        CurlClient::instance()->setConnectTimeout(5)->setTimeout(15);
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
        $reserve = fn () => DB::transaction(function () use ($order, $paymentId, $live, $params) {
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
                if ($row->checkoutOpen()) {
                    return null;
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
        $reserved = $reserve();
        if (!$reserved) {
            // The buyer still has an earlier page with other details. Only one may take money.
            $row = Order::where('trade_no', $order['trade_no'])->firstOrFail();
            $reserved = CheckoutSettlement::run($row) === CheckoutSettlement::CLEAR ? $reserve() : null;
        }
        if (!$reserved) {
            throw new ApiException('结账状态已更新，请刷新订单');
        }
        [$attempt, $email] = $reserved;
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
        } catch (ExceptionInterface $e) {
            Log::warning('Stripe Checkout creation failed', $this->reason($e));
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
        if (!$session instanceof Session || !is_string($session->id ?? null) || $session->id === '') {
            return false;
        }
        $metadata = $session->metadata ?? null;
        // One Stripe account can serve several sites, and an endpoint that keeps failing gets disabled.
        $references = array_filter([$session->client_reference_id ?? null, $metadata->trade_no ?? null], is_string(...));
        $order = Order::whereIn('trade_no', $references)->first();
        if (!$order) {
            if (isset($metadata->attempt) && ($session->payment_status ?? null) === 'paid') {
                Log::warning('Stripe payment has no order on this site', ['session' => $session->id]);
            }
            return ['acknowledged' => true];
        }
        if (($session->mode ?? null) !== 'payment' || ($session->livemode ?? null) !== $live) {
            return false;
        }
        try {
            $metadata = $this->metadata($session, $live);
        } catch (ExceptionInterface $e) {
            Log::warning('Stripe PaymentIntent unavailable', $this->reason($e));
            return false;
        }
        // Every endpoint on the account gets this event, so another Stripe channel may have sold the order.
        $channel = (int) ($metadata->payment_id ?? $order->payment_id);
        $seller = Payment::find($channel);
        if ($seller?->payment !== 'Stripe'
            || ($seller->config['mode'] ?? 'live') !== $this->getConfig('mode', 'live')) {
            $channel = (int) $this->getConfig('id');
        }
        $trade = $metadata->trade_no ?? null;
        if (!is_string($trade) || $trade === '' || ($session->client_reference_id ?? null) !== $trade) {
            return false;
        }
        return ['trade_no' => $trade] + $this->outcome($event->type, $session, $metadata, $trade, $channel);
    }

    /** Version 1.0.27 put the order reference only on the PaymentIntent. */
    private function metadata(Session $session, bool $live): ?StripeObject
    {
        if (!empty($session->metadata->trade_no) || empty($session->payment_intent)) {
            return $session->metadata ?? null;
        }
        return $this->client($live)->paymentIntents->retrieve($session->payment_intent)->metadata;
    }

    private function reason(ExceptionInterface $e): array
    {
        return ['status' => $e instanceof ApiErrorException ? $e->getHttpStatus() : null, 'error' => $e::class];
    }

    public function settle(Order $order): ?array
    {
        $attempt = $order->payment_attempt;
        try {
            // Orders from version 1.0.27 did not record the mode.
            $live = $attempt['live'] ?? $this->live();
            $client = $this->client($live);
            $session = $client->checkout->sessions->retrieve($attempt['session']);
            if (($session->status ?? null) === 'open') {
                $session = $client->checkout->sessions->expire($session->id);
            }
            if (($session->status ?? null) === 'expired') {
                $event = 'checkout.session.expired';
            } elseif (($session->status ?? null) !== 'complete') {
                return null;
            } elseif ($session->payment_status === 'paid') {
                $event = 'checkout.session.async_payment_succeeded';
            } else {
                // A finished page without money is either still being collected or has been declined.
                $intent = $client->paymentIntents->retrieve($session->payment_intent);
                $event = in_array($intent->status, ['requires_payment_method', 'canceled'], true)
                    ? 'checkout.session.async_payment_failed' : 'checkout.session.completed';
            }
            $metadata = $this->metadata($session, $live);
        } catch (ExceptionInterface $e) {
            Log::warning('Stripe Checkout lookup failed', ['order_id' => $order->id] + $this->reason($e));
            return null;
        }
        return $metadata ? $this->outcome($event, $session, $metadata, $order->trade_no, (int) $order->payment_id)
            : null;
    }

    private function outcome(
        string $event,
        Session $session,
        StripeObject $metadata,
        string $trade,
        int $channel,
    ): array {
        $notification = new Notification(
            $event, $session, $metadata, $channel,
            strtolower(trim((string) $this->getConfig('currency', 'USD')))
        );
        return [
            'callback_no' => $session->id,
            'confirm' => $notification->confirm(...),
            'review' => fn () => $this->reportUnapplied($notification, $session, $trade),
        ];
    }

    private function reportUnapplied(Notification $notification, Session $session, string $trade): void
    {
        $order = Order::where('trade_no', $trade)->first();
        // Stripe repeats a failed notice for days. Report each payment once.
        if (!$order || !$notification->unapplied($order)
            || !Cache::add('stripe_unapplied:' . $session->id, 1, now()->addWeek())) {
            return;
        }
        $amount = Amount::format((int) $session->amount_total, (string) $session->currency);
        Log::error('Stripe payment was not applied to its order', [
            'order_id' => $order->id, 'session' => $session->id, 'amount' => $amount,
        ]);
        HookManager::call('payment.notify.unapplied', [
            'order' => $order, 'channel' => 'Stripe', 'amount' => $amount, 'reference' => $session->id,
        ]);
    }
}
