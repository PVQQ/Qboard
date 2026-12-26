<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderQuoteTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private function plan(string $name, float $price): Plan
    {
        return Plan::create(['name' => $name, 'transfer_enable' => 10, 'show' => 1, 'sell' => 1, 'renew' => 1, 'capacity_limit' => null, 'prices' => [Plan::PERIOD_MONTHLY => $price]]);
    }

    private function member(array $attributes = []): void
    {
        $this->user = User::create($attributes + [
            'email' => 'member@example.test', 'password' => 'fixture', 'uuid' => fake()->uuid(), 'token' => fake()->md5(), 'balance' => 0,
        ]);
        Sanctum::actingAs($this->user);
    }

    private function order(string $action, Plan $plan, ?string $coupon = null): mixed
    {
        return $this->postJson("/api/v1/user/order/$action", ['plan_id' => $plan->id, 'period' => 'month_price', 'coupon_code' => $coupon])
            ->assertOk()->json('data');
    }

    public static function amounts(): array
    {
        return [
            'nothing to take off' => [[], false, ['coupon' => 0, 'member' => 0, 'credit' => 0, 'balance' => 0, 'total' => 1999]],
            // Half of 19.99 is not a whole number of cents.
            'a member discount' => [['discount' => 50], false, ['member' => 1000, 'total' => 999]],
            'a coupon and a member discount' => [['discount' => 15], true, ['coupon' => 200, 'member' => 300, 'total' => 1499]],
            'part of it from the balance' => [['balance' => 500], true, ['coupon' => 200, 'balance' => 500, 'total' => 1299]],
            'a debt' => [['balance' => -500], false, ['balance' => -500, 'total' => 2499]],
            'all of it from the balance' => [['balance' => 5000], false, ['balance' => 1999, 'total' => 0]],
        ];
    }

    #[DataProvider('amounts')]
    public function test_the_quote_is_what_the_order_costs(array $member, bool $withCoupon, array $expected): void
    {
        $plan = $this->plan('Starter', 19.99);
        $coupon = Coupon::create([
            'code' => 'TEN', 'name' => 'Ten off', 'type' => 2, 'value' => 10, 'show' => 1, 'limit_use' => 1, 'started_at' => 0, 'ended_at' => time() + 60,
        ]);
        $this->member($member);
        $quote = $this->order('quote', $plan, $withCoupon ? 'TEN' : null);
        $this->assertSame(1999, $quote['price']);
        $this->assertSame($withCoupon ? 'Ten off' : null, $quote['coupon_name']);
        $this->assertEquals($expected, array_intersect_key($quote, $expected));
        $this->assertSame($quote['price'], $quote['coupon'] + $quote['member'] + $quote['credit'] + $quote['balance'] + $quote['total']);
        // Asking changes nothing.
        $this->assertSame([0, 1, $member['balance'] ?? 0], [Order::count(), $coupon->refresh()->limit_use, $this->user->refresh()->balance]);

        $this->order('save', $plan, $withCoupon ? 'TEN' : null);
        $order = Order::first();
        $this->assertEquals(
            [$quote['total'], $quote['balance'], $quote['coupon'] + $quote['member']],
            [$order->total_amount, (int) $order->balance_amount, (int) $order->discount_amount]
        );
    }

    public function test_the_rest_of_the_current_plan_is_taken_off(): void
    {
        [$old, $new] = [$this->plan('Old', 10), $this->plan('New', 30)];
        $this->member(['plan_id' => $old->id, 'expired_at' => now()->addMonth()->timestamp]);
        Order::create([
            'user_id' => $this->user->id, 'plan_id' => $old->id, 'type' => Order::TYPE_NEW_PURCHASE, 'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'OLD', 'total_amount' => 1000, 'status' => Order::STATUS_COMPLETED,
        ]);
        $quote = $this->order('quote', $new);
        $this->assertGreaterThan(900, $quote['credit']);
        $this->assertSame(3000, $quote['credit'] + $quote['total']);
        $this->order('save', $new);
        // The credit falls a little every second.
        $this->assertEqualsWithDelta($quote['total'], Order::where('plan_id', $new->id)->value('total_amount'), 1);
    }

    public function test_an_unpaid_order_gives_its_balance_back(): void
    {
        $plan = $this->plan('Starter', 10);
        $this->member(['balance' => 300]);
        $this->order('save', $plan);
        $this->assertSame(0, $this->user->refresh()->balance);
        $this->assertSame([300, 700], array_values(array_intersect_key($this->order('quote', $plan), ['balance' => 0, 'total' => 0])));
    }

    public function test_a_plan_closed_for_new_buyers_can_only_be_renewed(): void
    {
        $plan = $this->plan('Starter', 5);
        $plan->update(['sell' => 0]);
        $request = ['plan_id' => $plan->id, 'period' => 'month_price'];
        $this->member();
        foreach (['quote', 'save'] as $action) {
            $this->postJson("/api/v1/user/order/$action", $request)->assertStatus(400);
        }
        $this->assertSame(0, Order::count());

        $this->user->update(['plan_id' => $plan->id, 'expired_at' => time() + 86400]);
        Sanctum::actingAs($this->user->refresh());
        $this->order('quote', $plan);
        $this->order('save', $plan);
        $this->assertSame([Order::TYPE_RENEWAL], Order::pluck('type')->all());
    }

    public static function subscriptionTerms(): array
    {
        return [
            'expired, sales closed' => [-60, ['sell' => 0], false, null],
            'expired, hidden' => [-60, ['show' => 0], false, null],
            'zero seats' => [-60, ['capacity_limit' => 0], false, null],
            'expired, full' => [-60, ['capacity_limit' => 1], true, null],
            'expires now, sales closed' => [0, ['sell' => 0], false, null],
            'expires now, last seat free' => [0, ['capacity_limit' => 1, 'renew' => 0], false, Order::TYPE_NEW_PURCHASE],
            'expired, sales open' => [-60, [], false, Order::TYPE_NEW_PURCHASE],
            'renewals closed' => [3600, ['renew' => 0], false, null],
            'current, full and closed' => [3600, ['sell' => 0, 'capacity_limit' => 1], false, Order::TYPE_RENEWAL],
            'lifetime, sales closed' => [null, ['sell' => 0], false, Order::TYPE_RENEWAL],
        ];
    }

    #[DataProvider('subscriptionTerms')]
    public function test_plan_detail_quote_and_purchase_agree_on_expiry(
        ?int $seconds, array $settings, bool $occupied, ?int $expected
    ): void {
        $this->freezeTime();
        $plan = $this->plan('Starter', 5);
        $plan->update($settings);
        $this->member([
            'plan_id' => $plan->id, 'transfer_enable' => 1024,
            'expired_at' => $seconds === null ? null : now()->timestamp + $seconds,
        ]);
        if ($occupied) {
            $this->user->replicate()->forceFill([
                'email' => 'other@example.test', 'uuid' => fake()->uuid(), 'token' => fake()->md5(), 'expired_at' => null,
            ])->save();
        }
        $status = $expected === null ? 400 : 200;
        $this->getJson('/api/v1/user/plan/fetch?id=' . $plan->id)->assertStatus($status);
        foreach (['quote', 'save'] as $action) {
            $this->postJson("/api/v1/user/order/$action", [
                'plan_id' => $plan->id, 'period' => 'month_price',
            ])->assertStatus($status);
        }
        $this->assertSame($expected === null ? [] : [$expected], Order::pluck('type')->all());
    }

    public function test_a_quote_refuses_what_an_order_refuses(): void
    {
        $plan = $this->plan('Starter', 10);
        $this->member();
        foreach ([['period' => 'year_price'], ['period' => 'other'], ['coupon_code' => 'WRONG'], ['coupon_code' => ['TEN']], ['plan_id' => 404], ['plan_id' => [1]]] as $change) {
            $response = $this->postJson('/api/v1/user/order/quote', $change + ['plan_id' => $plan->id, 'period' => 'month_price']);
            $this->assertGreaterThanOrEqual(400, $response->status());
            $this->assertLessThan(500, $response->status(), $response->content());
            $this->assertStringNotContainsString('Models', $response->json('message'));
        }
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/user/order/quote', ['plan_id' => $plan->id, 'period' => 'month_price'])->assertForbidden();
    }
}
