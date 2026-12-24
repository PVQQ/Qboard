<?php

namespace Tests\Feature;

use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class V2boardMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('V2board only runs on MySQL.');
        }
        // The update also builds the admin panel, whose submodule is not always checked out.
        Artisan::registerCommand(new class extends Command {
            protected $signature = 'xboard:admin-assets';

            public function handle(): int
            {
                return self::SUCCESS;
            }
        });
        // The other tests must rebuild the schema after this one.
        RefreshDatabaseState::$migrated = false;
        $this->artisan('db:wipe', ['--force' => true]);
        $this->artisan('migrate', ['--force' => true, '--path' => [
            'database/migrations/2019_08_19_000000_create_failed_jobs_table.php',
            'database/migrations/2023_03_19_000000_create_v2_tables.php',
        ]]);
        foreach (['migrations', 'v2_server_vless', 'v2_settings'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::table('v2_server_vmess')->insert([
            'group_id' => '["1"]', 'name' => 'Old node', 'host' => 'node.example.test', 'port' => '443',
            'server_port' => 443, 'tls' => 0, 'rate' => '1', 'network' => 'tcp', 'show' => 1,
            'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    protected function tearDown(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->artisan('db:wipe', ['--force' => true]);
        }
        parent::tearDown();
    }

    public function test_an_imported_v2board_database_is_really_migrated(): void
    {
        $this->artisan('migrateFromV2b', ['version' => '1.7.4'])
            ->expectsOutputToContain('成功从 1.7.4 迁移到Qboard')->assertSuccessful();
        $this->assertSame('Old node', DB::table('v2_server')->value('name'));
        $this->assertTrue(Schema::hasTable('v2_stat_user_server'));
        $this->artisan('migrate:status')->doesntExpectOutputToContain('Pending');
    }

    public function test_an_unfinished_migration_does_not_report_success(): void
    {
        // A leftover table makes a later migration fail.
        DB::statement('CREATE TABLE v2_plugins (id INT)');
        $this->artisan('migrateFromV2b', ['version' => '1.7.4'])
            ->doesntExpectOutputToContain('成功从 1.7.4 迁移')->assertFailed();
        $this->artisan('migrateFromV2b', ['version' => 'unknown'])->assertFailed();
    }
}
