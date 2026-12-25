<?php

namespace App\Http\Controllers;

use App\Models\Page;
use App\Support\Markdown;
use Illuminate\Support\Facades\File;

class PageController extends Controller
{
    /** Shows a page to everyone. It declares its language, so that browsers can offer a translation. */
    public function show(string $slug)
    {
        $pages = Page::query()->where('show', true)->get()->keyBy('slug');
        $page = $pages->get($slug) ?? abort(404);
        $site = admin_setting('app_name', 'Qboard');

        return response()->view('page', [
            'site' => $site,
            'logo' => admin_setting('logo'),
            'page' => $page,
            'html' => strtr(Markdown::html($page->body), ['{{siteName}}' => e($site)]),
            'say' => File::json(resource_path('theme/messages.json'))[$page->language],
            'links' => $pages->sortBy(fn (Page $page) => array_search($page->slug, Page::SLUGS))->map->title,
        ])->withHeaders([
            // The text can hold HTML, but it needs no scripts.
            'Content-Security-Policy' => "default-src 'none'; img-src * data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'",
        ]);
    }
}
