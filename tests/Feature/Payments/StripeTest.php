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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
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
        string $channel = 'gateway',
    ): TestResponse {
        $session = $changes + [
            'object' => 'checkout.session', 'id' => $this->stripe->latest, 'mode' => 'payment',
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
        return $this->call('POST', "/api/v1/guest/payment/notify/Stripe/$channel", [], [], [], [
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
        $this->delayed();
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
        $this->send('async_payment_succeeded', ['metadata' => $first])->assertStatus(400);
        $this->assertSame(0, $this->receipts);
        $this->assertAlerts(1);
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

    private function assertAlerts(int $count): void
    {
        $alerts = Queue::pushed(SendTelegramJob::class, fn ($job) => str_contains(serialize($job), '未能自动开通订单'));
        $this->assertCount($count, $alerts);
    }

    private function epay(): Payment
    {
        $manager = app(PluginManager::class);
        $manager->install('epay');
        $manager->enable('epay');
        $manager->initializeEnabledPlugins();
        return Payment::create([
            'payment' => 'EPay', 'name' => 'Wallet', 'uuid' => 'wallet', 'enable' => true,
            'config' => ['url' => 'https://epay.example.test', 'pid' => '1', 'key' => 'fixture', 'type' => 'alipay'],
        ]);
    }

    private function switchTo(Payment $payment): TestResponse
    {
        return $this->postJson('/api/v1/user/order/checkout', ['trade_no' => 'ORDER001', 'method' => $payment->id]);
    }

    private function buyerCancels(): TestResponse
    {
        return $this->postJson('/api/v1/user/order/cancel', ['trade_no' => 'ORDER001']);
    }

    private function admin(string $action): TestResponse
    {
        $path = admin_setting('secure_path', hash('crc32b', config('app.key')));
        return $this->postJson("/api/v2/$path/order/$action", ['trade_no' => 'ORDER001']);
    }

    private function delayed(): void
    {
        $this->checkout()->assertOk();
        $this->send('completed', ['payment_status' => 'unpaid'])->assertOk();
        $this->stripe->finish();
    }

    /** Orders use PHP's clock, which travel() does not change. The cache does follow it. */
    private function later(int $minutes): void
    {
        $order = $this->order->fresh();
        $attempt = $order->payment_attempt;
        $attempt['expires_at'] -= $minutes * 60;
        $order->update(['created_at' => $order->created_at - $minutes * 60, 'payment_attempt' => $attempt]);
        $this->travel($minutes)->minutes();
    }

    public function test_switching_channel_closes_the_open_payment_page_first(): void
    {
        $this->checkout()->assertOk();
        $this->switchTo($wallet = $this->epay())->assertOk();
        $this->assertSame('expired', $this->stripe->status());
        $this->assertSame($wallet->id, $this->order->refresh()->payment_id);
        $this->assertNull($this->order->payment_attempt);
    }

    public function test_cancelling_closes_the_open_payment_page_first(): void
    {
        $this->checkout()->assertOk();
        $this->buyerCancels()->assertOk();
        $this->assertSame('expired', $this->stripe->status());
        $this->assertSame(Order::STATUS_CANCELLED, $this->order->refresh()->status);
    }

    public function test_a_page_that_was_already_paid_opens_the_order_instead(): void
    {
        $wallet = $this->epay();
        foreach ([fn () => $this->switchTo($wallet), fn () => $this->buyerCancels()] as $i => $act) {
            $this->order->update([
                'status' => Order::STATUS_PENDING, 'payment_attempt' => null, 'callback_no' => null,
            ]);
            $this->checkout()->assertOk();
            $this->stripe->finish('paid');
            $act()->assertStatus(400);
            $this->assertSame(Order::STATUS_COMPLETED, $this->order->refresh()->status);
            $this->assertSame($this->channel->id, $this->order->payment_id);
            $this->assertSame($i + 1, $this->receipts);
            // The late notice changes nothing.
            $this->send()->assertOk();
            $this->assertSame($i + 1, $this->receipts);
        }
        $this->assertAlerts(0);
    }

    public function test_an_order_keeps_its_open_page_while_stripe_cannot_be_reached(): void
    {
        $wallet = $this->epay();
        $this->checkout()->assertOk();
        foreach ([0, 401, 429, 500, 502] as $outage) {
            $this->stripe->outage = $outage;
            $this->switchTo($wallet)->assertStatus(409);
            $this->buyerCancels()->assertStatus(409);
            $this->admin('cancel')->assertStatus(409);
            $this->admin('paid')->assertStatus(409);
        }
        $this->assertSame('open', $this->order->refresh()->payment_attempt['state']);
        $this->assertSame($this->channel->id, $this->order->payment_id);
        // The page has been dead for an hour, so nobody can pay on it.
        $this->later(121);
        $this->buyerCancels()->assertOk();
    }

    public function test_a_changed_total_or_description_replaces_the_open_page(): void
    {
        $this->checkout()->assertOk();
        $first = $this->stripe->params['metadata']['attempt'];
        $this->channel->update(['handling_fee_fixed' => 50]);
        $this->checkout()->assertOk();
        $second = $this->stripe->params['metadata']['attempt'];
        $this->assertNotSame($first, $second);
        $this->assertSame(1075, $this->stripe->params['line_items'][0]['price_data']['unit_amount']);
        $this->channel->update(['config' => ['description' => 'Renamed'] + $this->channel->config]);
        $this->checkout()->assertOk();
        $this->assertNotSame($second, $this->stripe->params['metadata']['attempt']);
        $this->assertSame(['expired', 'expired', 'open'], array_column($this->stripe->sessions, 'status'));

        // The earlier page was paid a moment before the buyer asked for another one.
        $this->stripe->finish('paid');
        $this->channel->update(['config' => ['description' => 'Again'] + $this->channel->config]);
        $this->checkout()->assertStatus(400);
        $this->assertSame(Order::STATUS_COMPLETED, $this->order->refresh()->status);
        $this->assertSame(1, $this->receipts);
    }

    public function test_payments_for_other_sites_are_acknowledged_and_ignored(): void
    {
        $this->checkout()->assertOk();
        foreach ([
            ['client_reference_id' => null, 'metadata' => []],
            ['client_reference_id' => 'SHOP-7', 'metadata' => []],
            ['client_reference_id' => 'OTHER', 'metadata' => ['trade_no' => 'OTHER', 'user_id' => '1']],
            ['client_reference_id' => null, 'metadata' => [], 'mode' => 'subscription', 'payment_intent' => null],
        ] as $change) {
            $this->send(changes: $change + ['id' => 'cs_elsewhere'])->assertOk();
        }
        $this->send(changes: ['client_reference_id' => 'OTHER'], secret: 'wrong')->assertStatus(422);
        $this->assertSame([], $this->stripe->calls);
        $this->assertSame('open', $this->order->refresh()->payment_attempt['state']);
        $this->assertAlerts(0);
    }

    public function test_money_for_a_cancelled_order_alerts_the_administrator_once(): void
    {
        $this->checkout()->assertOk();
        $this->order->update(['status' => Order::STATUS_CANCELLED]);
        $this->send()->assertOk();
        $this->send()->assertOk();
        $this->assertSame(Order::STATUS_CANCELLED, $this->order->refresh()->status);
        $this->assertAlerts(1);
        Queue::assertPushed(SendTelegramJob::class, fn ($job) => str_contains(serialize($job), 'USD 10.50'));
    }

    public function test_a_lost_result_is_looked_up_hourly_until_it_is_final(): void
    {
        $this->delayed();
        $job = new OrderHandleJob('ORDER001');
        $job->handle();
        $this->assertSame([], $this->stripe->calls);
        $this->later(180);
        $job->handle();
        $job->handle();
        $this->assertSame(['get cs_fixture', 'get pi_fixture'], $this->stripe->calls);
        $this->assertTrue($this->order->refresh()->awaitingPaymentResult());

        $this->stripe->finish('paid');
        $this->later(61);
        $job->handle();
        $this->assertSame(Order::STATUS_COMPLETED, $this->order->refresh()->status);
        $this->assertSame(1, $this->receipts);
    }

    public function test_a_lost_failure_releases_the_order(): void
    {
        $this->delayed();
        $this->stripe->intent = 'requires_payment_method';
        $this->checkout()->assertOk();
        $this->assertSame('open', $this->order->refresh()->payment_attempt['state']);

        $this->send('completed', ['payment_status' => 'unpaid'])->assertOk();
        $this->stripe->finish();
        $this->later(180);
        (new OrderHandleJob('ORDER001'))->handle();
        $this->assertSame(Order::STATUS_CANCELLED, $this->order->refresh()->status);
    }

    public function test_a_lost_success_is_found_before_the_order_times_out(): void
    {
        $this->checkout()->assertOk();
        $this->stripe->finish('paid');
        $this->later(121);
        (new OrderHandleJob('ORDER001'))->handle();
        $this->assertSame(Order::STATUS_COMPLETED, $this->order->refresh()->status);
        $this->assertSame(1, $this->receipts);
    }

    public function test_only_an_administrator_can_override_a_delayed_payment_without_an_answer(): void
    {
        $this->delayed();
        foreach (['cancel', 'paid'] as $action) {
            $this->stripe->outage = null;
            $this->admin($action)->assertStatus(409);
            $this->stripe->outage = 401;
            $this->buyerCancels()->assertStatus(409);
            $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
            $attempt = $this->order->payment_attempt;
            $this->admin($action)->assertOk();
            $this->assertNotSame(Order::STATUS_PENDING, $this->order->refresh()->status);
            $this->order->update(['status' => Order::STATUS_PENDING, 'payment_attempt' => $attempt]);
        }
        // The channel is gone, so nobody can ask Stripe.
        $this->channel->delete();
        $this->buyerCancels()->assertStatus(409);
        $this->admin('cancel')->assertOk();
    }

    public function test_a_page_opened_while_another_is_closing_keeps_the_order(): void
    {
        $wallet = $this->epay();
        $armed = true;
        // A second tab opens a new page after the first is closed and before the order is locked.
        DB::connection()->beforeStartingTransaction(function () use (&$armed) {
            if ($armed && ($this->order->fresh()->payment_attempt['state'] ?? null) === 'closed') {
                $armed = false;
                DB::table('v2_order')->where('id', $this->order->id)->update(['payment_attempt' => json_encode([
                    'id' => 'second', 'state' => 'open', 'session' => 'cs_second', 'expires_at' => time() + 3600,
                ])]);
            }
        });
        foreach ([fn () => $this->switchTo($wallet), fn () => $this->buyerCancels(), fn () => $this->admin('paid')] as $act) {
            $armed = true;
            $this->checkout()->assertOk();
            $act()->assertStatus(409);
            $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
            $this->assertSame('cs_second', $this->order->payment_attempt['session']);
            $this->order->update(['payment_attempt' => null]);
        }
    }

    public function test_money_from_another_gateway_opens_the_order_while_a_stripe_page_is_open(): void
    {
        $this->epay();
        $notice = ['pid' => '1', 'trade_no' => 'EPAY1', 'out_trade_no' => 'ORDER001', 'type' => 'alipay', 'money' => '10.00', 'trade_status' => 'TRADE_SUCCESS'];
        ksort($notice);
        $notice += ['sign' => md5(urldecode(http_build_query($notice)) . 'fixture'), 'sign_type' => 'MD5'];
        // Only an administrator has to wait for the buyer to leave the page. This money is already here.
        $this->checkout()->assertOk();
        $this->get('/api/v1/guest/payment/notify/EPay/wallet?' . http_build_query($notice))->assertOk();
        $this->assertSame(Order::STATUS_COMPLETED, $this->order->refresh()->status);
        $this->assertSame('EPAY1', $this->order->callback_no);
        // If the buyer pays there too, a person has to send that money back.
        $this->send()->assertOk();
        $this->assertAlerts(1);
    }

    public function test_any_stripe_channel_can_credit_an_order_from_another_channel(): void
    {
        Payment::create(['name' => 'Alipay', 'uuid' => 'sibling'] + $this->channel->only(['payment', 'enable', 'config']));
        $this->checkout()->assertOk();
        // Both endpoints get every event on the account. The wrong one may be first.
        $this->send(channel: 'sibling')->assertOk();
        $this->send()->assertOk();
        $this->assertSame(Order::STATUS_COMPLETED, $this->order->refresh()->status);
        $this->assertSame(1, $this->receipts);
        $this->assertAlerts(0);
    }

    public function test_a_database_error_is_retried_without_an_alert(): void
    {
        $this->checkout()->assertOk();
        $this->failNextPaidSave();
        $this->send()->assertStatus(400);
        $this->assertAlerts(0);
        $this->send()->assertOk();
        $this->assertSame(1, $this->receipts);
        $this->assertAlerts(0);
    }

    public function test_a_delayed_payment_from_the_old_plugin_can_still_be_resolved(): void
    {
        foreach (['processing' => 409, 'requires_payment_method' => 200] as $intent => $status) {
            $this->order->refresh()->update([
                'status' => Order::STATUS_PENDING, 'payment_attempt' => null,
                'payment_id' => $this->channel->id, 'handling_amount' => 50,
            ]);
            $this->stripe->legacy = ['trade_no' => 'ORDER001', 'user_id' => (string) $this->order->user_id];
            $this->stripe->sessions['cs_fixture'] = [
                'object' => 'checkout.session', 'id' => 'cs_fixture', 'mode' => 'payment', 'livemode' => true,
                'status' => 'complete', 'payment_status' => 'unpaid', 'amount_total' => 1050, 'currency' => 'usd',
                'payment_intent' => 'pi_fixture', 'client_reference_id' => 'ORDER001', 'metadata' => [],
            ];
            $this->send(changes: ['payment_status' => 'unpaid'])->assertOk();
            $this->assertTrue($this->order->refresh()->awaitingPaymentResult());
            $this->stripe->intent = $intent;
            $this->admin('cancel')->assertStatus($status);
            $this->stripe->outage = 401;
            $this->order->refresh()->status === Order::STATUS_PENDING
                ? $this->admin('cancel')->assertOk() : $this->assertSame(200, $status);
            $this->stripe->outage = null;
        }
    }

    public function test_the_timeout_job_outlasts_its_lookups_and_does_not_repeat_them_every_minute(): void
    {
        $this->checkout()->assertOk();
        $job = new OrderHandleJob('ORDER001');
        $this->assertGreaterThan(3 * CurlClient::instance()->getTimeout(), $job->timeout);
        $this->stripe->outage = 500;
        $this->later(121);
        for ($minute = 0; $minute < 5; $minute++) {
            $job->handle();
        }
        $this->assertCount(1, $this->stripe->calls);
        $this->stripe->outage = null;
        $this->travel(6)->minutes();
        $job->handle();
        $this->assertSame(Order::STATUS_CANCELLED, $this->order->refresh()->status);
    }

    /** Makes the next save of a paid order fail once. */
    private function failNextPaidSave(): void
    {
        $fail = true;
        Order::saving(function (Order $order) use (&$fail) {
            if ($fail && (int) $order->status === Order::STATUS_PROCESSING) {
                $fail = false;
                throw new \RuntimeException('Deadlock found');
            }
        });
    }

    public function test_a_paid_order_is_never_cancelled_because_saving_it_failed(): void
    {
        $this->checkout()->assertOk();
        $this->stripe->finish('paid');
        $this->later(181); // Two hours after the page expired, for example after a queue outage.
        foreach ([fn () => (new OrderHandleJob('ORDER001'))->handle(), fn () => $this->buyerCancels(),
            fn () => $this->admin('cancel')] as $act) {
            $this->failNextPaidSave();
            $act();
            $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
        }
        $this->buyerCancels()->assertStatus(400);
        $this->assertSame(Order::STATUS_COMPLETED, $this->order->refresh()->status);
        $this->assertSame(1, $this->receipts);
        $this->assertAlerts(0);
    }

    public function test_an_old_payment_cannot_open_an_order_that_moved_to_another_gateway(): void
    {
        admin_setting(['currency' => 'JPY']);
        $wallet = $this->epay();
        // The wallet's fee is not a valid Stripe amount in yen.
        $this->order->update(['payment_id' => $wallet->id, 'handling_amount' => 25]);
        $this->stripe->legacy = ['trade_no' => 'ORDER001', 'user_id' => (string) $this->order->user_id];
        $this->channel->update(['config' => ['currency' => 'JPY'] + $this->channel->config]);
        $this->send(changes: ['amount_total' => 10, 'currency' => 'jpy'])->assertStatus(400);
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
        $this->assertAlerts(1);
    }

    public function test_test_money_cannot_open_an_old_order_from_a_live_channel(): void
    {
        $sibling = Payment::create(['name' => 'Sandbox', 'uuid' => 'sandbox', 'config' => [
            'mode' => 'test', 'stripe_sk_test' => 'sk_test_example', 'stripe_test_webhook_secret' => 'whsec_sandbox',
        ] + $this->channel->config] + $this->channel->only(['payment', 'enable']));
        $this->order->update(['payment_id' => $this->channel->id, 'handling_amount' => 50]);
        $this->stripe->legacy = ['trade_no' => 'ORDER001', 'user_id' => (string) $this->order->user_id];
        $this->send(secret: 'whsec_sandbox', live: false, channel: $sibling->uuid)->assertStatus(400);
        $this->assertSame(Order::STATUS_PENDING, $this->order->refresh()->status);
    }

    public function test_an_administrator_can_resolve_a_delayed_order_that_refuses_the_answer(): void
    {
        $this->delayed();
        $this->stripe->finish('paid');
        $this->stripe->sessions['cs_fixture']['amount_total'] = 999;
        $this->buyerCancels()->assertStatus(409);
        $this->assertAlerts(1);
        $this->admin('paid')->assertOk();
        $this->assertSame(Order::STATUS_COMPLETED, $this->order->refresh()->status);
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
