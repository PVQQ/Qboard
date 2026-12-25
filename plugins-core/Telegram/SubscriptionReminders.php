<?php

namespace Plugin\Telegram;

use App\Jobs\SendTelegramJob;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** Tells members in Telegram that their plan is about to end or their traffic is running out. */
final class SubscriptionReminders
{
    private const SENT_ON = 'telegram_reminders_sent_on';

    /** Whether today's reminders are still waiting, because it is early or an attempt has failed. */
    public function due(): bool
    {
        return Cache::get(self::SENT_ON) !== now()->toDateString();
    }

    /** After a failure this can run again. It leaves out the members who already have their message. */
    public function send(int $days): void
    {
        $today = now()->toDateString();
        $now = now()->timestamp;

        $this->members('remind_expire')
            ->whereBetween('expired_at', [$now + 1, $now + $days * 86400])
            ->lazyById(500)
            ->each(function (User $user) use ($now, $days): void {
                $left = (int) ceil(($user->expired_at - $now) / 86400);
                // Once when the period starts and once on the last day. Renewing changes the date and starts over.
                $this->once(
                    $user,
                    "expire:{$user->expired_at}:" . ($left === 1 ? 'last' : 'first'),
                    $days + 1,
                    sprintf(
                        "⏰ *套餐即将到期*\n到期时间：%s（剩余不到 %d 天）\n请及时续费，以免影响使用。",
                        Carbon::createFromTimestamp($user->expired_at, config('app.timezone'))->format('Y-m-d H:i'),
                        $left
                    )
                );
            });

        $this->members('remind_traffic')
            ->where('transfer_enable', '>', 0)
            ->whereRaw('(u + d) >= transfer_enable * 0.8')
            ->where(fn (Builder $query) => $query->whereNull('expired_at')->orWhere('expired_at', '>', $now))
            ->lazyById(500)
            ->each(function (User $user): void {
                $used = $user->u + $user->d;
                $empty = $used >= $user->transfer_enable;
                $this->once(
                    $user,
                    'traffic:' . ($user->last_reset_at ?? 0) . ":{$user->transfer_enable}:" . ($empty ? 'empty' : 'low'),
                    400, // The longest traffic period is a year.
                    sprintf(
                        $empty ? "🚫 *流量已用完*\n已用 %s，共 %s。" : "📊 *流量即将用完*\n已用 %s，共 %s。",
                        Helper::trafficConvert($used),
                        Helper::trafficConvert($user->transfer_enable)
                    )
                );
            });

        Cache::put(self::SENT_ON, $today, 86400);
    }

    private function members(string $wantsReminder): Builder
    {
        return User::query()
            ->whereNotNull('telegram_id')
            ->whereNotNull('plan_id')
            ->where('banned', 0)
            ->where($wantsReminder, 1);
    }

    private function once(User $user, string $event, int $rememberDays, string $message): void
    {
        $key = "telegram_reminder:{$user->id}:$event";
        if (Cache::has($key)) {
            return;
        }
        $url = admin_setting('app_url');
        SendTelegramJob::dispatch(
            (int) $user->telegram_id,
            Markdown::escape((string) admin_setting('app_name', 'Qboard')) . "\n$message\n账号：" . Markdown::escape($user->email)
                . ($url ? "\n$url" : '')
        )->onQueue('send_email_mass'); // The queue for bulk messages, so that they never hold up an alert.
        // Only now. If the queue refuses the message, the member still has to get it.
        Cache::put($key, 1, $rememberDays * 86400);
    }
}
