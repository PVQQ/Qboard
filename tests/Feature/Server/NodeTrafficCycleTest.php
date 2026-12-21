<?php

namespace Tests\Feature\Server;

use App\Jobs\StatServerJob;
use App\Models\Server;
use App\Models\StatServer;
use App\Models\User;
use App\Services\NodeTrafficCycle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NodeTrafficCycleTest extends TestCase
{
    use RefreshDatabase;

    private function at(string $date): void
    {
        config(['app.traffic_timezone' => 'America/New_York']);
        $this->travelTo(CarbonImmutable::parse($date, 'America/New_York'));
    }

    private function node(int $day = 0): Server
    {
        return Server::create([
            'type' => 'vless', 'host' => 'localhost', 'name' => 'test', 'rate' => 1,
            'port' => 443, 'server_port' => 443, 'u' => 11, 'd' => 22, 'traffic_reset_day' => $day,
        ])->refresh();
    }

    public function test_manual_default_and_month_end_recover_after_downtime(): void
    {
        $this->at('2028-02-10');
        $manual = $this->node();
        $server = $this->node(31);
        $this->at('2028-02-28 23:59');
        $this->assertSame(0, NodeTrafficCycle::resetDue());
        $this->at('2028-03-02');
        $this->artisan('reset:node-traffic')->assertSuccessful();
        $this->assertSame(0, $server->refresh()->d);
        $this->assertSame(22, $manual->refresh()->d);
        $server->update(['d' => 55]);
        $this->at('2028-03-30');
        $this->assertSame(0, NodeTrafficCycle::resetDue());
        $this->assertSame(55, $server->refresh()->d);
        $this->at('2028-03-31 00:00');
        $this->assertSame(1, NodeTrafficCycle::resetDue());
        $this->assertSame(0, NodeTrafficCycle::resetDue());
    }

    public function test_late_reports_only_change_history_and_current_reports_roll_over_once(): void
    {
        $this->at('2026-03-08 23:59:58');
        $server = $this->node(-1);
        $late = new StatServerJob($server->toArray(), [1 => [2, 3]], 'vless');
        $this->at('2026-03-09 00:00:01');
        (new StatServerJob($server->toArray(), [1 => [6, 9]], 'vless'))->handle();
        $late->handle();
        $this->assertSame(0, NodeTrafficCycle::resetDue());
        $this->assertSame(6, $server->refresh()->u);
        $this->assertSame(9, $server->d);
        $this->assertSame(2, StatServer::count());
        $this->assertSame(12, (int) StatServer::sum('d'));
        $this->at('2026-03-10');
        $this->assertSame(1, NodeTrafficCycle::resetDue());
        $this->assertSame(12, (int) StatServer::sum('d'));
    }

    public function test_admin_can_enable_change_and_disable_without_clearing_usage(): void
    {
        $this->at('2026-07-18');
        $server = $this->node();
        $admin = User::create(['email'=>'admin@example.test', 'password'=>'fixture', 'uuid'=>fake()->uuid(),
            'token'=>fake()->md5(), 'is_admin'=>1, 'u'=>123]);
        Sanctum::actingAs($admin);
        $path = '/api/v2/' . admin_setting('secure_path', hash('crc32b', config('app.key'))) . '/server/manage/save';
        $payload = $server->only(['id','type','host','name','rate','port','server_port']);
        $payload['protocol_settings'] = ['network' => 'tcp', 'tls' => 0];
        $this->postJson($path, $payload + ['traffic_reset_day'=>32])->assertUnprocessable();
        foreach ([15, -1, 0] as $day) {
            $this->postJson($path, $payload + ['traffic_reset_day'=>$day])->assertOk();
            $this->assertSame($day, $server->refresh()->traffic_reset_day);
            $this->assertSame(0, NodeTrafficCycle::resetDue());
            $this->assertSame(11, $server->refresh()->u);
        }
        $this->at('2026-08-15');
        $this->assertSame(0, NodeTrafficCycle::resetDue());
        $this->assertSame(123, $admin->refresh()->u);
    }
}
