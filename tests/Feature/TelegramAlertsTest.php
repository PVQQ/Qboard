<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramJob;
use App\Models\Plugin as PluginRecord;
use App\Models\Server;
use App\Models\User;
use App\Services\AuthService;
use App\Services\Plugin\PluginManager;
use App\Utils\CacheKey;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelegramAlertsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_CHAT = 900;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Queue::fake();
        $this->travelTo(now()->startOfMinute());
        admin_setting(['telegram_bot_token' => '999:TOKEN', 'app_name' => 'My shop', 'app_url' => 'https://shop.example.test']);
        $manager = app(PluginManager::class);
        $manager->install('telegram');
        $manager->enable('telegram');
        $manager->initializeEnabledPlugins();
        $this->member('admin', ['is_admin' => 1, 'telegram_id' => self::ADMIN_CHAT]);
    }

    private function member(string $name, array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => "$name@example.test", 'password' => 'fixture', 'uuid' => fake()->uuid(),
            'token' => fake()->md5(), 'remind_expire' => 1, 'remind_traffic' => 1,
        ]);
    }

    private function configure(array $config): void
    {
        PluginRecord::where('code', 'telegram')->update(['config' => json_encode($config)]);
    }

    /** Runs one of the plugin's scheduled tasks, if it registered it, and returns the new messages by chat. */
    private function runTask(string $name): array
    {
        Queue::fake();
        $schedule = new Schedule();
        app(PluginManager::class)->registerPluginSchedules($schedule);
        foreach ($schedule->events() as $event) {
            if ($event->description === $name) {
                $event->run($this->app);
            }
        }

        return $this->sent();
    }

    private function sent(): array
    {
        return Queue::pushed(SendTelegramJob::class)->map(
            fn (SendTelegramJob $job) => (fn () => [$this->telegramId, $this->text])->call($job)
        )->groupBy(0)->map(fn ($messages) => $messages->pluck(1)->all())->all();
    }

    private function node(string $name, array $attributes = []): Server
    {
        return Server::create($attributes + [
            'type' => 'vmess', 'name' => $name, 'host' => 'node.example.test', 'port' => '443', 'server_port' => 443,
            'rate' => 1, 'group_ids' => ['1'], 'show' => true, 'protocol_settings' => ['network' => 'tcp', 'tls' => 0],
        ]);
    }

    private function report(Server $node): void
    {
        Cache::put(CacheKey::get('SERVER_VMESS_LAST_CHECK_AT', $node->id), now()->timestamp, 3600);
    }

    /** Lets the panel run for some minutes while only the given nodes report. */
    private function minutes(int $count, Server ...$reporting): array
    {
        $messages = [];
        for ($minute = 0; $minute < $count; $minute++) {
            $this->travel(1)->minutes();
            array_map($this->report(...), $reporting);
            $messages = [...$messages, ...$this->runTask('telegram:nodes')[self::ADMIN_CHAT] ?? []];
        }

        return $messages;
    }

    public function test_an_outage_and_the_recovery_are_each_reported_once(): void
    {
        [$tokyo, $paris] = [$this->node('Tokyo *1*'), $this->node('Paris')];
        $this->node('Never connected');
        $this->node('Child', ['parent_id' => $tokyo->id]);
        $this->assertSame([], $this->minutes(3, $tokyo, $paris));

        $this->assertSame([], $this->minutes(9, $paris));
        $messages = $this->minutes(1, $paris);
        $this->assertCount(1, $messages);
        $this->assertStringContainsString("🔴 *节点离线*\nTokyo \\*1\\* (node.example.test)，最后上报 ", $messages[0]);
        foreach (['Paris', 'Child', 'Never'] as $other) {
            $this->assertStringNotContainsString($other, $messages[0]);
        }
        // The panel forgets the last report after an hour. The outage continues all the same.
        $this->assertSame([], $this->minutes(70, $paris));

        $messages = $this->minutes(5, $tokyo, $paris);
        $this->assertCount(1, $messages);
        $this->assertStringContainsString("🟢 *节点已恢复*\nTokyo \\*1\\* (node.example.test)，离线约 81 分钟", $messages[0]);
    }

    public function test_a_pause_of_the_panel_is_not_reported_as_an_outage(): void
    {
        [$tokyo, $paris] = [$this->node('Tokyo'), $this->node('Paris')];
        $this->minutes(2, $tokyo, $paris);
        $this->travel(12)->minutes();
        $this->assertSame([], $this->runTask('telegram:nodes'));
        // Tokyo reports again, Paris really is gone.
        $messages = $this->minutes(12, $tokyo);
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Paris', $messages[0]);
        $this->assertStringNotContainsString('Tokyo', $messages[0]);
    }

    public function test_node_alerts_follow_the_plugin_settings(): void
    {
        $node = $this->node('Tokyo');
        $minutesUntilAlert = function (string $limit, int $pullInterval = 60) use ($node): int {
            $this->configure(['node_offline_minutes' => $limit]);
            admin_setting(['server_pull_interval' => $pullInterval]);
            $this->minutes(1, $node);
            for ($minute = 1; !$this->minutes(1); $minute++) {
                $this->assertLessThan(60, $minute);
            }

            return $minute;
        };
        $this->assertSame(15, $minutesUntilAlert('15'));
        // Too short for a restart of the panel, not a number, and shorter than the time between two reports.
        $this->assertSame(5, $minutesUntilAlert('1'));
        $this->assertSame(10, $minutesUntilAlert('ten'));
        $this->assertSame(45, $minutesUntilAlert('10', 900));

        $this->configure(['enable_node_notify' => false]);
        $this->assertSame([], $this->minutes(5, $node));
    }

    public function test_a_short_pause_of_the_panel_is_no_outage_even_with_a_low_limit(): void
    {
        $this->configure(['node_offline_minutes' => '1']);
        $node = $this->node('Tokyo');
        $this->minutes(3, $node);
        // The panel restarts just before the next report, and the node needs a minute to try again.
        $this->travel(3)->minutes();
        $this->assertSame([], $this->runTask('telegram:nodes'));
        $this->assertSame([], $this->minutes(1));
        $this->assertSame([], $this->minutes(5, $node));
    }

    public function test_only_a_new_report_ends_an_outage(): void
    {
        $node = $this->node('Tokyo');
        $this->minutes(1, $node);
        $this->assertCount(1, $this->minutes(10));
        $this->configure(['node_offline_minutes' => '30']);
        $this->assertSame([], $this->minutes(40));
        $this->assertStringContainsString('节点已恢复', $this->minutes(1, $node)[0]);
    }

    // Nodes moved from Xboard can have no value here or be switched off, and serve members all the same.
    public function test_every_node_that_reports_is_watched(): void
    {
        $nodes = [$this->node('Tokyo', ['enabled' => false]), $this->node('Paris', ['enabled' => null])];
        $this->minutes(1, ...$nodes);
        $message = $this->minutes(12)[0];
        $this->assertStringContainsString('Tokyo', $message);
        $this->assertStringContainsString('Paris', $message);
    }

    public function test_a_large_outage_fits_in_one_message(): void
    {
        $nodes = array_map(fn (int $i) => $this->node(str_repeat('节', 200) . $i, [
            'host' => str_repeat('n', 200) . '.example.test',
        ]), range(1, 25));
        $this->minutes(1, ...$nodes);
        $messages = $this->minutes(12);
        $this->assertCount(1, $messages);
        $this->assertLessThan(4096, mb_strlen($messages[0]));
        $this->assertStringContainsString('也可能是节点无法访问面板', $messages[0]);
        $this->assertStringContainsString('个节点', $messages[0]);
    }

    public function test_the_tasks_run_on_time_and_on_one_server_only(): void
    {
        $this->configure(['enable_member_remind' => true]);
        $schedule = new Schedule();
        app(PluginManager::class)->registerPluginSchedules($schedule);
        $this->assertSame(
            [['telegram:nodes', '* * * * *', true, true], ['telegram:reminders', '*/10 * * * *', true, true]],
            array_map(fn ($event) => [
                $event->description, $event->expression, $event->onOneServer, $event->withoutOverlapping,
            ], $schedule->events())
        );
    }

    private function signIn(User $user, string $ip, string $device = 'Test browser'): array
    {
        Queue::fake();
        $this->app->instance('request', Request::create('/', server: [
            'REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $device,
        ]));
        (new AuthService($user))->generateAuthData();

        return $this->sent()[self::ADMIN_CHAT] ?? [];
    }

    public function test_an_administrator_sign_in_is_reported_once_per_network(): void
    {
        $admin = User::where('is_admin', 1)->first();
        $messages = $this->signIn($admin, '203.0.113.5');
        $this->assertCount(1, $messages);
        foreach (['管理员从新的网络登录', 'admin@example.test', '203.0.113.5', 'Test browser'] as $part) {
            $this->assertStringContainsString($part, $messages[0]);
        }
        $this->assertSame([], $this->signIn($admin, '203.0.113.77'));
        $this->assertCount(1, $this->signIn($admin, '2001:db8:1::1'));
        $this->assertSame([], $this->signIn($admin, '2001:db8:1:ffff::2'));
        $this->assertCount(1, $this->signIn($admin, '198.51.100.1'));
        // The same visitor, seen by a web server that listens on IPv6.
        $this->assertSame([], $this->signIn($admin, '::ffff:198.51.100.9'));
        $this->assertCount(1, $this->signIn($admin, '::ffff:192.0.2.1'));
        $this->assertSame([], $this->signIn($this->member('someone'), '192.0.2.99'));
    }

    public function test_a_sign_in_cannot_hide_from_the_notice(): void
    {
        $admin = User::where('is_admin', 1)->first();
        // The queue stores messages as JSON, which refuses invalid UTF-8.
        $messages = $this->signIn($admin, '203.0.113.5', "Mozilla/5.0 \xff");
        $this->assertCount(1, $messages);
        $this->assertNotFalse(json_encode($messages[0]));

        // If the queue is away for a moment, the next sign-in from that network is still reported.
        $bus = Bus::getFacadeRoot();
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Redis is away'));
        $this->assertSame([], $this->signIn($admin, '198.51.100.1'));
        Bus::swap($bus);
        $this->assertCount(1, $this->signIn($admin, '198.51.100.1'));
        $this->assertSame([], $this->signIn($admin, '198.51.100.1'));
    }

    public function test_a_failing_notice_does_not_stop_the_sign_in(): void
    {
        $admin = User::where('is_admin', 1)->first();
        Cache::shouldReceive('get')->andThrow(new \RuntimeException('Redis is away'));
        $this->assertStringStartsWith('Bearer ', (new AuthService($admin))->generateAuthData()['auth_data']);
    }

    public function test_members_are_reminded_only_when_the_site_and_the_member_want_it(): void
    {
        $day = 86400;
        $plan = ['plan_id' => 1, 'transfer_enable' => 1000, 'expired_at' => now()->timestamp + 90 * $day];
        $ending = $this->member('ending', ['telegram_id' => 1, 'expired_at' => now()->timestamp + 2.5 * $day] + $plan);
        $busy = $this->member('busy', ['telegram_id' => 2, 'u' => 300, 'd' => 500] + $plan);
        $this->member('quiet', [
            'telegram_id' => 3, 'expired_at' => now()->timestamp + $day, 'u' => 900, 'remind_expire' => 0, 'remind_traffic' => 0,
        ] + $plan);
        $this->member('banned', ['telegram_id' => 4, 'expired_at' => now()->timestamp + $day, 'banned' => 1] + $plan);
        $this->member('expired', ['telegram_id' => 5, 'expired_at' => now()->timestamp - $day, 'u' => 900] + $plan);
        $this->member('later', ['telegram_id' => 6, 'expired_at' => now()->timestamp + 5 * $day] + $plan);
        $this->member('no telegram', ['expired_at' => now()->timestamp + $day] + $plan);

        $this->assertSame([], $this->runTask('telegram:reminders'));

        $this->configure(['enable_member_remind' => true, 'member_remind_days' => '3']);
        $sent = $this->runTask('telegram:reminders');
        $this->assertSame([1, 2], array_keys($sent));
        $this->assertStringContainsString("My shop\n⏰ *套餐即将到期*", $sent[1][0]);
        $this->assertStringContainsString('剩余不到 3 天', $sent[1][0]);
        $this->assertStringContainsString('ending@example.test', $sent[1][0]);
        Queue::assertPushedOn('send_email_mass', SendTelegramJob::class);
        $this->assertStringContainsString('已用 800 B，共 1000 B', $sent[2][0]);

        $this->travel(1)->days();
        $busy->update(['d' => 700]);
        $sent = $this->runTask('telegram:reminders');
        $this->assertSame([2, 6], [array_key_first($sent), 6]);
        $this->assertStringContainsString('流量已用完', $sent[2][0]);
        $this->assertArrayNotHasKey(1, $sent);

        $this->travel(1)->days();
        $busy->update(['u' => 900, 'd' => 0, 'last_reset_at' => now()->timestamp]);
        $sent = $this->runTask('telegram:reminders');
        $this->assertStringContainsString('剩余不到 1 天', $sent[1][0]);
        $this->assertStringContainsString('流量即将用完', $sent[2][0]);

        $ending->update(['expired_at' => now()->timestamp + 2 * $day]);
        $this->assertStringContainsString('剩余不到 2 天', $this->runTask('telegram:reminders')[1][0]);
        $this->assertSame([], $this->runTask('telegram:reminders'));
    }

    public function test_a_plan_without_a_traffic_reset_is_reminded_once(): void
    {
        $this->configure(['enable_member_remind' => true]);
        $this->member('once', ['telegram_id' => 1, 'plan_id' => 1, 'expired_at' => null, 'transfer_enable' => 1000, 'u' => 1000]);
        $this->assertStringContainsString('流量已用完', $this->runTask('telegram:reminders')[1][0]);
        foreach ([41, 200, 100] as $days) {
            $this->travel($days)->days();
            $this->assertSame([], $this->runTask('telegram:reminders'));
        }
    }

    /** The queue refuses messages from the given one on. */
    private function whileTheQueueIsAway(int $accepted, callable $act): void
    {
        $bus = Bus::getFacadeRoot();
        Bus::shouldReceive('dispatch')->andReturnUsing(function ($job) use ($bus, &$accepted) {
            if ($accepted-- > 0) {
                return $bus->dispatch($job);
            }
            throw new \RuntimeException('Redis is away');
        });
        $failed = false;
        try {
            $act();
        } catch (\RuntimeException) {
            $failed = true;
        }
        Bus::swap($bus);
        $this->assertTrue($failed);
    }

    public function test_an_outage_is_still_reported_after_the_queue_was_away(): void
    {
        $node = $this->node('Tokyo');
        $this->minutes(1, $node);
        $this->assertSame([], $this->minutes(9));
        $this->whileTheQueueIsAway(0, fn () => $this->minutes(1));
        $this->assertStringContainsString('节点离线', $this->minutes(1)[0]);
        $this->assertSame([], $this->minutes(3));

        $this->whileTheQueueIsAway(0, fn () => $this->minutes(1, $node));
        $this->assertStringContainsString('节点已恢复', $this->minutes(1, $node)[0]);
        $this->assertSame([], $this->minutes(3, $node));

        // One node is lost and one comes back in the same minute, and only the first message is accepted.
        $paris = $this->node('Paris');
        $this->minutes(1, $node, $paris);
        $this->minutes(10, $paris);
        $this->assertSame([], $this->minutes(9));
        $this->whileTheQueueIsAway(1, fn () => $this->minutes(1, $node));
        $this->assertStringContainsString('Paris', $this->sent()[self::ADMIN_CHAT][0]);
        $messages = $this->minutes(2, $node);
        $this->assertCount(1, $messages);
        $this->assertStringContainsString("节点已恢复*\nTokyo", $messages[0]);
    }

    public function test_reminders_continue_after_the_queue_was_away(): void
    {
        $this->configure(['enable_member_remind' => true]);
        foreach ([1, 2, 3] as $chat) {
            $this->member("member$chat", ['telegram_id' => $chat, 'plan_id' => 1, 'transfer_enable' => 1000, 'expired_at' => now()->timestamp + 3600]);
        }
        $due = function (): bool {
            $schedule = new Schedule();
            app(PluginManager::class)->registerPluginSchedules($schedule);

            return collect($schedule->events())->firstWhere('description', 'telegram:reminders')->filtersPass($this->app);
        };
        $this->travelTo(now()->setTime(11, 30));
        $this->assertTrue($due());
        // The first message is sent, the second is not.
        $this->whileTheQueueIsAway(1, fn () => $this->runTask('telegram:reminders'));
        $this->assertSame([1], array_keys($this->sent()));
        $this->travel(10)->minutes();
        $this->assertTrue($due());
        $this->assertSame([2, 3], array_keys($this->runTask('telegram:reminders')));
        $this->travel(10)->minutes();
        $this->assertFalse($due());

        $this->travelTo(now()->addDay()->setTime(11, 20));
        $this->assertFalse($due());
        $this->travel(10)->minutes();
        $this->assertTrue($due());
    }

    public function test_nothing_is_scheduled_without_a_bot(): void
    {
        admin_setting(['telegram_bot_token' => '']);
        $schedule = new Schedule();
        app(PluginManager::class)->registerPluginSchedules($schedule);
        $this->assertSame([], $schedule->events());
        $this->assertSame([], $this->signIn(User::where('is_admin', 1)->first(), '203.0.113.5'));
    }
}
