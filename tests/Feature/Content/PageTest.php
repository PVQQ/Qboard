<?php

namespace Tests\Feature\Content;

use App\Models\Page;
use App\Services\Translation\TranslationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class PageTest extends ContentTestCase
{
    private function publish(array $change = []): void
    {
        $this->signIn(admin:true);
        $this->postJson($this->admin('/page/save'), $change + [
            'slug' => 'terms', 'language' => 'en-US', 'title' => 'Terms', 'body' => "## Rules\n\nThe rules of {{siteName}}", 'translate' => true, 'show' => true,
        ])->assertOk();
    }

    public function test_the_terms_are_public_once_they_are_published(): void
    {
        admin_setting(['app_name' => 'A & B', 'tos_url' => 'https://example.com/old']);
        $this->publish(['show' => false]);
        $this->get('/terms')->assertNotFound();
        $this->getJson('/api/v1/guest/comm/config')->assertJsonPath('data.tos_url', 'https://example.com/old');

        $this->publish();
        $this->get('/terms')->assertOk()->assertSee('<h2>Rules</h2>', false)->assertSee('The rules of A &amp; B', false)
            ->assertHeader('Content-Security-Policy');
        $this->assertSame(1, Page::count());
        $this->getJson('/api/v1/guest/comm/config')->assertJsonPath('data.tos_url', url('/terms'));
        $this->publish(['slug' => 'privacy']);
        $this->getJson('/api/v1/user/comm/config')->assertJsonPath('data.policies', ['terms' => '/terms', 'privacy' => '/privacy']);
        $this->get('/refund')->assertNotFound();
    }

    public function test_visitors_get_the_terms_in_their_language(): void
    {
        $this->useModel();
        $this->fakeModel();
        $this->publish();
        app(TranslationService::class)->run(20);
        $this->get('/terms?lang=ja-JP')->assertSee('THE RULES OF')->assertSee('original=1');
        $this->get('/terms', ['Accept-Language' => 'fr, ja;q=0.8, en;q=0.5'])->assertSee('THE RULES OF')->assertSee('<html lang="ja-JP"', false);
        $this->get('/terms?lang=ja-JP&original=1')->assertSee('The rules of')->assertDontSee('original=1');
        $this->get('/terms?lang=ko-KR')->assertSee('The rules of')->assertSee('<html lang="ko-KR"', false);
        $this->get('/terms?lang[]=x')->assertOk();

        // An old promise must not stay in another language.
        $this->publish(['body' => 'No refunds']);
        $this->get('/terms?lang=ja-JP')->assertSee('No refunds')->assertDontSee('THE RULES OF');
    }

    public function test_safe_mode_also_covers_the_terms(): void
    {
        $this->publish();
        admin_setting(['app_url' => 'https://panel.example.test', 'safe_mode_enable' => 1]);
        $this->get('https://other.example.test/terms')->assertForbidden();
        $this->get('https://panel.example.test/terms')->assertOk();
    }

    public function test_pictures(): void
    {
        Storage::fake('media');
        $this->signIn(admin:true);
        $url = $this->admin('/media/upload');
        $address = $this->postJson($url, ['file' => UploadedFile::fake()->image('../../a b.png', 8, 8)])->assertOk()->json('data');
        $this->assertMatchesRegularExpression('~^/media/[0-9a-f]{32}$~', $address);
        $this->get($address)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/media/' . str_repeat('0', 32))->assertNotFound();
        $file = static function (string $content): UploadedFile {
            file_put_contents($path = tempnam(sys_get_temp_dir(), 'picture'), $content);

            return new UploadedFile($path, 'a.png', 'image/png', null, true);
        };
        foreach ([
            $file('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'),
            $file('<?php echo 1;'),
            UploadedFile::fake()->image('a.png')->size(6000),
        ] as $file) {
            $this->postJson($url, ['file' => $file])->assertStatus(422);
        }
    }
}
