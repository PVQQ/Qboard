<?php

namespace Tests\Feature\Content;

use App\Jobs\TranslateJob;
use App\Models\Translation;
use App\Services\Translation\TranslatableDocument;
use App\Services\Translation\TranslationService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class TranslationTest extends ContentTestCase
{
    /** Without a queue, nothing is translated while an article is saved. */
    private function fakeQueue(): void
    {
        config(['queue.default' => 'redis']);
        Queue::fake();
    }

    private function translate(): bool
    {
        return app(TranslationService::class)->run(20);
    }

    public function test_only_text_is_translated(): void
    {
        $document = TranslatableDocument::markdown(<<<'MD'
            Use `apt` on [this page](https://example.com/?u={{subscribeUrl}}) for {{siteName}}.

            <!--access start-->

            ```
            first: {{subscribeUrl}}

            second
            ```

            <!--access end-->

            |Device|![](/a.png)|
            |-|-|
            |Phone 5~10 GB, 100~200 GB|1|

            <div class="box">Text <button onclick="copy('{{subscribeUrl}}')">Copy</button></div>
            MD);
        $parts = $document->parts();
        $this->assertSame([
            'Use <span id="1" translate="no">apt</span> on <a id="2">this page</a> for <span id="3" translate="no">{{siteName}}</span>.',
            'Device', 'Phone 5~10 GB, 100~200 GB', 'Text', 'Copy',
        ], $parts);

        [$html, $failed] = $document->translate(array_combine($parts, [
            // In another order, without the attribute, and with something that must not get into the page.
            '<a id="2" href="javascript:x">その頁</a>で<span id="3">x</span>の<span id="1">y</span>&lt;b&gt;<script>alert(1)</script>', "機\r\n\r\n器", '電話', '文', '写す',
        ]));
        $this->assertSame(0, $failed);
        $this->assertStringContainsString('<p><a href="https://example.com/?u={{subscribeUrl}}">その頁</a>で{{siteName}}の<code>apt</code>&lt;b&gt;', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString("<!--access start-->\n<pre><code>first: {{subscribeUrl}}\n&#10;second\n</code></pre>\n<!--access end-->", $html);
        $this->assertStringContainsString("<button onclick=\"copy('{{subscribeUrl}}')\">写す</button>", $html);
        // An empty line would end the HTML for the Markdown reader of the theme.
        $this->assertDoesNotMatchRegularExpression('/\R\s*\R/', $html);
    }

    public function test_a_part_stays_as_it_is_when_its_translation_loses_something(): void
    {
        $document = TranslatableDocument::markdown("Your link: {{subscribeUrl}}\n\n**Bold** text");
        [$html, $failed] = $document->translate(array_combine($document->parts(), ['Votre lien', 'Texte gras']));
        $this->assertSame(1, $failed);
        $this->assertStringContainsString('<p>Your link: {{subscribeUrl}}</p>', $html);
        // Lost formatting is no reason to throw a translation away.
        $this->assertStringContainsString('<p>Texte gras</p>', $html);
    }

    public function test_one_article_reaches_every_member_in_their_language(): void
    {
        $this->useModel(['ja-JP', 'ru-RU']);
        $this->fakeModel();
        $article = $this->article(['body' => "One\n\nTwo"]);
        $this->article(['title' => 'Second', 'body' => 'Three']);
        $this->article(['title' => 'Only Russian', 'language' => 'ru-RU', 'translate' => false]);
        $this->assertFalse($this->translate());
        // Each part once for each language, and one category for both articles.
        $this->assertCount(12, $this->sent);

        $this->signIn();
        $list = $this->getJson('/api/v1/user/knowledge/fetch?language=ja-JP')->assertOk()->json('data');
        $this->assertSame(['START' => ['FIRST STEPS', 'SECOND'], 'Start' => ['Only Russian']], array_map(fn ($group) => array_column($group, 'title'), $list));
        $translated = $this->read($article, 'language=ja-JP');
        $this->assertSame("<div>\n<p>ONE</p>\n<p>TWO</p>\n</div>", $translated['body']);
        $this->assertSame('en-US', $translated['translated_from']);
        $this->assertSame("One\n\nTwo", $this->read($article, 'language=ja-JP&original=1')['body']);
        // Nobody asked for Korean, so these members get the original.
        $this->assertSame(['First steps', null], array_values(array_intersect_key($this->read($article, 'language=ko-KR'), ['title' => 1, 'translated_from' => 1])));
    }

    public function test_a_change_only_translates_what_is_new(): void
    {
        $this->useModel();
        $this->fakeModel();
        $article = $this->article(['body' => "One\n\nTwo"]);
        $this->translate();
        $this->sent = [];
        $article->update(['body' => "One\n\nThree"]);
        $this->signIn();
        // The last translation stays until the new one is there.
        $this->assertStringContainsString('TWO', $this->read($article, 'language=ja-JP')['body']);
        $this->translate();
        $this->assertSame(['Three'], $this->sent);
        $this->assertStringContainsString('THREE', $this->read($article, 'language=ja-JP')['body']);
        $article->update(['body' => 'Four']);
        admin_setting(['translation_provider' => null]);
        // Now no new one will come.
        $this->assertSame('Four', $this->read($article, 'language=ja-JP')['body']);
    }

    public function test_a_translation_that_was_edited_stays(): void
    {
        $this->useModel();
        $this->fakeModel();
        $article = $this->article(['body' => 'Free <!--access start-->secret<!--access end-->']);
        $this->translate();
        $this->signIn(admin:true);
        $edit = ['type' => 'article', 'item' => $article->id, 'language' => 'ja-JP', 'title' => 'Mine', 'body' => 'Free secret'];
        $this->postJson($this->admin('/translation/save'), $edit)->assertStatus(422);
        $this->postJson($this->admin('/translation/save'), ['body' => 'Mine <!--access start-->x<!--access end-->'] + $edit)->assertOk();
        $this->assertSame('Mine', $this->read($article, 'language=ja-JP')['title']);
        $article->update(['title' => 'Changed']);
        // Without looking, nobody knows whether the edited text still hides the right part.
        $this->assertSame('Changed', $this->read($article, 'language=ja-JP')['title']);

        $article->update(['body' => 'Free']);
        $this->postJson($this->admin('/translation/save'), $edit)->assertOk();
        $article->update(['title' => 'Changed again']);
        $this->translate();
        $this->assertSame('Mine', $this->read($article, 'language=ja-JP')['title']);
        $this->assertNull($this->read($article, 'language=ja-JP')['translated_from']);
        $url = $this->admin("/translation/fetch?type=article&item=$article->id");
        $this->getJson($url)->assertJsonPath('data.0.edited', true)->assertJsonPath('data.0.current', false);

        $this->fakeQueue();
        $this->postJson($this->admin('/translation/renew'), $edit)->assertOk();
        Queue::assertPushed(TranslateJob::class);
        // It stays until the new one is there.
        $this->assertSame('Mine', $this->read($article, 'language=ja-JP')['title']);
        $this->translate();
        $this->getJson($url)->assertJsonPath('data.0.title', 'CHANGED AGAIN')->assertJsonPath('data.0.current', true);
    }

    public function test_an_older_translation_does_not_show_what_is_now_for_members_only(): void
    {
        $this->useModel();
        $this->fakeModel();
        $article = $this->article(['body' => "The password is x\n\n<!--access start-->\n\nMore\n\n<!--access end-->"]);
        $this->translate();
        $article->update(['body' => "Text\n\n<!--access start-->\n\nThe password is x\n\n<!--access end-->"]);
        $this->signIn();
        foreach ([1, 2] as $_) {
            $this->assertStringNotContainsStringIgnoringCase('password', $this->read($article, 'language=ja-JP')['body']);
            $this->translate();
        }
        $this->assertSame('FIRST STEPS', $this->read($article, 'language=ja-JP')['title']);
    }

    public function test_a_model_that_gets_lost_in_a_list_gets_the_parts_one_by_one(): void
    {
        $this->useModel();
        $this->article(['category' => '1', 'title' => 'Title', 'body' => "One\n\nTwo"]);
        Http::fake(['api.openai.com/*' => function (Request $request) {
            $parts = json_decode($request['messages'][1]['content'], true);
            $answer = count($parts) > 1 ? 'Sorry' : ($parts === ['Two'] ? '{}' : json_encode((object) ['X']));

            return Http::response(['choices' => [['message' => ['content' => "Here it is:\n```json\n$answer\n```"]]]]);
        }]);
        $this->assertFalse($this->translate());
        $row = Translation::where('type', 'article')->sole();
        $this->assertSame(['title' => 'X', 'body' => "<div>\n<p>X</p>\n<p>Two</p>\n</div>"], $row->fields);
        $this->assertSame(1, $row->failed);
    }

    public function test_a_refused_key_stops_the_work_until_the_settings_change(): void
    {
        $this->useModel();
        $this->article();
        $refused = true;
        Http::fake(['*' => function () use (&$refused) {
            return $refused ? Http::response(['error' => ['message' => 'Bad key']], 401) : Http::response(['data' => ['translations' => [['translatedText' => 'x']]]]);
        }]);
        $this->translate();
        $this->translate();
        Http::assertSentCount(1);
        $this->signIn(admin:true);
        $settings = $this->getJson($this->admin('/translation/settings'))->assertOk();
        $this->assertStringContainsString('Bad key', $settings->json('data.problem'));
        $this->assertStringNotContainsString('"key"', $settings->content());

        $this->fakeQueue();
        $refused = false;
        // The key of one service must not go to another one.
        $form = ['provider' => 'google', 'languages' => ['ja-JP', 'fa-IR']];
        $this->postJson($this->admin('/translation/settings'), $form)->assertStatus(422);
        Http::assertSentCount(1);
        $this->postJson($this->admin('/translation/settings'), $form + ['key' => 'new'])->assertOk();
        $this->getJson($this->admin('/translation/settings'))->assertJsonPath('data.problem', null)->assertJsonPath('data.languages', ['ja-JP', 'fa-IR']);
        Queue::assertPushed(TranslateJob::class);
    }

    public function test_one_refused_text_does_not_hold_up_the_others(): void
    {
        $this->useModel();
        $this->article(['title' => 'Bad', 'body' => 'Refuse me']);
        $this->article(['title' => 'Good', 'body' => 'Fine']);
        Http::fake(['*' => function (Request $request) {
            $parts = json_decode($request['messages'][1]['content'], true);
            if (in_array('Refuse me', $parts, true)) {
                return Http::response(['error' => ['message' => 'Not allowed']], 400);
            }

            // The keys can come back in any order.
            return Http::response(['choices' => [['message' => ['content' => json_encode(array_reverse(array_map(strrev(...), $parts), true), JSON_FORCE_OBJECT)]]]]);
        }]);
        $this->assertFalse($this->translate());
        $rows = Translation::where('type', 'article')->get()->sortBy(fn (Translation $row) => (int) $row->item)->values();
        $this->assertSame(["<div>\n<p>Refuse me</p>\n</div>", "<div>\n<p>eniF</p>\n</div>"], $rows->pluck('fields.body')->all());
        $this->assertSame(['daB', 'dooG'], $rows->pluck('fields.title')->all());
        $this->assertSame([1, 0], $rows->pluck('failed')->all());
        $this->assertSame([], app(TranslationService::class)->pending());
    }

    public function test_a_service_that_refuses_everything_changes_nothing(): void
    {
        $this->useModel();
        $this->article(['body' => 'One']);
        $refuse = Http::response(['error' => ['message' => 'API key not valid']], 400);
        Http::fake(['*' => $refuse]);
        $this->translate();
        $this->assertStringContainsString('API key not valid', app(TranslationService::class)->problem());
        $this->assertSame(0, Translation::whereNotNull('fields')->count());
        $this->assertCount(2, app(TranslationService::class)->pending());
        $this->signIn(admin:true);
        $answer = $this->postJson($this->admin('/translation/settings'), ['provider' => 'deepl', 'key' => 'x', 'languages' => ['ja-JP']]);
        $this->assertStringContainsString('API key not valid', $answer->assertStatus(422)->json('message'));
    }

    public function test_a_long_paragraph_that_takes_too_long_does_not_stop_the_others(): void
    {
        $this->useModel();
        $this->article(['title' => 'Slow', 'body' => 'Long paragraph']);
        $this->article(['title' => 'Quick', 'body' => 'Short']);
        Http::fake(['*' => function (Request $request) {
            $parts = json_decode($request['messages'][1]['content'], true);
            if (in_array('Long paragraph', $parts, true)) {
                throw new ConnectionException('cURL error 28: Operation timed out after 50001 milliseconds');
            }

            return Http::response(['choices' => [['message' => ['content' => json_encode((object) $parts)]]]]);
        }]);
        $this->assertFalse($this->translate());
        $this->assertNull(app(TranslationService::class)->problem());
        $this->assertEqualsCanonicalizing([1, 0], Translation::where('type', 'article')->pluck('failed')->all());
    }

    public function test_a_changed_address_needs_the_key_again(): void
    {
        $this->useModel();
        admin_setting(['translation_endpoint' => 'https://one.example.test/v1']);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{"0":"x"}']]]])]);
        $this->signIn(admin:true);
        $form = ['provider' => 'openai', 'model' => 'm', 'languages' => ['ja-JP']];
        $this->postJson($this->admin('/translation/settings'), $form + ['endpoint' => 'https://two.example.test/v1'])->assertStatus(422);
        Http::assertNothingSent();
        $this->postJson($this->admin('/translation/settings'), $form + ['endpoint' => 'https://one.example.test/v1/'])->assertOk();
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer key'));
        $this->postJson($this->admin('/translation/settings'), ['languages' => []] + $form)->assertStatus(422)->assertJsonPath('message', '请至少选择一种语言。');
    }

    public function test_the_requests_of_deepl_and_google(): void
    {
        Http::fake([
            'api-free.deepl.com/*' => Http::response(['translations' => [['text' => 'eins'], ['text' => 'zwei']]]),
            'translation.googleapis.com/*' => Http::response(['data' => ['translations' => [['translatedText' => 'uno'], ['translatedText' => 'dos']]]]),
        ]);
        foreach (['deepl' => ['eins', 'zwei'], 'google' => ['uno', 'dos']] as $provider => $answer) {
            admin_setting(['translation_provider' => $provider, 'translation_key' => 'secret:fx']);
            $this->assertSame($answer, \App\Services\Translation\TranslationEngine::fromSettings()->translate(['one', 'two'], 'zh-CN', 'zh-TW'));
        }
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'DeepL-Auth-Key secret:fx')
            && $request['source_lang'] === 'ZH' && $request['target_lang'] === 'ZH-HANT' && $request['tag_handling'] === 'html');
        Http::assertSent(fn (Request $request) => $request->hasHeader('X-goog-api-key', 'secret:fx')
            && $request['source'] === 'zh-CN' && $request['target'] === 'zh-TW' && !str_contains($request->url(), 'secret'));
    }

    public function test_categories_that_differ_only_in_case_do_not_start_over_and_over(): void
    {
        $this->useModel();
        $this->fakeModel();
        $article = $this->article(['category' => 'Windows']);
        $this->article(['category' => 'windows', 'title' => 'Second']);
        $this->translate();
        $this->assertSame([], app(TranslationService::class)->pending());
        // Another original language needs another translation, here of the article and of its category.
        $article->update(['language' => 'ru-RU']);
        $this->assertCount(2, app(TranslationService::class)->pending());
        $this->signIn(admin:true);
        $this->postJson($this->admin('/translation/save'), ['type' => 'category', 'item' => $article->id, 'language' => 'ja-JP', 'title' => 'W'])->assertOk();
        $this->assertSame('W', $this->read($article, 'language=ja-JP')['category']);
    }

    public function test_separate_articles_become_one(): void
    {
        $english = $this->article(['translate' => false]);
        $chinese = $this->article(['translate' => false, 'language' => 'zh-CN', 'title' => '入门']);
        $this->signIn(admin:true);
        $this->getJson($this->admin('/translation/settings'))->assertJsonPath('data.separate', ['en-US' => 1, 'zh-CN' => 1]);
        $this->postJson($this->admin('/translation/merge'), ['language' => 'zh-CN'])->assertOk();
        $this->assertSame([false, true], [$english->refresh()->show, $chinese->refresh()->translate]);
        $this->getJson('/api/v1/user/knowledge/fetch?language=en-US')->assertJsonPath('data.Start.0.title', '入门')->assertJsonCount(1, 'data.Start');
    }

    public function test_only_admins_can_change_translations(): void
    {
        $this->signIn();
        foreach (['/translation/settings', '/translation/save', '/translation/renew', '/translation/merge', '/page/save', '/media/upload'] as $path) {
            $this->postJson($this->admin($path))->assertStatus(403);
        }
    }
}
