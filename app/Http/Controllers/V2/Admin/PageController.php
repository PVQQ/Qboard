<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\Knowledge;
use App\Models\Page;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PageController extends Controller
{
    public function fetch()
    {
        return $this->success([
            'pages' => Page::all()->keyBy('slug'),
            // The address in the system settings, which a published page replaces.
            'terms_address' => admin_setting('tos_url'),
        ]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'slug' => ['required', Rule::in(Page::SLUGS)],
            'language' => ['required', Rule::in(Knowledge::LANGUAGES)],
            'title' => 'required|string|max:250',
            'body' => 'required|string',
            'show' => 'required|boolean',
        ]);
        Page::updateOrCreate(['slug' => $data['slug']], $data);

        return $this->success(true);
    }
}
