<?php

namespace Tests\Feature\Content;

use App\Models\Knowledge;
use App\Models\Notice;
use App\Models\Plan;
use Illuminate\Support\Facades\DB;

class ArticleTest extends ContentTestCase
{
    /** @return array<string, string> the language of each article in the list of a member */
    private function shown(string $language): array
    {
        return collect($this->getJson("/api/v1/user/knowledge/fetch?language=$language")->assertOk()->json('data'))
            ->flatten(1)->pluck('language', 'title')->sortKeys()->all();
    }

    public function test_one_article_reaches_every_member(): void
    {
        $this->signIn();
        $article = $this->article(['title' => 'Everyone']);
        $this->article(['title' => 'Chinese', 'language' => 'zh-CN', 'all_languages' => false]);
        $this->article(['title' => 'Japanese', 'language' => 'ja-JP', 'all_languages' => false]);
        $this->assertSame(['Everyone' => 'en-US', 'Japanese' => 'ja-JP'], $this->shown('ja-JP'));
        $this->assertSame(['Chinese' => 'zh-CN', 'Everyone' => 'en-US'], $this->shown('zh-CN'));
        $this->getJson("/api/v1/user/knowledge/fetch?id=$article->id&language=ja-JP")->assertOk()
            ->assertJsonPath('data.language', 'en-US')->assertJsonPath('data.body', 'Hello');
    }

    public function test_separate_articles_become_one(): void
    {
        $this->signIn(admin:true);
        $this->article(['title' => 'First', 'all_languages' => false]);
        $this->article(['title' => 'Erste', 'language' => 'zh-CN', 'all_languages' => false]);
        $this->article(['title' => 'Only Japanese, for everyone', 'language' => 'ja-JP']);
        $this->article(['title' => 'Draft', 'language' => 'ko-KR', 'all_languages' => false, 'show' => false]);
        // Nothing would be left to read.
        foreach (['ko-KR', 'ru-RU', '', ['en-US', 'zh-CN']] as $language) {
            $this->postJson($this->admin('/knowledge/merge'), ['language' => $language])->assertStatus(422);
        }
        $this->postJson($this->admin('/knowledge/merge'), ['language' => 'en-US'])->assertOk();
        $this->assertSame(['First' => 'en-US', 'Only Japanese, for everyone' => 'ja-JP'], $this->shown('zh-CN'));
        $this->assertSame(4, Knowledge::count());
    }

    public function test_the_editor_can_go_on_with_what_it_has_created(): void
    {
        $this->signIn(admin:true);
        $article = ['category' => 'Start', 'language' => 'en-US', 'all_languages' => true, 'title' => 'New', 'body' => 'Text', 'show' => false];
        $id = $this->postJson($this->admin('/knowledge/save'), ['id' => null] + $article)->assertOk()->json('data');
        // The page sends the number from its address.
        $this->postJson($this->admin('/knowledge/save'), ['id' => (string) $id, 'body' => 'More'] + $article)->assertOk()->assertJsonPath('data', true);
        $this->assertSame([[$id, 'More']], Knowledge::all()->map(fn ($item) => [$item->id, $item->body])->all());

        $notice = ['title' => 'New', 'content' => 'Text', 'img_url' => '', 'tags' => [], 'show' => false];
        $id = $this->postJson($this->admin('/notice/save'), ['id' => null] + $notice)->assertOk()->json('data');
        $this->postJson($this->admin('/notice/save'), ['id' => (string) $id, 'content' => 'More'] + $notice)->assertOk();
        $this->assertSame([[$id, 'More']], Notice::all()->map(fn ($item) => [$item->id, $item->content])->all());

        $plan = ['name' => 'New', 'transfer_enable' => 5, 'prices' => ['monthly' => '3', 'yearly' => ''], 'speed_limit' => '', 'tags' => []];
        $id = $this->postJson($this->admin('/plan/save'), ['id' => null] + $plan)->assertOk()->json('data');
        $this->postJson($this->admin('/plan/save'), ['id' => $id, 'name' => 'Better', 'group_id' => null] + $plan)->assertOk();
        $this->assertSame([[$id, 'Better']], Plan::all()->map(fn ($item) => [$item->id, $item->name])->all());
    }

    public function test_articles_that_everyone_saw_before_the_update_stay_visible(): void
    {
        $migration = require database_path('migrations/2026_12_25_000001_create_pages.php');
        // The languages on the site, and which of them everyone sees after the update.
        foreach ([[['zh-CN'], [], ['zh-CN']], [['zh-CN', 'en-US'], [], []], [['en-US'], ['zh-CN'], ['en-US']]] as [$published, $drafts, $everyone]) {
            $migration->down();
            DB::table('v2_knowledge')->delete();
            foreach ([...$published, ...$drafts] as $language) {
                DB::table('v2_knowledge')->insert([
                    'language' => $language, 'category' => 'Start', 'title' => 'First', 'body' => 'Text', 'show' => in_array($language, $published),
                    'created_at' => 1, 'updated_at' => 1,
                ]);
            }
            $migration->up();
            $this->assertSame($everyone, DB::table('v2_knowledge')->where('all_languages', true)->pluck('language')->all());
        }
    }
}
