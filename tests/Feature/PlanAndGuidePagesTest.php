<?php

namespace Tests\Feature;

use App\Models\Knowledge;
use App\Models\Plan;
use App\Models\User;
use App\Services\ThemeService;
use App\Support\ThemePages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlanAndGuidePagesTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(array $attributes = []): void
    {
        Sanctum::actingAs(User::create($attributes + [
            'email' => 'member@example.test', 'password' => 'fixture', 'uuid' => fake()->uuid(), 'token' => fake()->md5(),
        ]));
    }

    private function article(string $language, string $title, bool $show = true): Knowledge
    {
        return Knowledge::create([
            'language' => $language, 'category' => 'Start', 'title' => $title, 'body' => 'Text', 'show' => $show,
        ]);
    }

    private function titles(string $language): array
    {
        return collect($this->getJson('/api/v1/user/knowledge/fetch?language=' . $language)->assertOk()->json('data'))
            ->flatten(1)->pluck('title')->all();
    }

    public function test_guides_are_shown_in_another_language_when_there_is_none_in_the_own_one(): void
    {
        $this->signIn();
        $this->assertSame([], $this->titles('en-US'));
        $this->article('ko-KR', 'Korean');
        $this->assertSame(['Korean'], $this->titles('en-US'));
        $this->article('zh-CN', 'Chinese');
        $this->article('en-US', 'Hidden', false);
        $this->assertSame(['Chinese'], $this->titles('ja-JP'));
        $this->article('en-US', 'English');
        $this->assertSame(['English'], $this->titles('en-US'));
        $this->assertSame(['English'], $this->titles('ja-JP'));
        $this->assertSame(['Chinese'], $this->titles('zh-TW'));
    }

    public function test_the_article_list_names_the_language(): void
    {
        $this->signIn(['is_admin' => 1]);
        $article = $this->article('en-US', 'English');
        $url = '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . '/knowledge/fetch';
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.language', 'en-US');
        $this->getJson("$url?id=$article->id")->assertOk()->assertJsonPath('data.title', 'English');
        $this->getJson("$url?id=404")->assertStatus(400);
    }

    public function test_plans_say_when_their_traffic_resets(): void
    {
        $this->signIn();
        foreach ([null, Plan::RESET_TRAFFIC_NEVER] as $sort => $method) {
            Plan::create([
                'name' => 'Plan', 'transfer_enable' => 10, 'prices' => [Plan::PERIOD_MONTHLY => 10], 'reset_traffic_method' => $method,
                'show' => 1, 'sell' => 1, 'sort' => $sort, 'capacity_limit' => null, 'content' => '{{reset_method}}',
            ]);
        }
        admin_setting(['reset_traffic_method' => Plan::RESET_TRAFFIC_YEARLY]);
        $plans = $this->getJson('/api/v1/user/plan/fetch')->assertOk()->json('data');
        $this->assertSame([[Plan::RESET_TRAFFIC_YEARLY, '按年'], [Plan::RESET_TRAFFIC_NEVER, '不重置']],
            array_map(fn (array $plan) => [$plan['reset_method'], $plan['content']], $plans));
    }

    public function test_an_update_publishes_the_pages_on_a_site_that_never_changed_its_theme(): void
    {
        $this->assertNotEmpty(ThemePages::patches(File::get(base_path('theme/Xboard/assets/umi.js'))));
        $script = public_path('theme/Xboard/assets/umi-traffic.js');
        File::ensureDirectoryExists(dirname($script));
        File::put($script, 'old version');

        $this->assertTrue(app(ThemeService::class)->refreshCurrentTheme());

        $published = File::get($script);
        foreach (['BoardPlans', 'BoardCheckout', 'BoardGuides'] as $page) {
            $this->assertStringContainsString("Promise.resolve().then((()=>$page))", $published);
        }
    }

    public function test_every_language_has_every_text(): void
    {
        $messages = File::json(resource_path('theme/messages.json'));
        $variables = function (string $text): array {
            preg_match_all('/\{\w+\}/', $text, $found);
            sort($found[0]);

            return $found[0];
        };
        foreach ($messages as $language => $texts) {
            $this->assertSame(array_map($variables, $messages['en-US']), array_map($variables, $texts), $language);
        }
    }
}
