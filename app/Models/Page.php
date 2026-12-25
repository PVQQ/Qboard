<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A public page with the terms of the site. */
class Page extends Model
{
    public const SLUGS = ['terms', 'privacy', 'refund'];

    protected $table = 'v2_page';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'translate' => 'boolean',
        'show' => 'boolean',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    /**
     * The addresses of the published pages. A page takes the place of an address for the terms in the system settings.
     *
     * @return array<string, string> by slug
     */
    public static function links(string $site = ''): array
    {
        $links = array_filter(['terms' => admin_setting('tos_url')]);
        foreach (self::query()->where('show', true)->pluck('slug') as $slug) {
            $links[$slug] = rtrim($site, '/') . '/' . $slug;
        }

        return array_intersect_key(array_merge(array_flip(self::SLUGS), $links), $links);
    }
}
