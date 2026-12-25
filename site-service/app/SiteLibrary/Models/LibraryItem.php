<?php

namespace App\SiteLibrary\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 平台素材（一张图三个尺寸）。
 *
 * @property string $id
 * @property string $style
 * @property string $style_title
 * @property string $name
 * @property string $kind
 * @property string $text
 * @property string $align
 * @property int $overlay
 * @property int $focus_y  电脑端横幅上下取景 0–100，50 居中
 * @property array $colors
 * @property array{pc: string, m: string}|null $bg  图上的底色（导入时取）
 * @property string $color_tags
 * @property string $industry_tags
 * @property string $alt
 * @property array $files
 * @property array $source
 * @property string $status
 */
class LibraryItem extends Model
{
    public const LISTED = 'listed';

    public const RETIRED = 'retired';

    protected $table = 'site_library_items';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['colors' => 'array', 'bg' => 'array', 'files' => 'array', 'source' => 'array', 'overlay' => 'integer', 'focus_y' => 'integer', 'sort' => 'integer'];
}
