<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class MediaController extends Controller
{
    /** Saves a picture for an article. The name comes from the content, so the same picture is stored once. */
    public function upload(Request $request)
    {
        $request->validate(['file' => 'required|file|mimes:png,jpg,webp,gif|max:5120'], [
            'file.*' => __('Choose a PNG, JPEG, WebP or GIF picture of up to 5 MB'),
        ]);
        $file = $request->file('file');
        // Without an ending, since some web servers look for "*.png" only among the files on disk.
        $name = substr(hash_file('sha256', $file->getRealPath()), 0, 32);
        if (!Storage::disk('media')->putFileAs('', $file, $name)) {
            return $this->fail([500, '保存失败']);
        }

        return $this->success('/media/' . $name);
    }

    /** Shows a picture to anyone who has its address. */
    public function show(string $name)
    {
        abort_unless(Storage::disk('media')->exists($name), 404);

        return response()->file(Storage::disk('media')->path($name), [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }
}
