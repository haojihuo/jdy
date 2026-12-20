<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class AiPattern extends Model
{
    public const KIND_APPROVAL_FLOW = 'approval_flow';

    public const KIND_PRINT_TEMPLATE = 'print_template';

    protected $table = 'ai_pattern_library';

    protected $fillable = [
        'kind',
        'code',
        'name',
        'category',
        'description',
        'skeleton_json',
        'param_schema',
        'keywords',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'skeleton_json' => 'array',
        'param_schema' => 'array',
        'keywords' => 'array',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    /** @return Collection<int, self> */
    public static function activeOfKind(string $kind)
    {
        return static::query()
            ->where('kind', $kind)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }
}
