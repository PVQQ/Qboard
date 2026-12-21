<?php

namespace Tests\Feature\Server;

use App\Jobs\StatUserJob;
use App\Models\Server;
use App\Models\StatUser;
use App\Models\User;
use App\Services\TrafficUsage;
use App\Support\TrafficCalendar;
use App\Support\TrafficTheme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TrafficUsageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Server $node;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::create([
            'email'=>'admin@example.test', 'password'=>'fixture', 'uuid'=>fake()->uuid(),
            'token'=>fake()->md5(), 'is_admin'=>1,
        ]);
        Sanctum::actingAs($this->user);
        $this->node = Server::create(['name'=>'Virginia', 'type'=>'vless', 'rate'=>2,
            'host'=>'localhost', 'port'=>443, 'server_port'=>443]);
    }

    public function test_same_rate_nodes_and_old_records_remain_distinct_and_balanced(): void
    {
        $uid = $this->user->id;
        $day = TrafficCalendar::now()->startOfDay()->timestamp;
        StatUser::create(['user_id'=>$uid, 'record_type'=>'d', 'record_at'=>$day,
            'server_rate'=>2, 'u'=>8, 'd'=>10]);
        $other = $this->node->replicate();
        $other->name = 'Tokyo';
        $other->saveOrFail();
        foreach ([$this->node, $this->node, $other] as $server) {
            (new StatUserJob($server->toArray(), [$uid=>[10, 20], 99=>[1000, 2000]], 'vless'))->handle();
        }
        $this->assertSame(4, DB::table(TrafficUsage::TABLE)->count());
        $rows = $this->getJson('/api/v1/user/stat/getTrafficLog?user_id=99')->assertOk()
            ->assertJsonCount(3, 'data')->json('data');
        $rows = collect($rows)->keyBy('server_name');
        $this->assertSame(20, $rows['Virginia']['raw_u']);
        $this->assertSame(40, $rows['Tokyo']['d']);
        $this->assertSame(8, $rows['历史汇总（未记录节点）']['u']);
        $this->assertSame(68, $rows->sum('u'));
        $this->assertSame(130, $rows->sum('d'));
        $this->assertSame(130, (int) StatUser::whereUserId($uid)->sum('d'));
        $path = admin_setting('secure_path', hash('crc32b', config('app.key')));
        $this->postJson("/api/v2/$path/stat/getStatUser", ['user_id'=>$uid,'pageSize'=>2])
            ->assertOk()->assertJsonPath('total', 3)->assertJsonCount(2,'data')
            ->assertJsonStructure(['data'=>[['server_name','raw_d','record_date']]]);
        $other->delete();
        $this->assertContains("节点 #{$other->id}", $this->getJson('/api/v1/user/stat/getTrafficLog')
            ->assertOk()->json('data.*.server_name'));
    }

    public function test_dynamic_rates_and_free_usage_have_exact_raw_totals(): void
    {
        foreach ([0, 0.5, 1.25] as $rate) {
            (new StatUserJob(['id'=>$this->node->id,'rate'=>$rate], [$this->user->id=>[3,7]], 'vless'))->handle();
        }
        $this->getJson('/api/v1/user/stat/getTrafficLog')
            ->assertOk()->assertJsonCount(3,'data')
            ->assertJsonPath('data.0.raw_d',7)->assertJsonPath('data.0.d',0)
            ->assertJsonPath('data.1.d',3)->assertJsonPath('data.2.d',8);
        DB::table(TrafficUsage::TABLE)->update(['record_at'=>1]);
        $this->artisan('reset:log')->assertSuccessful();
        $this->assertSame(0,DB::table(TrafficUsage::TABLE)->count());
    }

    public function test_default_theme_renders_the_node_and_uses_raw_counters(): void
    {
        $dir = storage_path('framework/testing/traffic-' . uniqid());
        File::ensureDirectoryExists($dir . '/assets');
        try {
            TrafficTheme::publish($dir);
            $bundle = File::get($dir . '/assets/umi-traffic.js');
            $this->assertStringContainsString('title:t("节点名称"),key:"server_name"', $bundle);
            $this->assertStringContainsString('boardTransfer(e,"u",Qf)', $bundle);
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
