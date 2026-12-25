<?php

namespace Tests\Feature\Content;

use App\Models\Knowledge;
use App\Models\User;
use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

abstract class ContentTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->forgetSettings();
    }

    protected function tearDown(): void
    {
        $this->forgetSettings();
        parent::tearDown();
    }

    /** They have their own cache, which outlives the test database. */
    private function forgetSettings(): void
    {
        Cache::store('redis')->forget(Setting::CACHE_KEY);
        $this->app->forgetScopedInstances();
    }

    protected function signIn(bool $admin = false, array $attributes = []): void
    {
        Sanctum::actingAs(User::create($attributes + [
            'email' => fake()->unique()->safeEmail(), 'password' => 'fixture', 'uuid' => fake()->uuid(), 'token' => fake()->md5(), 'is_admin' => $admin,
        ]));
    }

    protected function admin(string $path): string
    {
        return '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . $path;
    }

    protected function article(array $attributes = []): Knowledge
    {
        return Knowledge::create($attributes + [
            'language' => 'en-US', 'category' => 'Start', 'title' => 'First steps', 'body' => 'Hello', 'show' => true, 'all_languages' => true,
        ]);
    }
}
