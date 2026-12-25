<?php

namespace Tests\Feature\Payments;

use App\Jobs\OrderHandleJob;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\Plugin\HookManager;
use App\Services\Plugin\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GatewayNotificationTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;
    private array $reported = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        HookManager::register('payment.notify.unapplied', function (array $payment) {
            $this->reported[] = [$payment['channel'], $payment['amount'], $payment['order']->trade_no, $payment['reference']];
        });
    }

    private function gateway(string $plugin, string $method, array $config): void
    {
        admin_setting(['currency' => 'USD', 'app_url' => 'https://shop.example.test']);
        $manager = app(PluginManager::class);
        $manager->install($plugin);
        $manager->enable($plugin);
        $manager->initializeEnabledPlugins();
        $user = User::create([
            'email' => 'buyer@example.test', 'password' => 'fixture',
            'uuid' => fake()->uuid(), 'token' => fake()->md5(),
        ]);
        $plan = Plan::create([
            'name' => 'Test', 'transfer_enable' => 10, 'sell' => 1, 'prices' => [Plan::PERIOD_MONTHLY => 10],
        ]);
        $channel = Payment::create([
            'payment' => $method, 'name' => $method, 'uuid' => 'gateway', 'enable' => true, 'config' => $config,
        ]);
        $this->order = Order::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY, 'trade_no' => 'ORDER001', 'total_amount' => 1000,
            'status' => Order::STATUS_PENDING, 'payment_id' => $channel->id, 'handling_amount' => 50,
        ]);
    }

    private function assertOpened(bool $opened): void
    {
        $this->assertSame(
            $opened ? Order::STATUS_COMPLETED : Order::STATUS_PENDING,
            (int) $this->order->fresh()->status
        );
    }

    // Headers are only on the request object, as they are when Octane serves the panel.
    private function deliver(string $method, string $body, array $headers): TestResponse
    {
        return $this->call('POST', "/api/v1/guest/payment/notify/$method/gateway", [], [], [], $headers, $body);
    }

    private function coinbase(string $type, string $secret = 'webhook-key', bool $withPrice = true): TestResponse
    {
        $body = json_encode(['event' => [
            'id' => "event of $type", 'type' => $type,
            'data' => [
                'code' => 'CHARGE1', 'metadata' => ['outTradeNo' => 'ORDER001'],
                'pricing' => $withPrice ? ['local' => ['amount' => '10.50', 'currency' => 'USD']] : [],
            ],
        ]]);

        return $this->deliver('Coinbase', $body, [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CC_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $body, $secret),
        ]);
    }

    public function test_coinbase_opens_the_order_only_when_the_charge_is_confirmed(): void
    {
        $this->gateway('coinbase', 'Coinbase', ['coinbase_webhook_key' => 'webhook-key']);
        foreach (['charge:created', 'charge:pending', 'charge:failed', 'charge:delayed'] as $type) {
            $this->coinbase($type)->assertOk();
            $this->assertOpened(false);
        }
        foreach (['charge:confirmed', 'charge:resolved'] as $type) {
            $this->coinbase($type, withPrice: false)->assertUnprocessable();
            $this->assertOpened(false);
        }
        $this->coinbase('charge:confirmed', 'wrong-key')->assertUnprocessable();
        $this->assertOpened(false);

        $this->coinbase('charge:confirmed')->assertOk();
        $this->assertOpened(true);
        $this->assertSame('CHARGE1', $this->order->fresh()->callback_no);
        // A later event about the same charge is not a second payment.
        $this->coinbase('charge:resolved')->assertOk();
        $this->assertSame([], $this->reported);
    }

    public function test_a_gateway_without_a_webhook_key_accepts_nothing(): void
    {
        $this->gateway('coinbase', 'Coinbase', ['coinbase_webhook_key' => '']);
        $this->coinbase('charge:confirmed', '')->assertUnprocessable();
        $this->assertOpened(false);
    }

    private function btcpay(
        string $status,
        string $amount = '10.50',
        string $currency = 'USD',
        string $additionalStatus = 'None',
    ): TestResponse {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests()->fake([
            'pay.example.test/api/v1/stores/store/invoices/invoice-1' => Http::response([
                'id' => 'invoice-1', 'status' => $status, 'metadata' => ['orderId' => 'ORDER001'],
                'amount' => $amount, 'currency' => $currency, 'additionalStatus' => $additionalStatus,
            ], $status === 'unreachable' ? 503 : 200),
        ]);
        $body = json_encode(['type' => 'Invoice' . $status, 'invoiceId' => 'invoice-1']);

        return $this->deliver('BTCPay', $body, [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_BTCPAY_SIG' => 'sha256=' . hash_hmac('sha256', $body, 'webhook-key'),
        ]);
    }

    private function btcpayGateway(): void
    {
        $this->gateway('btcpay', 'BTCPay', [
            'btcpay_url' => 'https://pay.example.test/', 'btcpay_storeId' => 'store',
            'btcpay_api_key' => 'api-key', 'btcpay_webhook_key' => 'webhook-key',
        ]);
    }

    public function test_btcpay_opens_the_order_only_when_the_invoice_is_settled(): void
    {
        $this->btcpayGateway();
        foreach (['New', 'Processing', 'Expired', 'Invalid'] as $status) {
            $this->btcpay($status)->assertOk();
            $this->assertOpened(false);
        }
        // An error makes BTCPay send the notice again later.
        $this->btcpay('unreachable')->assertServerError();
        $this->btcpay('Settled', '0.01')->assertStatus(400);
        $this->btcpay('Settled', currency: 'CNY')->assertStatus(400);
        $this->assertOpened(false);

        $this->btcpay('Settled')->assertOk();
        $this->assertOpened(true);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'token api-key'));
    }

    public function test_an_order_waits_longer_than_two_hours_for_a_payment_on_its_way(): void
    {
        $this->btcpayGateway();
        $timeout = fn () => (new OrderHandleJob('ORDER001'))->handle();
        $this->order->forceFill(['created_at' => time() - 3 * 3600])->save();
        $this->btcpay('Processing')->assertOk();
        $timeout();
        $this->assertOpened(false);
        $this->btcpay('Settled')->assertOk();
        $this->assertOpened(true);
    }

    public function test_the_wait_for_a_payment_ends_after_a_day_and_late_money_is_reported(): void
    {
        $this->btcpayGateway();
        $this->order->forceFill(['created_at' => time() - 3 * 3600])->save();
        $this->btcpay('Processing')->assertOk();
        $this->order->refresh()->update(['payment_attempt' => ['expires_at' => time() - 1]]);
        (new OrderHandleJob('ORDER001'))->handle();
        $this->assertSame(Order::STATUS_CANCELLED, (int) $this->order->fresh()->status);

        // BTCPay can repeat a notice.
        $this->btcpay('Settled')->assertOk();
        $this->btcpay('Settled')->assertOk();
        $this->assertSame(Order::STATUS_CANCELLED, (int) $this->order->fresh()->status);
        $this->assertSame([['BTCPay', 'USD 10.50', 'ORDER001', 'invoice-1']], $this->reported);
    }

    public function test_a_payment_on_its_way_keeps_the_order_when_the_buyer_tries_another_channel(): void
    {
        $this->btcpayGateway();
        $this->order->forceFill(['created_at' => time() - 3 * 3600])->save();
        $this->btcpay('Processing')->assertOk();

        $manager = app(PluginManager::class);
        $manager->install('epay');
        $manager->enable('epay');
        $manager->initializeEnabledPlugins();
        $epay = Payment::create(['payment' => 'EPay', 'name' => 'EPay', 'uuid' => 'epay', 'enable' => true, 'config' => [
            'url' => 'https://pay.example.test', 'pid' => '1000', 'key' => 'epay-secret', 'type' => 'alipay',
        ]]);
        $this->order->payment_id = $epay->id;
        $this->epayLink(null);
        (new OrderHandleJob('ORDER001'))->handle();
        $this->post('/api/v1/guest/payment/notify/EPay/epay', $this->signedEpay())->assertOk();
        $this->assertOpened(true);
        $this->assertSame([], $this->reported);

        // The first payment arrives as well. The buyer has paid twice.
        $this->btcpay('Settled')->assertOk();
        $this->assertSame([['BTCPay', 'USD 10.50', 'ORDER001', 'invoice-1']], $this->reported);
    }

    public function test_a_payment_refused_because_of_an_unfinished_stripe_payment_is_reported(): void
    {
        $this->btcpayGateway();
        $this->order->update(['payment_attempt' => ['id' => 'attempt', 'state' => 'processing', 'session' => 'cs_1']]);
        $this->btcpay('Settled')->assertStatus(400);
        $this->assertOpened(false);
        $this->assertSame([['BTCPay', 'USD 10.50', 'ORDER001', 'invoice-1']], $this->reported);
    }

    public function test_btcpay_payments_after_the_deadline_are_reported(): void
    {
        $this->btcpayGateway();
        $this->btcpay('Expired')->assertOk();
        $this->assertSame([], $this->reported);
        $this->btcpay('Expired', additionalStatus: 'PaidLate')->assertOk();
        $this->assertOpened(false);
        $this->assertSame([['BTCPay', 'USD 10.50（账单金额，PaidLate）', 'ORDER001', 'invoice-1']], $this->reported);
    }

    public function test_a_failing_notice_does_not_affect_the_payment_message(): void
    {
        $this->btcpayGateway();
        $away = true;
        HookManager::register('payment.notify.unapplied', function () use (&$away) {
            if ($away) {
                throw new \RuntimeException('Telegram is away');
            }
        }, 1);
        $this->order->update(['status' => Order::STATUS_CANCELLED]);
        $this->btcpay('Settled')->assertOk();
        $this->assertSame([], $this->reported);
        $away = false;
        $this->btcpay('Settled')->assertOk();
        $this->assertCount(1, $this->reported);
    }

    public function test_the_payment_for_an_order_opened_by_hand_is_no_surprise(): void
    {
        $this->btcpayGateway();
        $this->order->update(['status' => Order::STATUS_COMPLETED, 'callback_no' => 'manual_operation']);
        $this->btcpay('Settled')->assertOk();
        $this->assertSame([], $this->reported);
    }

    public function test_a_pending_payment_does_not_touch_a_stripe_checkout(): void
    {
        $this->btcpayGateway();
        $attempt = ['id' => 'attempt', 'state' => 'open', 'session' => 'cs_1', 'expires_at' => 1];
        $this->order->update(['payment_attempt' => $attempt]);
        $this->btcpay('Processing')->assertOk();
        $this->assertEquals($attempt, $this->order->fresh()->payment_attempt);
    }

    private function epayGateway(): void
    {
        $this->gateway('epay', 'EPay', [
            'url' => 'https://pay.example.test', 'pid' => '1000', 'key' => 'epay-secret', 'type' => 'alipay',
        ]);
    }

    /** The parameters of the payment link, signature included. */
    private function epayLink(?string $referer): array
    {
        Sanctum::actingAs(User::first());
        $link = $this->postJson('/api/v1/user/order/checkout', [
            'trade_no' => 'ORDER001', 'method' => $this->order->payment_id,
        ], array_filter(['Referer' => $referer]))->assertOk()->json('data');
        parse_str(parse_url($link, PHP_URL_QUERY), $params);

        return $params;
    }

    private function epay(array $params): TestResponse
    {
        return $this->post('/api/v1/guest/payment/notify/EPay/gateway', $params);
    }

    /** A callback with a signature that matches its content. */
    private function signedEpay(array $extra = []): array
    {
        $params = $extra + [
            'money' => '10.00', 'name' => 'ORDER001', 'out_trade_no' => 'ORDER001', 'pid' => '1000',
            'trade_no' => '2026122500001', 'trade_status' => 'TRADE_SUCCESS', 'type' => 'alipay',
        ];
        ksort($params);

        return $params + ['sign' => md5(urldecode(http_build_query($params)) . 'epay-secret'), 'sign_type' => 'MD5'];
    }

    public function test_epay_opens_the_order_for_a_signed_callback(): void
    {
        $this->epayGateway();
        $this->epay(['sign' => md5('wrong')] + $this->signedEpay())->assertUnprocessable();
        $this->assertOpened(false);
        // Some panels send unused fields without a value. They leave them out of the signature.
        $this->epay($this->signedEpay() + ['param' => ''])->assertOk()->assertSee('success');
        $this->assertOpened(true);
    }

    public function test_a_second_epay_payment_for_the_same_order_is_reported(): void
    {
        $this->epayGateway();
        $this->epay($this->signedEpay())->assertOk();
        $this->epay($this->signedEpay())->assertOk();
        $this->assertSame([], $this->reported);
        $this->epay($this->signedEpay(['trade_no' => '2026122500002']))->assertOk()->assertSee('success');
        $this->assertSame([['EPay', 'USD 10.50（订单金额）', 'ORDER001', '2026122500002']], $this->reported);
    }

    public function test_the_return_address_keeps_the_domain_the_buyer_came_from(): void
    {
        $this->epayGateway();
        foreach ([
            'https://mirror.example.test:8443/plan?x=1' => 'https://mirror.example.test:8443/#/order/ORDER001',
            'http://[2001:db8::1]:7001/' => 'http://[2001:db8::1]:7001/#/order/ORDER001',
            'https://x&trade_status=TRADE_SUCCESS/' => 'https://shop.example.test/#/order/ORDER001',
            'javascript://x/' => 'https://shop.example.test/#/order/ORDER001',
        ] as $referer => $expected) {
            $this->assertSame($expected, str_replace('panel.', 'shop.', $this->epayLink($referer)['return_url']));
        }
    }

    /** Buyers see a signature for "...&notify_url=...&return_url=...&..." in their payment link. */
    public static function partsOfAPaymentLink(): array
    {
        return [
            'return address' => [['return_url' => 'https://x']],
            'notification address' => [['notify_url' => 'https://x']],
            'address hidden in a value' => [['param' => '1&return_url=https://x']],
            'address hidden in a name' => [['return_url=https://x&param' => '1']],
        ];
    }

    #[DataProvider('partsOfAPaymentLink')]
    public function test_a_payment_link_cannot_be_turned_into_a_callback(array $part): void
    {
        $this->epayGateway();
        $this->epay($this->signedEpay($part))->assertUnprocessable();
        $this->assertOpened(false);
    }

    public function test_alipay_shows_a_code_and_opens_the_order(): void
    {
        $alipay = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($alipay, $privateKey);
        $bare = fn (string $pem) => preg_replace('/-----.*?-----|\s/', '', $pem);
        $this->gateway('alipay_f2f', 'AlipayF2F', [
            'app_id' => '2021', 'private_key' => $bare($privateKey), 'public_key' => $bare(openssl_pkey_get_details($alipay)['key']),
        ]);
        Http::preventStrayRequests()->fake(['openapi.alipay.com/*' => Http::response([
            'alipay_trade_precreate_response' => ['msg' => 'Success', 'qr_code' => 'https://qr.example.test/1'],
        ])]);
        Sanctum::actingAs(User::first());
        $this->postJson('/api/v1/user/order/checkout', ['trade_no' => 'ORDER001', 'method' => $this->order->payment_id])
            ->assertOk()->assertJson(['type' => 0, 'data' => 'https://qr.example.test/1']);

        $params = [
            'app_id' => '2021', 'notify_id' => 'n1', 'out_trade_no' => 'ORDER001', 'total_amount' => '10.50',
            'trade_no' => 'A1', 'trade_status' => 'TRADE_SUCCESS',
        ];
        openssl_sign(urldecode(http_build_query($params)), $signature, $alipay, OPENSSL_ALGO_SHA256);
        $notify = fn (string $sign) => $this->post('/api/v1/guest/payment/notify/AlipayF2F/gateway', $params + [
            'sign' => $sign, 'sign_type' => 'RSA2',
        ]);
        $notify(base64_encode('forged'))->assertUnprocessable();
        $this->assertOpened(false);
        $notify(base64_encode($signature))->assertOk()->assertSee('success');
        $this->assertOpened(true);
        $notify(base64_encode($signature))->assertOk();
        $this->assertSame([], $this->reported);
    }

    private function coinPayments(array $changes = [], string $query = ''): TestResponse
    {
        $body = http_build_query($changes + [
            'ipn_mode' => 'hmac', 'merchant' => 'merchant', 'status' => '100', 'txn_id' => 'txn-1',
            'item_number' => 'ORDER001', 'amount1' => '10.50', 'currency1' => 'USD', 'buyer_name' => '',
        ]);
        parse_str($body, $fields);

        return $this->call('POST', '/api/v1/guest/payment/notify/CoinPayments/gateway' . $query, $fields, [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_HMAC' => hash_hmac('sha512', $body, 'ipn-secret'),
        ], $body);
    }

    private function coinPaymentsGateway(): void
    {
        $this->gateway('coin_payments', 'CoinPayments', [
            'coinpayments_merchant_id' => 'merchant', 'coinpayments_ipn_secret' => 'ipn-secret',
            'coinpayments_currency' => 'USD',
        ]);
    }

    public static function wrongCoinPayments(): array
    {
        return [
            'a cent instead of the price' => [['amount1' => '0.01']],
            'the price without the fee' => [['amount1' => '10.49']],
            'another currency' => [['currency1' => 'LTCT']],
            'no amount' => [['amount1' => '']],
            'another merchant' => [['merchant' => 'someone-else']],
            'still pending' => [['status' => '1']],
        ];
    }

    #[DataProvider('wrongCoinPayments')]
    public function test_coinpayments_does_not_open_the_order_for(array $changes): void
    {
        $this->coinPaymentsGateway();
        $this->coinPayments($changes, '?amount1=10.50&status=100');
        $this->assertOpened(false);
    }

    public function test_coinpayments_opens_the_order_for_the_full_price(): void
    {
        $this->coinPaymentsGateway();
        $this->coinPayments()->assertOk()->assertSee('IPN OK');
        $this->assertOpened(true);
        $this->coinPayments()->assertOk();
    }

    public function test_coinpayments_holds_the_order_only_when_money_is_on_its_way(): void
    {
        $this->coinPaymentsGateway();
        $this->coinPayments(['status' => '0', 'received_amount' => '0'])->assertOk()->assertSee('IPN OK');
        $this->assertNull($this->order->fresh()->payment_attempt);
        $this->coinPayments(['status' => '1'])->assertOk()->assertSee('IPN OK');
        $this->assertGreaterThan(time() + 80000, $this->order->fresh()->payment_attempt['expires_at']);
    }

    public function test_coinpayments_accepts_a_page_that_was_opened_before_switching_channel(): void
    {
        $this->coinPaymentsGateway();
        $other = Payment::create([
            'payment' => 'EPay', 'name' => 'Other', 'uuid' => 'other', 'enable' => true, 'config' => [],
        ]);
        $this->order->update(['payment_id' => $other->id, 'handling_amount' => 900]);
        $this->coinPayments(['amount1' => '10.00'])->assertOk();
        $this->assertOpened(true);
    }

    public function test_crypto_gateways_charge_in_the_site_currency(): void
    {
        $this->gateway('coinbase', 'Coinbase', ['coinbase_url' => 'https://coinbase.example.test/charges']);
        Http::preventStrayRequests()->fake(['coinbase.example.test/*' => Http::response([
            'data' => ['hosted_url' => 'https://coinbase.example.test/pay'],
        ])]);
        $result = (new PaymentService('Coinbase', $this->order->payment_id))->pay([
            'trade_no' => 'ORDER001', 'total_amount' => 1050, 'user_id' => 1, 'stripe_token' => null,
        ]);
        $this->assertSame('https://coinbase.example.test/pay', $result['data']);
        Http::assertSent(fn (Request $request) => $request['local_price'] === ['amount' => '10.50', 'currency' => 'USD']
            && $request['metadata'] === ['outTradeNo' => 'ORDER001']);
    }
}
