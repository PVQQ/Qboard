<?php

namespace Tests\Feature\Server;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Models\Server;
use App\Models\Stat;
use App\Models\User;
use App\Services\StatisticalService;
use App\Support\TrafficCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TrafficCalendarTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.traffic_timezone' => 'America/New_York']);
        $this->path = '/api/v2/' . admin_setting('secure_path', hash('crc32b', config('app.key'))) . '/stat';
        Sanctum::actingAs(User::create([
            'email' => 'admin@example.test', 'password' => 'fixture', 'uuid' => fake()->uuid(),
            'token' => fake()->md5(), 'is_admin' => 1,
        ]));
    }

    public function test_noon_rankings_and_midnight_queue_use_the_reporting_day(): void
    {
        $server = Server::create([
            'name' => 'Virginia', 'type' => 'vless', 'host' => 'localhost', 'rate' => 2,
            'port' => 443, 'server_port' => 443,
        ]);
        $noon = CarbonImmutable::parse('2026-07-12 12:30', 'America/New_York');
        $this->travelTo($noon);
        foreach ([-1 => 10, 0 => 20, 1 => 30] as $offset => $amount) {
            $time = $noon->addDays($offset)->startOfDay()->timestamp;
            foreach ([StatServerJob::class, StatUserJob::class] as $job) {
                (new $job($server->toArray(), [1 => [$amount, 0]], 'vless', 'd', $time))->handle();
            }
        }
        foreach (['node' => 1, 'user' => 2] as $type => $rate) {
            $this->getJson("$this->path/getTrafficRank?type=$type&period=today")
                ->assertOk()->assertJsonPath('timezone', 'America/New_York')
                ->assertJsonPath('data.0.value', 20 * $rate)->assertJsonPath('data.0.previousValue', 10 * $rate)
                ->assertJsonPath('data.0.start_time', $noon->startOfDay()->timestamp);
        }
        $this->getJson("$this->path/getStats")->assertOk()->assertJsonPath('data.todayTraffic.total', 20);
        $this->assertSame(20, StatisticalService::getServerRank()[0]['total']);
        $this->assertSame(10, StatisticalService::getServerRank('yesterday')[0]['total']);
        $late = new StatServerJob($server->toArray(), [1 => [0, 7]], 'vless');
        $this->travelTo($noon->addDay());
        unserialize(serialize($late))->handle();
        $this->assertSame(27, StatisticalService::getServerRank('yesterday')[0]['total']);
        $this->assertSame(30, StatisticalService::getServerRank()[0]['total']);
    }

    public function test_calendar_days_and_comparisons_span_both_dst_changes(): void
    {
        foreach (['2026-03-08' => 23, '2026-11-01' => 25] as $date => $hours) {
            $start = CarbonImmutable::parse($date, 'America/New_York');
            $this->travelTo($start->addDay());
            [$from, $to, $previous] = TrafficCalendar::range(new Request(['period' => 'today']));
            $this->assertSame($start->timestamp, $previous);
            $this->assertSame($hours * 3600, $from - $previous);
            $this->assertSame(86400, $to - $from);
            $custom = TrafficCalendar::range(new Request([
                'period' => 'custom', 'start_date' => $date, 'end_date' => $date,
            ]));
            $this->assertSame([$previous, $from], array_slice($custom, 0, 2));
        }
        $this->getJson("$this->path/getTrafficRank?type=node&period=custom&start_date=2026-02-01&end_date=2026-01-31")
            ->assertUnprocessable();
    }

    public function test_statistics_stay_on_the_xboard_day_unless_the_site_chooses_another(): void
    {
        $defined = fn () => (require config_path('app.php'))['traffic_timezone'];
        $zone = date_default_timezone_get();
        try {
            foreach (['UTC', 'America/New_York'] as $server) {
                date_default_timezone_set($server);
                putenv("TZ=$server");
                $this->assertSame('Asia/Shanghai', $defined());
            }
        } finally {
            putenv('TZ');
            date_default_timezone_set($zone);
        }
    }

    public function test_daily_report_holds_the_whole_traffic_day_in_any_zone(): void
    {
        foreach ([
            '2026-07-10' => 'Asia/Shanghai', '2026-07-11' => 'UTC', '2026-07-12' => 'America/New_York',
            // In Santiago, midnight does not exist on the following day.
            '2026-07-13' => 'Pacific/Auckland', '2027-09-04' => 'America/Santiago',
        ] as $date => $zone) {
            config(['app.traffic_timezone' => $zone]);
            $midnight = CarbonImmutable::parse($date, $zone);
            $report = CarbonImmutable::parse($date, 'Asia/Shanghai')->addDay()->addMinutes(10);
            $events = [[$report, 'xboard:statistics']];
            for ($hour = 0; $hour < 24; $hour++) {
                $events[] = [$midnight->addHours($hour)->addMinutes(5), null];
            }
            // The schedule runs on the hour, whatever the local clock does.
            for ($hour = 1; $hour <= 40; $hour++) {
                $events[] = [$midnight->addHours($hour), 'xboard:statistics --traffic'];
            }
            usort($events, fn ($a, $b) => $a[0] <=> $b[0]);
            foreach ($events as [$time, $command]) {
                $this->travelTo($time);
                if ($command) {
                    // The command reads PHP's clock, which travelTo does not change.
                    $command === 'xboard:statistics' ? $this->report($date) : $this->artisan($command)->assertOk();
                } else {
                    (new StatServerJob(['id' => 1, 'rate' => 1], [1 => [600, 400]], 'vless'))->handle();
                }
            }
            $row = Stat::where('record_at', strtotime($date))->sole();
            $this->assertSame(24000, (int) $row->transfer_used_total, $zone);
        }
    }

    public function test_the_daily_total_is_refreshed_every_hour(): void
    {
        $events = array_filter(app(Schedule::class)->events(),
            fn ($event) => str_contains($event->command, 'xboard:statistics --traffic'));
        $this->assertSame(['0 * * * *'], array_values(array_map(fn ($event) => $event->expression, $events)));
    }

    private function report(string $date): void
    {
        $service = new StatisticalService();
        $service->setStartAt(strtotime($date));
        $service->setEndAt(strtotime($date) + 86400);
        Stat::create($service->generateStatData() + ['record_at' => strtotime($date), 'record_type' => 'd']);
    }
}
