<?php

namespace App\SiteLibrary\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 平台轮播套装。
 *
 * @property string $id
 * @property string $style
 * @property string $style_title
 * @property string $name
 * @property array $items
 * @property string $text
 * @property string $color_tags
 * @property string $industry_tags
 * @property int $height
 * @property int $interval
 * @property string $status
 */
class LibrarySet extends Model
{
    protected $table = 'site_library_sets';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['items' => 'array', 'height' => 'integer', 'interval' => 'integer', 'sort' => 'integer'];
}
