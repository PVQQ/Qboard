<?php

namespace Tests\Feature\Security;

use App\Jobs\SendEmailJob;
use App\Models\User;
use App\Services\AuthService;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    private const PASSPORT = '/api/v1/passport/auth/';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        admin_setting([
            'email_verify' => 1, 'captcha_enable' => 0, 'stop_register' => 0, 'invite_force' => 0,
            'email_whitelist_enable' => 0, 'email_gmail_limit_enable' => 0, 'register_limit_by_ip_enable' => 0,
            'password_limit_enable' => 1, 'password_limit_count' => 5, 'password_limit_expire' => 60,
        ]);
    }

    private function account(array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => 'member@example.test', 'password' => password_hash('Passw0rd!', PASSWORD_BCRYPT),
            'uuid' => fake()->uuid(), 'token' => fake()->md5(),
        ]);
    }

    private function signIn(User $user): array
    {
        Auth::forgetGuards();

        return ['Authorization' => (new AuthService($user))->generateAuthData()['auth_data']];
    }

    private function seesAccount(array $headers): bool
    {
        Auth::forgetGuards();

        return $this->getJson('/api/v1/user/info', $headers)->isOk();
    }

    private function knownCode(string $code = '100450'): void
    {
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', 'member@example.test'), $code, 300);
    }

    private function register(string $code): string
    {
        return $this->postJson(self::PASSPORT . 'register', [
            'email' => 'member@example.test', 'password' => 'whatever1', 'email_code' => $code,
        ])->json('message');
    }

    private function resetWith(string $code): int
    {
        return $this->postJson(self::PASSPORT . 'forget', [
            'email' => 'member@example.test', 'password' => 'Newpass123', 'email_code' => $code,
        ])->status();
    }

    public function test_the_registration_form_cannot_be_used_to_guess_a_password_reset_code(): void
    {
        $user = $this->account(['is_admin' => 1]);
        $this->knownCode();
        for ($guess = 100000; $guess < 100010; $guess++) {
            $this->assertSame(__('Incorrect email verification code'), $this->register((string) $guess));
        }
        // From here on even the right answer reveals nothing, on either form.
        $this->assertSame(__('Too many incorrect codes, please try again later'), $this->register('100450'));
        $this->assertSame(429, $this->resetWith('100450'));
        $this->assertTrue(password_verify('Passw0rd!', $user->fresh()->password));

        $this->travel(61)->minutes();
        $this->knownCode();
        $this->assertSame(200, $this->resetWith('100450'));
    }

    public function test_a_new_code_does_not_reset_the_count_of_wrong_guesses(): void
    {
        Queue::fake();
        $this->account();
        for ($guess = 0; $guess < 10; $guess++) {
            $this->assertSame(400, $this->resetWith('000000'));
        }
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', ['email' => 'member@example.test'])->assertOk();
        $this->assertSame(429, $this->resetWith(Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', 'member@example.test'))));
    }

    private function redeem(string $link): int
    {
        parse_str(parse_url(str_replace('/#/', '/', $link), PHP_URL_QUERY), $query);

        return $this->getJson(self::PASSPORT . 'token2Login?verify=' . $query['verify'])->status();
    }

    public function test_a_password_reset_ends_every_session_and_login_link(): void
    {
        $headers = $this->signIn($this->account());
        $link = fn () => $this->postJson(self::PASSPORT . 'getQuickLoginUrl', [], $headers)->json('data');
        $this->assertTrue($this->seesAccount($headers));
        [$used, $kept] = [$link(), $link()];
        $this->assertSame([200, 400], [$this->redeem($used), $this->redeem($used)]);

        $this->knownCode();
        $this->assertSame(200, $this->resetWith('100450'));
        $this->assertFalse($this->seesAccount($headers));
        $this->assertSame(400, $this->redeem($kept));
    }

    public function test_login_codes_of_other_plugins_still_work(): void
    {
        Cache::put(CacheKey::get('TEMP_TOKEN', 'from-a-plugin'), $this->account()->id, 60);
        $this->getJson(self::PASSPORT . 'token2Login?verify=from-a-plugin')->assertOk();
    }

    public function test_a_password_set_by_an_administrator_ends_the_members_sessions(): void
    {
        $member = $this->account();
        $admin = $this->account(['email' => 'admin@example.test', 'is_admin' => 1]);
        $sessions = [$this->signIn($member), $this->signIn($admin), $this->signIn($admin)];
        $path = '/api/v2/' . admin_setting('secure_path', hash('crc32b', config('app.key'))) . '/user/update';

        Auth::forgetGuards();
        $this->postJson($path, ['id' => $member->id, 'password' => 'Changed123'], $sessions[1])->assertOk();
        $this->assertFalse($this->seesAccount($sessions[0]));

        Auth::forgetGuards();
        $this->postJson($path, ['id' => $admin->id, 'password' => 'Changed123'], $sessions[1])->assertOk();
        $this->assertTrue($this->seesAccount($sessions[1]));
        $this->assertFalse($this->seesAccount($sessions[2]));
    }

    public function test_the_reset_password_command_ends_every_session(): void
    {
        $headers = $this->signIn($this->account());
        $this->artisan('reset:password', ['email' => 'member@example.test'])->assertSuccessful();
        $this->assertFalse($this->seesAccount($headers));
    }

    public function test_expired_and_banned_sessions_cannot_create_a_login_link(): void
    {
        $user = $this->account();
        $headers = $this->signIn($user);
        $link = fn () => $this->postJson(self::PASSPORT . 'getQuickLoginUrl', [], $headers)->status();
        $this->assertSame(200, $link());
        $user->update(['banned' => 1]);
        $this->assertSame(401, $link());
        $user->update(['banned' => 0]);
        DB::table('personal_access_tokens')->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(401, $link());
    }

    public function test_wrong_passwords_are_limited_for_known_and_unknown_addresses(): void
    {
        $this->account();
        $try = fn (string $email, string $password) => $this->postJson(
            self::PASSPORT . 'login',
            compact('email', 'password')
        )->status();
        foreach (['member@example.test', 'nobody@example.test'] as $email) {
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $this->assertSame(400, $try($email, 'wrong-password'));
            }
            $this->assertSame(429, $try($email, 'Passw0rd!'));
        }
        $this->travel(61)->minutes();
        // A correct password clears the count.
        for ($attempt = 0; $attempt < 7; $attempt++) {
            $this->assertSame(200, $try('member@example.test', 'Passw0rd!'));
        }
    }

    public function test_an_imported_password_hash_is_replaced_at_the_next_login(): void
    {
        $user = $this->account([
            'password' => md5('Passw0rd!salt'), 'password_algo' => 'md5salt', 'password_salt' => 'salt',
        ]);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson(self::PASSPORT . 'login', [
                'email' => 'member@example.test', 'password' => 'Passw0rd!',
            ])->assertOk();
        }
        $user->refresh();
        $this->assertNull($user->password_algo);
        $this->assertNull($user->password_salt);
        $this->assertTrue(password_verify('Passw0rd!', $user->password));
    }

    public function test_a_login_cannot_undo_a_password_reset_at_the_same_moment(): void
    {
        foreach (['md5salt', null] as $algorithm) {
            $user = $this->account([
                'email' => ($algorithm ?? 'bcrypt') . '@example.test', 'password_algo' => $algorithm, 'password_salt' => 'salt',
                'password' => $algorithm ? md5('Passw0rd!salt') : password_hash('Passw0rd!', PASSWORD_DEFAULT),
            ]);
            // The reset comes when the login has read the old password and not yet checked it.
            $new = password_hash('N3w-passw0rd', PASSWORD_DEFAULT);
            $armed = true;
            User::retrieved(function (User $read) use ($user, $new, &$armed) {
                if ($armed && $read->is($user)) {
                    $armed = false;
                    DB::table('v2_user')->where('id', $user->id)->update(['password' => $new, 'password_algo' => null, 'password_salt' => null]);
                }
            });
            $login = fn (string $password) => $this->postJson(self::PASSPORT . 'login', ['email' => $user->email, 'password' => $password]);
            $login('Passw0rd!')->assertStatus(400);
            $this->assertFalse($armed);
            $this->assertSame($new, $user->refresh()->password);
            $this->assertSame(0, $user->tokens()->count());
            $login('N3w-passw0rd')->assertOk();
        }
    }

    public function test_two_devices_can_sign_in_with_an_imported_password_at_once(): void
    {
        $user = $this->account(['password' => md5('Passw0rd!salt'), 'password_algo' => 'md5salt', 'password_salt' => 'salt']);
        $login = fn () => $this->postJson(self::PASSPORT . 'login', ['email' => $user->email, 'password' => 'Passw0rd!']);
        $armed = true;
        User::retrieved(function () use ($login, &$armed) {
            if ($armed) {
                $armed = false;
                $login()->assertOk();
            }
        });
        $login()->assertOk();
        $this->assertFalse($armed);
        $this->assertSame(2, $user->tokens()->count());
    }

    public function test_a_session_that_starts_during_a_password_reset_ends_with_it(): void
    {
        $user = $this->account();
        PersonalAccessToken::creating(function () use ($user) {
            DB::table('v2_user')->where('id', $user->id)->update(['password' => password_hash('N3w-passw0rd', PASSWORD_DEFAULT)]);
            (new AuthService($user))->removeAllSessions();
        });
        $this->postJson(self::PASSPORT . 'login', ['email' => $user->email, 'password' => 'Passw0rd!'])->assertStatus(400);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_no_login_mail_is_sent_without_a_site_address(): void
    {
        Queue::fake();
        admin_setting(['login_with_mail_link_enable' => 1, 'app_url' => '']);
        config(['app.url' => 'http://localhost']);
        $this->account();
        $this->postJson(self::PASSPORT . 'loginWithMailLink', ['email' => 'member@example.test'])->assertServerError();
        Queue::assertNotPushed(SendEmailJob::class);
    }

    public function test_a_login_mail_never_links_to_the_host_named_in_the_request(): void
    {
        Queue::fake();
        admin_setting(['login_with_mail_link_enable' => 1, 'app_url' => '']);
        config(['app.url' => 'https://panel.example.test']);
        $this->account();
        $this->call('POST', self::PASSPORT . 'loginWithMailLink', [
            'email' => 'member@example.test', 'redirect' => 'plan&verify=other',
        ], [], [], ['HTTP_X_FORWARDED_HOST' => 'evil.example', 'REMOTE_ADDR' => '127.0.0.1'])->assertOk();
        Queue::assertPushed(SendEmailJob::class, function (SendEmailJob $job) {
            $link = (fn () => $this->params['template_value']['link'])->call($job);

            return str_starts_with($link, 'https://panel.example.test/#/login?verify=')
                && str_ends_with($link, '&redirect=plan%26verify%3Dother');
        });
    }
}
