<?php

namespace App\Http\Controllers;

use App\Models\Page;
use App\Services\Translation\TranslationService;
use App\Services\Translation\TranslationSource;
use App\Support\Markdown;
use Illuminate\Http\Request;

class PageController extends Controller
{
    /** Shows a page to everyone, in the language of the visitor where there is a translation. */
    public function show(Request $request, TranslationService $translations, string $slug)
    {
        $pages = Page::query()->where('show', true)->get()->keyBy('slug');
        $page = $pages->get($slug) ?? abort(404);
        $language = $request->query('lang');
        if (!in_array($language, TranslationService::LANGUAGES, true)) {
            $language = $this->visitorLanguage($request) ?? $page->language;
        }
        $sources = $pages->where('translate', true)->map(TranslationSource::page(...));
        $found = $translations->find($sources->all(), $language);
        $texts = $pages->map(fn (Page $page) => [
            ...$page->only(['title', 'body', 'language']),
            ...($row = $found->get($sources->get($page->slug)?->key($language) ?? ''))
                ? [...$row->fields, 'language' => $language, 'original' => $row->edited ? null : $page->language] : [],
        ]);
        $original = $request->boolean('original') ? $page->only(['title', 'body', 'language']) : null;

        return response()->view('page', [
            'site' => admin_setting('app_name', 'Qboard'),
            'logo' => admin_setting('logo'),
            'page' => $page,
            'text' => $original ?? $texts[$slug],
            'html' => strtr(Markdown::html(($original ?? $texts[$slug])['body']), [
                '{{siteName}}' => e(admin_setting('app_name', 'Qboard')),
            ]),
            'language' => $language,
            'links' => $texts->map(fn (array $text) => $text['title'])->sortBy(fn ($title, $slug) => array_search($slug, Page::SLUGS)),
        ])->withHeaders([
            // The text can hold HTML, but it needs no scripts.
            'Content-Security-Policy' => "default-src 'none'; img-src * data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'",
            'Vary' => 'Accept-Language',
        ]);
    }

    private function visitorLanguage(Request $request): ?string
    {
        foreach ($request->getLanguages() as $wanted) {
            [$name, $region] = explode('_', $wanted . '_');
            foreach (TranslationService::LANGUAGES as $language) {
                if (str_replace('_', '-', $wanted) === $language) {
                    return $language;
                }
            }
            if ($name === 'zh') {
                return in_array($region, ['HK', 'MO', 'Hant'], true) ? 'zh-TW' : 'zh-CN';
            }
            foreach (TranslationService::LANGUAGES as $language) {
                if (str_starts_with($language, $name . '-')) {
                    return $language;
                }
            }
        }

        return null;
    }
}
