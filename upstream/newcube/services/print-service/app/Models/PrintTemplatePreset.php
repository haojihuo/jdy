<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 平台共享预置模板，不属于任何租户或应用。
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $category
 * @property string|null $description
 * @property string $cover_color
 * @property array<string, mixed> $data
 * @property bool $is_active
 * @property int $sort_order
 */
class PrintTemplatePreset extends Model
{
    protected $table = 'print_template_presets';

    protected $fillable = [
        'code',
        'name',
        'category',
        'description',
        'cover_color',
        'data',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
