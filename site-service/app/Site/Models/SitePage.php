<?php

namespace App\Site\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $site_id
 * @property string $key
 * @property string $path
 * @property string $title
 * @property int $sort
 * @property bool $visible
 * @property array|null $seo
 * @property array $sections
 */
class SitePage extends Model
{
    protected $table = 'site_pages';

    protected $guarded = ['id'];

    protected $casts = [
        'seo' => 'array',
        'sections' => 'array',
        'visible' => 'boolean',
        'sort' => 'integer',
        'site_id' => 'integer',
    ];
}
