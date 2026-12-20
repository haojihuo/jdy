<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 平台后台 Y4（契约 24；A4 C8）：小工具平台模板（内置 JSON 作种子；企业「从模板创建」读这里，见 TemplateRegistry） */
class AiToolTemplate extends Model
{
    public const ORIGIN_BUILTIN = 'builtin';

    public const ORIGIN_PLATFORM = 'platform';

    protected $table = 'ai_tool_templates';

    protected $fillable = [
        'key', 'name', 'description', 'icon', 'category', 'level', 'scenes', 'sort_order', 'definition',
        'origin', 'follow_builtin', 'status', 'version', 'note', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'scenes' => 'array',
        'definition' => 'array',
        'follow_builtin' => 'boolean',
        'sort_order' => 'integer',
        'version' => 'integer',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];
}
