<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TrojanMigrationTest extends TestCase
{
    public function test_legacy_transports_survive_both_directions(): void
    {
        // Exercise the historical migration on its own, outside the full application schema.
        $previous = DB::getDefaultConnection();
        config(['database.connections.trojan_fixture' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::setDefaultConnection('trojan_fixture');
        try {
            $migration = require database_path('migrations/2025_01_05_131425_create_v2_server_table.php');
            Schema::create('v2_server', fn ($table) => $table->id());
            $migration->down();

            $fixtures = [
                'ws' => ['path' => '/web', 'headers' => ['Host' => 'ws.example.test']],
                'grpc' => ['serviceName' => 'demo'],
                'tcp' => null,
            ];
            foreach ($fixtures as $network => $settings) {
                DB::table('v2_server_trojan')->insert([
                    'group_id' => '[1]', 'name' => $network, 'rate' => '1',
                    'host' => 'node.example.test', 'port' => '443', 'server_port' => 443,
                    'network' => $network, 'networkSettings' => $settings === null ? null : json_encode($settings),
                    'created_at' => 1700000000, 'updated_at' => 1700000000,
                ]);
            }
            $migration->up();
            foreach (DB::table('v2_server')->get() as $row) {
                $this->assertSame($fixtures[$row->name], json_decode($row->protocol_settings, true)['network_settings']);
            }
            $migration->down();
            $this->assertSame(3, DB::table('v2_server_trojan')->count());
            foreach (DB::table('v2_server_trojan')->get() as $row) {
                $this->assertSame($fixtures[$row->name], $row->networkSettings === null
                    ? null : json_decode($row->networkSettings, true, 512, JSON_THROW_ON_ERROR));
            }
        } finally {
            DB::setDefaultConnection($previous);
            DB::purge('trojan_fixture');
        }
    }

    public function test_already_migrated_trojan_decodes_nested_json_without_rewriting_it(): void
    {
        $settings = ['serviceName' => 'demo'];
        $server = new Server();
        foreach ([json_encode($settings), $settings] as $value) {
            $raw = json_encode(['network' => 'grpc', 'network_settings' => $value]);
            $server->setRawAttributes(['type' => 'trojan', 'protocol_settings' => $raw], true);
            $this->assertSame($settings, $server->protocol_settings['network_settings']);
            $this->assertSame($raw, $server->getRawOriginal('protocol_settings'));
        }
    }
}
