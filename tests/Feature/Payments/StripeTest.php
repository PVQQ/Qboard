<?php

namespace Tests\Feature\Payments;

use App\Jobs\OrderHandleJob;
use App\Jobs\SendTelegramJob;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\Plugin\HookManager;
use App\Services\Plugin\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\ApiRequestor;
use Tests\TestCase;

class StripeTest extends TestCase
{
    use RefreshDatabase;

    private Payment $channel;
    private Order $order;
    private StripeTransport $stripe;
    private int $receipts = 0;

    protected function setUp(): void
    {
        parent::setUp();
        admin_setting(['currency' => 'USD', 'app_url' => 'https://shop.example.test']);
        $manager = app(PluginManager::class);
        foreach (['stripe', 'telegram'] as $code) {
            $manager->install($code);
            $manager->enable($code);
        }
        $manager->initializeEnabledPlugins();
        ApiRequestor::setHttpClient($this->stripe = new StripeTransport());
        Queue::fake([SendTelegramJob::class]);
        HookManager::register('payment.notify.success', function () {
            $this->receipts++;
        });
        $user = User::create([
            'email' => 'buyer@example.test', 'password' => 'fixture', 'uuid' => fake()->uuid(),
            'token' => fake()->md5(), 'telegram_id' => 123, 'is_admin' => 1,
            'expired_at' => 0, 'transfer_enable' => 0,
        ]);
        Sanctum::actingAs($user);
        $plan = Plan::create([
            'name' => 'Test', 'transfer_enable' => 10, 'sell' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 10],
        ]);
        $this->channel = Payment::create([
            'payment' => 'Stripe', 'name' => 'Cards', 'uuid' => 'gateway', 'enable' => true,
            'handling_fee_fixed' => 25, 'handling_fee_percent' => 2.5,
            'config' => [
                'currency' => 'USD', 'description' => 'Demo', 'stripe_sk_live' => 'sk_live_example',
                'stripe_webhook_secret' => 'whsec_example', 'payment_method' => 'card, alipay',
            ],
        ]);
        $this->order = Order::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY, 'trade_no' => 'ORDER001', 'total_amount' => 1000,
            'status' => Order::STATUS_PENDING,
        ]);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    private function checkout(): TestResponse
    {
        return $this->postJson('/api/v1/user/order/checkout', [
            'trade_no' => $this->order->trade_no,
            'method' => $this->channel->id,
        ]);
    }

    private function send(
        string $type = 'completed',
        array $changes = [],
        string $secret = 'whsec_example',
        bool $live = true,
    ): TestResponse {
        $session = $changes + [
            'object' => 'checkout.session', 'id' => 'cs_fixture', 'mode' => 'payment',
            'payment_status' => 'paid', 'livemode' => $live,
            'amount_total' => 1050, 'currency' => 'usd', 'payment_intent' => 'pi_fixture',
            'client_reference_id' => $this->order->trade_no,
            'metadata' => $this->stripe->params['metadata'] ?? [],
        ];
        $json = json_encode([
            'object' => 'event', 'type' => 'checkout.session.' . $type,
            'livemode' => $live, 'data' => ['object' => $session],
        ], JSON_THROW_ON_ERROR);
        $time = time();
        $signature = hash_hmac('sha256', "$time.$json", $secret);
        return $this->call('POST', '/api/v1/guest/payment/notify/Stripe/gateway', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t=$time,v1=$signature",
        ], $json);
    }

    public function test_another_member_cannot_start_checkout_for_an_existing_order(): void
    {
        $other = User::create([
            'email' => 'other@example.test', 'password' => 'fixture',
            'uuid' => fake()->uuid(), 'token' => fake()->md5(),
        ]);
        Sanctum::actingAs($other);

        $this->checkout()->assertStatus(400)->assertJsonPath('status', 'fail');
        $this->assertSame([], $this->stripe->params);
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
        $this->assertNull($this->order->payment_attempt);
    }

    public function test_upgrading_existing_plugin_preserves_channel_and_legacy_settings(): void
    {
        $manager = app(PluginManager::class);
        $record = \App\Models\Plugin::where('code', 'stripe')->firstOrFail();
        $record->update(['version' => '1.0.27']);
        $before = $this->channel->config;
        $this->assertTrue($manager->update('stripe'));
        $this->assertSame('1.1.0', $record->refresh()->version);
        $this->assertTrue($record->is_enabled);
        $this->assertSame('gateway', $this->channel->refresh()->uuid);
        $form = (new PaymentService('Stripe', $this->channel->id))->form();
        $this->assertSame('live', $form['mode']['value']);
        $this->assertEquals($before, $this->channel->refresh()->config);
        foreach ($before as $key => $value) {
            $secret = in_array($key, ['stripe_sk_live', 'stripe_webhook_secret'], true);
            $this->assertSame($secret ? '••••••••' : $value, $form[$key]['value']);
        }
        $this->checkout()->assertOk();
    }

    public function test_fee_inclusive_checkout_reuses_attempt_and_fulfils_once(): void
    {
        $this->assertContains('Stripe', PaymentService::getAllPaymentMethodNames());
        $this->checkout()->assertOk()->assertJson(['type' => 1, 'data' => 'https://example.test/pay']);
        $params = $this->stripe->params;
        $this->assertSame(1050, $params['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame(['card', 'alipay'], $params['payment_method_types']);
        $this->assertSame('https://shop.example.test/#/order/ORDER001', $params['success_url']);
        $this->assertSame($params['metadata'], $params['payment_intent_data']['metadata']);
        $this->assertContains('Idempotency-Key: ' . $params['metadata']['attempt'], $this->stripe->headers);
        $this->checkout()->assertOk();
        $this->assertSame($params, $this->stripe->params);
        $this->assertArrayNotHasKey('payment_attempt', $this->order->refresh()->toArray());
        $this->send()->assertOk();
        $this->send()->assertOk();
        $this->send('async_payment_succeeded')->assertOk();
        $this->assertSame(Order::STATUS_COMPLETED, $this->order->refresh()->status);
        $this->assertSame('cs_fixture', $this->order->callback_no);
        $this->assertSame(0, $this->stripe->lookups);
        $this->assertSame(1, $this->receipts);
        Queue::assertPushed(SendTelegramJob::class, 1);
        Queue::assertPushed(SendTelegramJob::class, fn ($job) => str_contains(serialize($job), 'USD 10.50'));
    }

    public function test_delayed_payment_survives_the_normal_order_timeout(): void
    {
        $this->checkout()->assertOk();
        $this->send('completed', ['payment_status' => 'unpaid'])->assertOk();
        $this->assertTrue($this->order->refresh()->awaitingPaymentResult());
        $this->assertSame(0, $this->receipts);
        $this->checkout()->assertStatus(409);
        $this->assertFalse((new OrderService($this->order))->cancel());
        $this->order->update(['created_at' => time() - 10000]);
        (new OrderHandleJob($this->order->trade_no))->handle();
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
        $this->send('async_payment_succeeded')->assertOk();
        $this->send('completed', ['payment_status' => 'unpaid'])->assertOk();
        $this->assertSame(Order::STATUS_COMPLETED, $this->order->refresh()->status);
        $this->assertSame(1, $this->receipts);
    }

    public function test_failure_releases_the_order_and_reordered_completion_cannot_reopen_it(): void
    {
        $this->checkout()->assertOk();
        $first = $this->stripe->params['metadata'];
        foreach (['completed', 'async_payment_failed', 'async_payment_failed', 'completed'] as $type) {
            $this->send($type, ['payment_status' => 'unpaid'])->assertOk();
        }
        $this->assertSame('failed', $this->order->refresh()->payment_attempt['state']);
        $this->checkout()->assertOk();
        $this->assertNotSame($first, $this->stripe->params['metadata']);
        $this->send('async_payment_succeeded', ['metadata' => $first])->assertStatus(400);
        $this->assertSame(0, $this->receipts);
        Queue::assertNothingPushed();
    }

    public function test_only_matching_signed_payments_can_open_the_order(): void
    {
        $this->checkout()->assertOk();
        $this->send(secret: 'wrong')->assertStatus(422);
        $this->send(live: false)->assertStatus(422);
        $this->send('expired')->assertOk();
        foreach ([
            ['amount_total' => 1000], ['currency' => 'eur'], ['payment_status' => 'no_payment_required'],
            ['client_reference_id' => 'unknown'], ['livemode' => false], ['mode' => 'subscription'],
            ['id' => 'cs_other'],
        ] as $change) {
            $this->assertFalse($this->send(changes: $change)->isSuccessful());
        }
        foreach (['user_id', 'payment_id', 'attempt'] as $key) {
            $meta = $this->stripe->params['metadata'];
            $meta[$key] = 'other';
            $this->send(changes: ['metadata' => $meta])->assertStatus(400);
        }
        $this->order->update(['payment_id' => $this->channel->id + 1]);
        $this->send()->assertStatus(400);
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
        $this->assertSame(0, $this->receipts);
    }

    public function test_old_sessions_can_use_payment_intent_metadata(): void
    {
        $this->order->update(['payment_id' => $this->channel->id, 'handling_amount' => 50]);
        $this->stripe->legacy = ['trade_no' => 'ORDER001', 'user_id' => (string) $this->order->user_id];
        $this->send()->assertOk();
        $this->assertSame(1, $this->stripe->lookups);
        $this->assertSame(1, $this->receipts);
    }

    public function test_test_mode_is_isolated_and_blocked_in_production(): void
    {
        $this->channel->update(['config' => [
            'mode' => 'test', 'stripe_sk_test' => 'sk_test_example',
            'stripe_test_webhook_secret' => 'whsec_sandbox',
        ] + $this->channel->config]);
        $this->stripe->live = false;
        $this->checkout()->assertOk();
        $this->assertContains('Authorization: Bearer sk_test_example', $this->stripe->headers);
        $this->send()->assertStatus(422);
        $this->send(live: false)->assertStatus(422);
        $this->app['env'] = 'production';
        $this->checkout()->assertStatus(400);
        $this->assertFalse($this->send(secret: 'whsec_sandbox', live: false)->isSuccessful());
        $this->app['env'] = 'testing';
        $this->send(secret: 'whsec_sandbox', live: false)->assertOk();
        $this->assertSame(1, $this->receipts);
    }

    public function test_old_or_cancelled_payments_are_not_silently_credited(): void
    {
        $this->order->update(['payment_id' => $this->channel->id, 'handling_amount' => 50]);
        $this->stripe->legacy = ['trade_no' => 'ORDER001', 'user_id' => (string) $this->order->user_id];
        $this->send(changes: ['amount_total' => 1000])->assertStatus(400);
        $this->assertTrue((new OrderService($this->order))->cancel());
        $this->send()->assertOk();
        $this->assertSame(Order::STATUS_CANCELLED, $this->order->refresh()->status);
        $this->assertSame(0, $this->receipts);
    }

    public function test_config_changes_cannot_silently_change_the_currency_of_an_existing_session(): void
    {
        $this->checkout()->assertOk();
        $this->channel->update(['config' => ['currency' => 'EUR'] + $this->channel->config]);
        $this->checkout()->assertStatus(400);
        $this->send(changes: ['currency' => 'eur'])->assertStatus(400);
        $this->send()->assertOk();
        $this->assertSame(1, $this->receipts);
    }

    public function test_stale_order_models_cannot_both_claim_payment(): void
    {
        $first = new OrderService($this->order);
        $second = new OrderService($this->order->fresh());
        $this->assertTrue($first->paid('one'));
        $this->assertTrue($second->paid('two'));
        $this->assertTrue($first->paymentApplied());
        $this->assertFalse($second->paymentApplied());
        $this->assertSame('one', $this->order->refresh()->callback_no);
    }

    public function test_admin_edits_preserve_masked_credentials_on_the_same_channel_only(): void
    {
        $path = admin_setting('secure_path', hash('crc32b', config('app.key')));
        $base = "/api/v2/$path/payment";
        $original = $this->channel->config + [
            'stripe_sk_test' => 'sk_test_fixture',
            'stripe_test_webhook_secret' => 'whsec_test_fixture',
        ];
        $this->channel->update(['config' => $original]);
        $list = $this->getJson("$base/fetch")->assertOk();
        $form = $this->postJson("$base/getPaymentForm", [
            'payment' => 'Stripe', 'id' => $this->channel->id,
        ])->assertOk();
        $visible = $list->json('data.0.config');
        foreach (['stripe_sk_live', 'stripe_webhook_secret', 'stripe_sk_test', 'stripe_test_webhook_secret'] as $key) {
            $list->assertDontSee($original[$key]);
            $form->assertDontSee($original[$key]);
            $this->assertNotEmpty($visible[$key]);
            $this->assertSame($visible[$key], $form->json("data.$key.value"));
        }

        $payload = ['name' => 'Cards', 'payment' => 'Stripe', 'config' => $visible];
        $this->postJson("$base/save", $payload)->assertStatus(400);
        $payload['id'] = $this->channel->id;
        $this->postJson("$base/save", $payload)->assertOk();
        $this->assertEquals($original, $this->channel->refresh()->config);
        $payload['config']['stripe_sk_test'] = 'sk_test_new';
        $this->postJson("$base/save", $payload)->assertOk();
        $original['stripe_sk_test'] = 'sk_test_new';
        $this->assertEquals($original, $this->channel->refresh()->config);
    }

    public function test_gateway_credentials_do_not_go_into_the_audit_log(): void
    {
        $path = admin_setting('secure_path', hash('crc32b', config('app.key')));
        $this->postJson("/api/v2/$path/payment/save", [
            'id' => $this->channel->id, 'payment' => 'Stripe',
            'name' => 'Card', 'config' => $this->channel->config,
        ])->assertOk();
        $audit = \App\Models\AdminAuditLog::where('action', 'payment.save')->firstOrFail();
        $data = json_decode($audit->request_data, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Stripe', $data['payment']);
        $this->assertArrayNotHasKey('config', $data);
    }

    public function test_expired_sessions_allow_the_normal_timeout(): void
    {
        $this->checkout()->assertOk();
        $attempt = $this->order->refresh()->payment_attempt;
        $this->order->update(['created_at' => time() - 9000]);
        $job = new OrderHandleJob($this->order->trade_no);
        $job->handle();
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
        $attempt['expires_at'] = time() - 1;
        $this->order->update(['payment_attempt' => $attempt]);
        $job->handle();
        $this->assertSame(Order::STATUS_CANCELLED, $this->order->refresh()->status);
    }

    public function test_replayed_pending_result_cannot_change_a_terminal_failure(): void
    {
        $this->checkout()->assertOk();
        $this->send('async_payment_failed', ['payment_status' => 'unpaid'])->assertOk();
        $this->send(changes: ['payment_status' => 'unpaid'])->assertOk();
        $this->assertSame('failed', $this->order->refresh()->payment_attempt['state']);
        $this->assertTrue((new OrderService($this->order))->cancel());
    }

    public static function currencies(): array
    {
        return [
            ['USD', 1025, 1025], ['GBP', 1025, 1025], ['JPY', 1000, 10],
            ['KRW', 1000, 10], ['ISK', 1000, 1000], ['UGX', 1000, 1000],
            ['JPY', 1025, null], ['ISK', 1025, null], ['UGX', 1025, null],
        ];
    }

    #[DataProvider('currencies')]
    public function test_currency_amounts(string $currency, int $amount, ?int $expected): void
    {
        admin_setting(['currency' => $currency]);
        $this->order->update(['total_amount' => $amount]);
        $this->channel->update([
            'handling_fee_fixed' => 0, 'handling_fee_percent' => 0,
            'config' => ['currency' => $currency] + $this->channel->config,
        ]);
        if ($expected === null) {
            $this->checkout()->assertStatus(400);
            $this->assertSame([], $this->stripe->params);
            return;
        }
        $this->checkout()->assertOk();
        $this->assertSame($expected, $this->stripe->params['line_items'][0]['price_data']['unit_amount']);
        $this->send(changes: ['amount_total' => $expected, 'currency' => strtolower($currency)])->assertOk();
        $this->assertSame(1, $this->receipts);
    }
}
