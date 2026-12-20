<?php

namespace App\Site\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $site_id
 * @property string $kind
 * @property string $path      相对发布根：<site_id>/media/<sha>.<ext>
 * @property array|null $variants  {"480": "<site_id>/media/<sha>-480.webp", …}
 */
class SiteAsset extends Model
{
    use SoftDeletes;

    protected $table = 'site_assets';

    protected $guarded = ['id'];

    protected $casts = [
        'variants' => 'array',
        'bytes' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'site_id' => 'integer',
    ];

    public function present(): array
    {
        return [
            'id' => $this->id,
            'ref' => 'asset:'.$this->id,
            'kind' => $this->kind,
            'name' => $this->name,
            'mime' => $this->mime,
            'bytes' => $this->bytes,
            'width' => $this->width,
            'height' => $this->height,
            'widths' => array_map('intval', array_keys((array) $this->variants)),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
