<?php

namespace Tests\Feature\Content;

use App\Models\Knowledge;
use App\Models\User;
use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

abstract class ContentTestCase extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> what the fake translation service was asked to translate */
    protected array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->forgetSettings();
        Http::preventStrayRequests();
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
            'language' => 'en-US', 'category' => 'Start', 'title' => 'First steps', 'body' => 'Hello', 'show' => true, 'translate' => true,
        ]);
    }

    /** @return array<string, mixed> the article as a member gets it */
    protected function read(Knowledge $article, string $query): array
    {
        return $this->getJson("/api/v1/user/knowledge/fetch?id=$article->id&$query")->assertOk()->json('data');
    }

    protected function useModel(array $languages = ['ja-JP']): void
    {
        admin_setting([
            'translation_provider' => 'openai', 'translation_key' => 'key', 'translation_model' => 'model',
            'translation_languages' => implode(',', $languages),
        ]);
    }

    /** Answers like a language model. By default, the translation is the text in capitals. */
    protected function fakeModel(?callable $translate = null): void
    {
        $translate ??= static fn (string $part) => preg_replace_callback('/(?<=^|>)[^<{]+/', static fn (array $text) => strtoupper($text[0]), $part);
        Http::fake(['api.openai.com/*' => function (Request $request) use ($translate) {
            $parts = json_decode($request['messages'][1]['content'], true);
            array_push($this->sent, ...$parts);

            return Http::response(['choices' => [['message' => ['content' => json_encode((object) array_map($translate, $parts))]]]]);
        }]);
    }
}
