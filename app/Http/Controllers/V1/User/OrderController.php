<?php

namespace App\Http\Controllers\V1\User;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\OrderSave;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\CheckoutSettlement;
use App\Services\CouponService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PlanService;
use App\Services\UserService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function fetch(Request $request)
    {
        $request->validate([
            'status' => 'nullable|integer|in:0,1,2,3',
        ]);
        $orders = Order::with('plan')
            ->where('user_id', $request->user()->id)
            ->when($request->input('status') !== null, function ($query) use ($request) {
                $query->where('status', $request->input('status'));
            })
            ->orderBy('created_at', 'DESC')
            ->get();

        return $this->success(OrderResource::collection($orders));
    }

    public function detail(Request $request)
    {
        $request->validate([
            'trade_no' => 'required|string',
        ]);
        $order = Order::with(['payment', 'plan'])
            ->where('user_id', $request->user()->id)
            ->where('trade_no', $request->input('trade_no'))
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist or has been paid')]);
        }
        $order['try_out_plan_id'] = (int) admin_setting('try_out_plan_id');
        if (!$order->plan) {
            return $this->fail([400, __('Subscription plan does not exist')]);
        }
        if ($order->surplus_order_ids) {
            $order['surplus_orders'] = Order::whereIn('id', $order->surplus_order_ids)->get();
        }
        return $this->success(OrderResource::make($order));
    }

    /** What the order would cost, with all discounts and the balance of the member. */
    public function quote(OrderSave $request)
    {
        $request->validate(['plan_id' => 'exists:App\Models\Plan,id', 'coupon_code' => 'nullable|string']);

        return $this->success(OrderService::quote(
            User::findOrFail($request->user()->id),
            Plan::findOrFail($request->input('plan_id')),
            $request->input('period'),
            $request->input('coupon_code')
        ));
    }

    public function save(OrderSave $request)
    {
        $request->validate([
            'plan_id' => 'required|exists:App\Models\Plan,id',
            'period' => 'required|string'
        ]);

        $user = User::findOrFail($request->user()->id);
        $userService = app(UserService::class);

        if ($userService->isNotCompleteOrderByUserId($user->id)) {
            throw new ApiException(__('You have an unpaid or pending order, please try again later or cancel it'));
        }

        $plan = Plan::findOrFail($request->input('plan_id'));
        $planService = new PlanService($plan);

        $planService->validatePurchase($user, $request->input('period'));

        $order = OrderService::createFromRequest(
            $user,
            $plan,
            $request->input('period'),
            $request->input('coupon_code')
        );

        return $this->success($order->trade_no);
    }

    protected function applyCoupon(Order $order, string $couponCode): void
    {
        $couponService = new CouponService($couponCode);
        if (!$couponService->use($order)) {
            throw new ApiException(__('Coupon failed'));
        }
        $order->coupon_id = $couponService->getId();
    }

    protected function handleUserBalance(Order $order, User $user, UserService $userService): void
    {
        $remainingBalance = $user->balance - $order->total_amount;

        if ($remainingBalance > 0) {
            if (!$userService->addBalance($order->user_id, -$order->total_amount)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $order->balance_amount = $order->total_amount;
            $order->total_amount = 0;
        } else {
            if (!$userService->addBalance($order->user_id, -$user->balance)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $order->balance_amount = $user->balance;
            $order->total_amount = $order->total_amount - $user->balance;
        }
    }

    public function checkout(Request $request)
    {
        $tradeNo = $request->input('trade_no');
        $method = $request->input('method');
        $order = Order::where('trade_no', $tradeNo)
            ->where('user_id', $request->user()->id)
            ->where('status', 0)
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist or has been paid')]);
        }
        if ($order->total_amount < 0) {
            return $this->fail([400, __('Order amount is invalid')]);
        }
        // free process
        if ($order->total_amount <= 0) {
            $orderService = new OrderService($order);
            if (!$orderService->paid($order->trade_no))
                return $this->fail([400, '支付失败']);
            return response([
                'type' => -1,
                'data' => true
            ]);
        }
        $payment = Payment::find($method);
        if (!$payment || !$payment->enable) {
            return $this->fail([400, __('Payment method is not available')]);
        }
        $paymentService = new PaymentService($payment->payment, $payment->id);
        $handling = null;
        if ($payment->handling_fee_fixed || $payment->handling_fee_percent) {
            $handling = (int) round(
                $order->total_amount * ($payment->handling_fee_percent / 100) + $payment->handling_fee_fixed
            );
        }
        // An open payment page belongs to one channel and one total. Close it before either changes.
        $replaces = fn (Order $current) => $current->checkoutOpen()
            && ((int) $current->payment_id !== (int) $payment->id || $current->handling_amount !== $handling);
        if ($order->awaitingPaymentResult() || $replaces($order)) {
            $settled = CheckoutSettlement::run($order);
            if ($settled === CheckoutSettlement::PAID) {
                return $this->fail([400, __('Order does not exist or has been paid')]);
            }
            if ($settled !== CheckoutSettlement::CLEAR) {
                return $this->fail([409, __('Payment is still being confirmed, please try again later')]);
            }
        }
        $order = DB::transaction(function () use ($order, $payment, $handling, $replaces) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ((int) $locked->status !== Order::STATUS_PENDING || $locked->awaitingPaymentResult()
                || $replaces($locked)) {
                return null;
            }
            $locked->handling_amount = $handling;
            if ((int) $locked->payment_id !== (int) $payment->id) {
                $locked->payment_attempt = isset($locked->payment_attempt['state']) ? null : $locked->payment_attempt;
            }
            $locked->payment_id = $payment->id;
            $locked->saveOrFail();
            return $locked;
        });
        if (!$order) {
            return $this->fail([409, __('Order is no longer available for payment')]);
        }
        $result = $paymentService->pay([
            'trade_no' => $tradeNo,
            'total_amount' => isset($order->handling_amount) ? ($order->total_amount + $order->handling_amount) : $order->total_amount,
            'user_id' => $order->user_id,
            'stripe_token' => $request->input('token')
        ]);
        return response([
            'type' => $result['type'],
            'data' => $result['data']
        ]);
    }

    public function check(Request $request)
    {
        $tradeNo = $request->input('trade_no');
        $order = Order::where('trade_no', $tradeNo)
            ->where('user_id', $request->user()->id)
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist')]);
        }
        return $this->success($order->status);
    }

    public function getPaymentMethod()
    {
        $methods = Payment::select([
            'id',
            'name',
            'payment',
            'icon',
            'handling_fee_fixed',
            'handling_fee_percent'
        ])
            ->where('enable', 1)
            ->orderBy('sort', 'ASC')
            ->get();

        return $this->success($methods);
    }

    public function cancel(Request $request)
    {
        if (empty($request->input('trade_no'))) {
            return $this->fail([422, __('Invalid parameter')]);
        }
        $order = Order::where('trade_no', $request->input('trade_no'))
            ->where('user_id', $request->user()->id)
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist')]);
        }
        if ($order->status !== 0) {
            return $this->fail([400, __('You can only cancel pending orders')]);
        }
        $orderService = new OrderService($order);
        if (!$orderService->cancel()) {
            $order->refresh();
            if ((int) $order->status !== Order::STATUS_PENDING) {
                return $this->fail([400, __('You can only cancel pending orders')]);
            }
            if ($order->awaitingPaymentResult() || $order->checkoutOpen()) {
                return $this->fail([409, __('Payment is still being confirmed, please try again later')]);
            }
            return $this->fail([400, __('Cancel failed')]);
        }
        return $this->success(true);
    }
}
