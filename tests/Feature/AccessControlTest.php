<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuthService;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    private function account(bool $admin = false): User
    {
        return User::create([
            'email' => $admin ? 'admin@example.test' : 'member@example.test',
            'password' => 'fixture',
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(),
            'is_admin' => $admin,
        ]);
    }

    private function adminPath(): string
    {
        return '/api/v2/' . admin_setting('secure_path', hash('crc32b', config('app.key')));
    }

    public function test_only_an_admin_session_can_read_payment_settings_and_traffic_details(): void
    {
        $member = (new AuthService($this->account()))->generateAuthData();
        $admin = (new AuthService($this->account(true)))->generateAuthData();

        foreach (['/payment/fetch', '/stat/getTrafficRankDetails?type=node&id=1'] as $route) {
            $uri = $this->adminPath() . $route;
            Auth::forgetGuards();
            $this->getJson($uri)->assertForbidden();
            Auth::forgetGuards();
            $this->getJson($uri, ['Authorization' => $member['auth_data']])->assertForbidden();
            Auth::forgetGuards();
            $this->getJson($uri, ['Authorization' => $admin['auth_data']])->assertOk();
        }
    }

    public function test_revoked_api_session_stops_access_to_the_members_traffic_log(): void
    {
        $sessions = new AuthService($this->account());
        $headers = ['Authorization' => $sessions->generateAuthData()['auth_data']];
        $this->getJson('/api/v1/user/stat/getTrafficLog', $headers)->assertOk();
        $sessions->removeAllSessions();
        Auth::forgetGuards();
        $this->getJson('/api/v1/user/stat/getTrafficLog', $headers)->assertForbidden();
    }

    public function test_subscription_rotation_invalidates_the_previous_link_and_does_not_grant_panel_access(): void
    {
        $member = $this->account();
        $path = '/api/v1/client/app/getVersion?token=';
        $original = $member->token;
        $this->getJson($path . $original)->assertOk();
        $member->update(['token' => Helper::guid()]);
        Auth::forgetGuards();
        $this->getJson($path . $original)->assertForbidden();
        $this->getJson($path . $member->token)->assertOk();
        Auth::forgetGuards();
        $this->getJson('/api/v1/user/stat/getTrafficLog', ['Authorization' => 'Bearer ' . $member->token])
            ->assertForbidden();
    }
}
