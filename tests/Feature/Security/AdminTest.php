<?php

namespace Tests\Feature\Security;

use App\Jobs\SendEmailJob;
use App\Models\AdminAuditLog;
use App\Models\Coupon;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Services\Plugin\PluginManager;
use App\Services\ThemeService;
use App\Support\AuditRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;
use ZipArchive;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs($this->admin = $this->account('admin', ['is_admin' => 1]));
    }

    private function account(string $name, array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => "$name@example.test", 'password' => 'fixture',
            'uuid' => fake()->uuid(), 'token' => fake()->md5(),
        ]);
    }

    private function send(string $action, array $data = []): TestResponse
    {
        $path = admin_setting('secure_path', hash('crc32b', config('app.key')));

        return $this->postJson("/api/v2/$path/$action", $data);
    }

    public function test_settings_and_plugin_secrets_stay_out_of_the_audit_log(): void
    {
        app(PluginManager::class)->install('telegram');
        $this->send('config/save', [
            'app_name' => 'My shop', 'server_token' => 'secret-one-123456', 'email_password' => 'secret-two',
            'telegram_bot_token' => 'secret-three', 'turnstile_secret_key' => 'secret-four', 'recaptcha_key' => 'secret-five',
        ])->assertOk();
        $this->send('plugin/config', ['code' => 'telegram', 'config' => ['help_text' => 'secret-six']])->assertOk();

        $entries = AdminAuditLog::pluck('request_data', 'action');
        $this->assertStringNotContainsString('secret-', $entries->implode(' '));
        $saved = json_decode($entries['config.save'], true);
        $this->assertSame(['My shop', '[hidden]'], [$saved['app_name'], $saved['server_token']]);
        $this->assertSame(['code' => 'telegram'], json_decode($entries['plugin.config'], true));
    }

    public function test_node_credentials_are_hidden_at_any_depth(): void
    {
        $this->assertSame([
            'name' => 'Node', 'token' => null, 'password_limit_count' => 5,
            'protocol_settings' => ['reality_settings' => [
                'public_key' => '[hidden]', 'private_key' => '[hidden]', 'short_id' => 'ab',
            ]],
            'cert_config' => '[hidden]',
            'filter' => [['id' => 'token', 'value' => '[hidden]'], ['id' => 'email', 'value' => 'a@example.test']],
        ], AuditRedactor::clean([
            'name' => 'Node', 'token' => null, 'password_limit_count' => 5,
            'protocol_settings' => ['reality_settings' => [
                'public_key' => 'public', 'private_key' => 'private', 'short_id' => 'ab',
            ]],
            'cert_config' => ['cert_mode' => 'dns', 'env' => ['CF_VALUE' => 'provider']],
            'filter' => [['id' => 'token', 'value' => 'eq:abc'], ['id' => 'email', 'value' => 'a@example.test']],
        ], 'server_manage.save'));
    }

    public function test_the_upgrade_hides_secrets_in_existing_audit_entries(): void
    {
        $entry = fn (string $action, string $data) => AdminAuditLog::create([
            'admin_id' => 1, 'action' => $action, 'method' => 'POST', 'uri' => '/', 'request_data' => $data, 'ip' => '::1',
        ])->id;
        $secret = $entry('config.save', '{"app_name":"商店","email_password":"mail-pass"}');
        $plain = $entry('plan.save', '{"name":"Plan"}');
        $broken = $entry('config.save', 'not json');

        (require database_path('migrations/2026_12_25_000000_hide_secrets_in_admin_audit_log.php'))->up();

        $this->assertSame([
            $secret => '{"app_name":"商店","email_password":"[hidden]"}',
            $plain => '{"name":"Plan"}',
            $broken => 'not json',
        ], AdminAuditLog::pluck('request_data', 'id')->all());
    }

    public function test_gateway_keys_are_masked_and_survive_an_edit(): void
    {
        admin_setting(['app_url' => 'https://shop.example.test']);
        $config = ['url' => 'https://pay.example.test', 'pid' => '1000', 'key' => 'epay-secret', 'type' => ''];
        $payment = Payment::create([
            'payment' => 'EPay', 'name' => 'Pay', 'uuid' => 'gateway', 'enable' => true, 'config' => $config,
        ]);
        $path = admin_setting('secure_path', hash('crc32b', config('app.key')));
        $response = $this->getJson("/api/v2/$path/payment/fetch")->assertOk();
        $this->assertStringNotContainsString('epay-secret', $response->getContent());

        $shown = $response->json('data.0.config');
        $this->send('payment/save', [
            'id' => $payment->id, 'payment' => 'EPay', 'name' => 'Pay', 'config' => ['pid' => '2000'] + $shown,
        ])->assertOk();
        $this->assertSame(['epay-secret', '2000'], [$payment->fresh()->config['key'], $payment->fresh()->config['pid']]);

        // A gateway from another plugin can use the same field name. The dots are not its key.
        $this->send('payment/save', [
            'id' => $payment->id, 'payment' => 'OtherPay', 'name' => 'Pay', 'config' => $shown,
        ])->assertStatus(400);
        $this->assertSame('epay-secret', $payment->fresh()->config['key']);
    }

    public function test_bulk_ban_needs_a_target_and_never_locks_out_administrators(): void
    {
        $members = [$this->account('one'), $this->account('two')];
        $banned = fn () => User::where('banned', 1)->orderBy('id')->pluck('email')->all();

        $this->send('user/ban')->assertUnprocessable();
        $this->send('user/ban', ['user_ids' => []])->assertUnprocessable();
        $this->send('user/ban', ['scope' => 'filtered', 'filter' => []])->assertUnprocessable();
        // The search box of the user list sends this for a single space.
        $this->send('user/ban', ['scope' => 'filtered', 'filter' => [['id' => 'email', 'value' => ' ']]])
            ->assertUnprocessable();
        $this->assertSame([], $banned());

        $this->send('user/ban', ['scope' => 'filtered', 'sort' => 'total_used', 'sort_type' => 'ASC', 'filter' => [
            ['id' => 'email', 'value' => 'one@'], ['id' => 'email', 'value' => 'admin@', 'logic' => 'or'],
        ]])->assertOk();
        $this->assertSame(['one@example.test'], $banned());

        $this->send('user/ban', ['scope' => 'selected', 'user_ids' => [$this->admin->id, $members[1]->id]])->assertOk();
        $this->send('user/ban', ['scope' => 'all'])->assertOk();
        $this->assertSame(['one@example.test', 'two@example.test'], $banned());
    }

    public function test_the_export_accepts_a_sorted_and_filtered_list(): void
    {
        $this->account('aaa', ['u' => 5]);
        $this->account('bbb', ['u' => 9]);
        $csv = $this->send('user/dumpCSV', [
            'scope' => 'filtered', 'filter' => [['id' => 'email', 'value' => 'bb'], ['id' => 'email', 'value' => 'aa', 'logic' => 'or']],
            'sort' => 'email', 'sort_type' => 'DESC',
        ])->assertOk()->streamedContent();
        $this->assertMatchesRegularExpression('/aaa@example\.test.*bbb@example\.test/s', $csv);
        $this->assertStringNotContainsString('admin@example.test', $csv);
    }

    // Members are read in pages. In an order that changes meanwhile, some would be skipped and others mailed twice.
    public function test_mass_mail_goes_out_in_a_fixed_order(): void
    {
        Queue::fake();
        $this->account('bbb', ['u' => 5]);
        $this->account('aaa', ['u' => 9]);
        $this->send('user/sendMail', [
            'scope' => 'filtered', 'filter' => [['id' => 'is_admin', 'value' => 'eq:0']],
            'sort' => 'email', 'sort_type' => 'DESC', 'subject' => 'News', 'content' => 'Hello',
        ])->assertOk();
        $this->assertSame(['aaa@example.test', 'bbb@example.test'], Queue::pushed(SendEmailJob::class)->map(
            fn (SendEmailJob $job) => (fn () => $this->params['email'])->call($job)
        )->all());
    }

    public function test_a_failed_request_does_not_leave_a_transaction_open(): void
    {
        $level = DB::transactionLevel();
        $this->send('coupon/update', ['id' => 404])->assertServerError();
        $this->assertSame($level, DB::transactionLevel());

        app('router')->get('/leaky', function () {
            DB::beginTransaction();

            return 'ok';
        });
        $this->get('/leaky')->assertOk();
        $this->assertSame($level, DB::transactionLevel());
    }

    public function test_a_coupon_and_a_personal_discount_cannot_create_credit(): void
    {
        $plan = fn (string $name, int $price) => Plan::create([
            'name' => $name, 'transfer_enable' => 10, 'sell' => 1, 'show' => 1, 'renew' => 1, 'capacity_limit' => null,
            'prices' => [Plan::PERIOD_MONTHLY => $price],
        ]);
        $old = $plan('Old', 10);
        $new = $plan('New', 100);
        Coupon::create([
            'code' => 'FREE', 'name' => 'Free', 'type' => 2, 'value' => 100, 'show' => 1,
            'started_at' => 1, 'ended_at' => time() + 60,
        ]);
        $member = $this->account('member', [
            'plan_id' => $old->id, 'expired_at' => time() + 86400, 'transfer_enable' => 1, 'discount' => 20,
        ]);
        $order = OrderService::createFromRequest($member, $new, 'month_price', 'FREE');
        $this->assertSame([0, 0, 10000], [
            (int) $order->total_amount, (int) $order->surplus_credit, (int) $order->discount_amount,
        ]);
    }

    public function test_theme_and_plugin_names_cannot_leave_their_folder(): void
    {
        File::partialMock()->shouldReceive('deleteDirectory')->with(Mockery::pattern('~/(theme|plugins)/~'))->never();
        $this->send('theme/delete', ['name' => '..'])->assertServerError();
        $this->send('theme/delete', ['name' => '../app'])->assertServerError();
        $this->send('plugin/delete', ['code' => '../storage'])->assertUnprocessable();

        $archive = tempnam(sys_get_temp_dir(), 'theme');
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::OVERWRITE);
        $zip->addFromString('config.json', json_encode(['name' => '../app/planted', 'version' => '1.0.0']));
        $zip->addFromString('dashboard.blade.php', '');
        $zip->close();
        File::shouldReceive('copyDirectory')->never();
        try {
            app(ThemeService::class)->upload(new UploadedFile($archive, 'theme.zip', test: true));
            $this->fail('The theme was accepted.');
        } catch (\Exception $exception) {
            $this->assertSame('Invalid theme name', $exception->getMessage());
        } finally {
            unlink($archive);
        }
    }
}
