<?php

namespace Tests\Feature\Server;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Models\Server;
use App\Models\StatServer;
use App\Models\User;
use App\Support\TrafficCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TrafficRankDetailsTest extends TestCase
{
    use RefreshDatabase;

    private string $path;
    private User $admin;
    private User $buyer;
    private Server $first;
    private Server $second;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.traffic_timezone'=>'America/New_York']);
        $this->path = '/api/v2/' . admin_setting('secure_path', hash('crc32b', config('app.key'))) . '/stat';
        $user = fn ($name, $admin) => User::create([
            'email'=>"$name@example.test", 'is_admin'=>$admin, 'password'=>'fixture',
            'uuid'=>fake()->uuid(), 'token'=>fake()->md5(),
        ]);
        $this->admin = $user('admin', 1);
        $this->buyer = $user('buyer', 0);
        $node = fn ($name) => Server::create(['name'=>$name, 'type'=>'vless','host'=>'localhost',
            'port'=>443, 'server_port'=>443, 'rate'=>1]);
        $this->first = $node('Virginia');
        $this->second = $node('Tokyo');
        Sanctum::actingAs($this->admin);
    }

    private function report(Server $node, float $rate, array $data, int $offset = 0): void
    {
        $time = TrafficCalendar::now()->startOfDay()->addDays($offset)->timestamp;
        $node->rate = $rate;
        foreach ([StatServerJob::class, StatUserJob::class] as $job) {
            (new $job($node->toArray(), $data, 'vless', 'd', $time))->handle();
        }
    }

    public function test_both_directions_group_over_rates_and_match_the_selected_ranking_window(): void
    {
        $buyer = $this->buyer->id;
        $admin = $this->admin->id;
        $this->report($this->first, 0.5, [$buyer=>[10,90], $admin=>[2,8]]);
        $this->report($this->first, 0, [$buyer=>[10,10]]);
        $this->report($this->second, 2, [$buyer=>[5,35]]);
        $this->report($this->second, 2, [$buyer=>[0,1000]], -1);
        $this->report($this->first, 2, [$buyer=>[0,2000]], 1);
        foreach (['node'=>130, 'user'=>130] as $type => $value) {
            $rank = $this->getJson("$this->path/getTrafficRank?type=$type&period=today")
                ->assertOk()->assertJsonPath('data.0.value', $value)->json('data.0');
            $query = http_build_query(['type'=>$type, 'id'=>$rank['id'],
                'start_time'=>$rank['start_time'], 'end_time'=>$rank['end_time']]);
            $this->getJson("$this->path/getTrafficRankDetails?$query")->assertOk()
                ->assertJsonPath('data.entries',2)->assertJsonPath('data.difference',0)
                ->assertJsonPath('data.rows.0.name', $type === 'node' ? $this->buyer->email : 'Tokyo')
                ->assertJsonPath('data.rows.0.actual', $type === 'node' ? 120 : 40)
                ->assertJsonPath('data.rows.0.billed', $type === 'node' ? 50 : 80);
        }
        $url = "$this->path/getTrafficRankDetails?type=user&id=$buyer&period=today&sort=actual&page_size=1";
        $this->getJson($url)->assertOk()->assertJsonPath('data.rows.0.name','Virginia')
            ->assertJsonPath('data.actual',160)->assertJsonPath('data.billed',130)
            ->assertJsonPath('data.rows.0.upload',20)->assertJsonPath('data.rows.0.download',100);
        $this->getJson($url.'&page=2')->assertOk()->assertJsonPath('data.rows.0.name','Tokyo');
    }

    public function test_old_totals_are_not_assigned_to_an_arbitrary_user(): void
    {
        StatServer::create(['server_id'=>$this->first->id,'record_at'=>TrafficCalendar::now()->startOfDay()->timestamp,
            'server_type'=>'vless','record_type'=>'d','u'=>11,'d'=>19]);
        $url = "$this->path/getTrafficRankDetails?type=node&id={$this->first->id}&period=today";
        $this->getJson($url)->assertOk()->assertJsonPath('data.difference',30)->assertJsonCount(0,'data.rows');
    }

    public function test_details_are_admin_only_and_validate_sort_order_and_page_bounds(): void
    {
        $url = "$this->path/getTrafficRankDetails?type=node&id=1";
        foreach (['sort=other', 'page=0', 'page_size=101', 'start_time=1744000000'] as $param) {
            $this->getJson("$url&$param")->assertUnprocessable();
        }
        Sanctum::actingAs($this->buyer);
        $this->getJson($url)->assertForbidden();
    }
}
