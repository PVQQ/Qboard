<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\User;
use App\Services\DeviceStateService;
use App\Services\NodeRegistry;
use App\Services\NodeSyncService;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

class ServerHandshakeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        admin_setting([
            'server_token' => 'server-token',
            'server_ws_enable' => 0,
        ]);
    }

    public function test_v2_handshake_accepts_token_only_without_node(): void
    {
        $response = $this->postJson('/api/v2/server/handshake', [
            'token' => 'server-token',
        ]);

        $response->assertOk()->assertJsonStructure(['websocket' => ['enabled']]);
    }

    public function test_v2_handshake_rejects_invalid_token(): void
    {
        $response = $this->postJson('/api/v2/server/handshake', [
            'token' => 'wrong-token',
        ]);

        $response->assertStatus(422);
    }

    public function test_v2_report_works_without_node_type(): void
    {
        Bus::fake();

        $server = $this->makeServer();

        $response = $this->postJson('/api/v2/server/report', [
            'token' => 'server-token',
            'node_id' => $server->id,
        ]);

        $response->assertOk()->assertJson(['data' => true]);
    }

    public function test_v2_report_ignores_node_type_field(): void
    {
        Bus::fake();

        $server = $this->makeServer();

        // legacy node clients may still send node_type; V2 must accept it as no-op.
        $response = $this->postJson('/api/v2/server/report', [
            'token' => 'server-token',
            'node_id' => $server->id,
            'node_type' => 'this-would-be-rejected-by-v1',
        ]);

        $response->assertOk()->assertJson(['data' => true]);
    }

    public function test_v2_report_rejects_unknown_node(): void
    {
        $response = $this->postJson('/api/v2/server/report', [
            'token' => 'server-token',
            'node_id' => 999999,
        ]);

        $response->assertStatus(400);
        $response->assertJson(['message' => 'Server does not exist']);
    }

    public function test_machine_api_is_removed_and_no_credentials_fall_back_to_node_auth(): void
    {
        $this->assertEmpty(array_filter(
            Route::getRoutes()->getRoutes(),
            fn ($route) => str_contains($route->uri(), 'server/machine')
        ));
        foreach (['machine-token', 'server-token'] as $token) {
            $this->postJson('/api/v2/server/handshake', [
                'machine_id' => 1, 'token' => $token,
            ])->assertUnprocessable()->assertJsonValidationErrors('machine_id');
        }
        $conn = \Mockery::mock(TcpConnection::class);
        $conn->shouldReceive('close')->once()->withArgs(fn ($s) => str_contains($s, 'standalone nodes only'));
        (new NodeWorker('127.0.0.1', 0))->onWebSocketConnect($conn, '/ws?machine_id=1&token=server-token');
    }

    public function test_preflight_stops_before_migrations_and_keeps_old_records_intact(): void
    {
        $node = $this->makeServer();
        $this->artisan('qboard:preflight')->assertSuccessful();
        $id = DB::table('v2_server_machine')->insertGetId([
            'name' => 'legacy', 'token' => 'machine-token', 'is_active' => true,
        ]);
        $this->artisan('qboard:preflight')->assertFailed();
        DB::table('v2_server_machine')->where('id', $id)->update(['is_active' => false]);
        DB::table('v2_server')->where('id', $node->id)->update(['machine_id' => $id]);
        $this->artisan('xboard:update')->assertFailed();
        $this->assertDatabaseHas('v2_server', ['id' => $node->id, 'machine_id' => $id]);
        $this->assertDatabaseHas('v2_server_machine', ['id' => $id, 'token' => 'machine-token']);
        DB::table('v2_server')->where('id', $node->id)->update(['machine_id' => null]);
        $this->artisan('qboard:preflight')->assertSuccessful();
        $this->assertDatabaseCount('v2_server_machine', 1);
    }

    public function test_admin_cannot_rebind_nodes_and_old_forms_can_send_null(): void
    {
        $node = $this->makeServer();
        Sanctum::actingAs(User::create([
            'email' => 'admin@example.test', 'password' => 'fixture', 'is_admin' => 1,
            'uuid' => fake()->uuid(), 'token' => fake()->md5(),
        ]));
        $base = '/api/v2/' . admin_setting('secure_path', hash('crc32b', config('app.key'))) . '/server/manage';
        $payload = $node->only(['id', 'type', 'host', 'name', 'rate', 'port', 'server_port']);
        $payload['protocol_settings'] = ['network' => 'tcp', 'tls' => 0];
        $this->postJson("$base/save", $payload + ['machine_id' => 1])->assertUnprocessable();
        $this->postJson("$base/update", ['id' => $node->id, 'machine_id' => 1])->assertUnprocessable();
        $this->postJson("$base/batchUpdate", ['ids' => [$node->id], 'machine_id' => 1])->assertUnprocessable();
        $this->postJson("$base/save", $payload + ['machine_id' => null])->assertOk();
        $this->postJson("$base/update", ['id' => $node->id, 'show' => 1])->assertOk();
        $this->assertDatabaseHas('v2_server', ['id' => $node->id, 'show' => 1, 'machine_id' => null]);
    }

    public function test_standalone_clients_still_fetch_and_report_over_v1_and_v2(): void
    {
        Bus::fake();
        $node = $this->makeServer();
        $auth = "?token=server-token&node_id={$node->id}";
        foreach (['/api/v1/server/UniProxy' => $auth . '&node_type=vmess', '/api/v2/server' => $auth] as $base => $query) {
            $this->getJson("$base/config$query")->assertOk()->assertJsonStructure(['base_config']);
            $this->getJson("$base/user$query")->assertOk()->assertJsonStructure(['users']);
            $this->getJson("$base/alivelist$query")->assertOk()->assertJsonStructure(['alive']);
            $this->postJson("$base/push$query", [1 => [120, 200]])->assertOk();
            $this->postJson("$base/alive$query", [1 => ['192.0.2.1']])->assertOk();
        }
    }

    public function test_websocket_keeps_sync_and_device_state_on_legacy_code_and_reconnect(): void
    {
        $node = $this->makeServer();
        $code = $node->id + 100;
        DB::table('v2_server')->where('id', $node->id)->update(['code' => (string) $code]);
        $worker = new NodeWorker('127.0.0.1', 0);
        $devices = $this->mock(DeviceStateService::class);
        $devices->shouldReceive('clearAllNodeDevices')->andReturn([]);
        $events = [];
        $connect = function () use ($worker, $code, &$events) {
            $conn = \Mockery::mock(TcpConnection::class);
            $conn->shouldReceive('getRemoteIp')->andReturn('127.0.0.1');
            $conn->shouldReceive('close')->andReturnNull();
            $conn->shouldReceive('send')->andReturnUsing(function ($payload) use (&$events) {
                $events[] = json_decode($payload, true);
                return true;
            });
            $worker->onWebSocketConnect($conn, "/ws?node_id={$code}&token=server-token");
            return $conn;
        };

        try {
            $first = $connect();
            $this->assertSame(['auth.success', 'sync.config', 'sync.users'], array_column($events, 'event'));
            $this->assertSame($code, $events[0]['data']['node_id']);
            $second = $connect();
            // The close callback for the old socket can arrive after re-registration.
            $worker->onClose($first);
            $this->assertSame($second, NodeRegistry::get($node->id));
            $this->assertTrue(NodeSyncService::isNodeOnline($node->id));
            $devices->shouldHaveReceived('clearAllNodeDevices')->with($node->id)->twice();
            $worker->onClose($second);
            $worker->onMessage($first, '{"event":"pong"}');
            $this->assertFalse(NodeSyncService::isNodeOnline($node->id));
            $this->assertNull(NodeRegistry::get($node->id));
        } finally {
            NodeRegistry::remove($code);
            NodeRegistry::remove($node->id);
        }
    }

    private function makeServer(): Server
    {
        return Server::create([
            'name' => 'test-node',
            'type' => Server::TYPE_VMESS,
            'host' => '127.0.0.1',
            'port' => 443,
            'server_port' => 443,
            'rate' => '1',
            'group_ids' => ['1'],
            'enabled' => true,
        ]);
    }
}
