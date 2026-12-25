<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The translation of an article, of a category of articles or of a page into one language. */
class Translation extends Model
{
    protected $table = 'v2_translation';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'fields' => 'array',
        'segments' => 'array',
        'edited' => 'boolean',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];
}
