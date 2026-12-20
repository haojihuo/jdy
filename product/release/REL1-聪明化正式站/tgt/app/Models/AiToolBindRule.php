<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 平台后台 Y4（契约 24；A4 C8）：字段阶段自动绑定规则（ToolAutoBinder::RULES 作种子） */
class AiToolBindRule extends Model
{
    protected $table = 'ai_tool_bind_rules';

    protected $fillable = ['keywords', 'template_key', 'field_types', 'priority', 'is_active', 'note', 'created_by', 'updated_by'];

    protected $casts = [
        'keywords' => 'array',
        'field_types' => 'array',
        'priority' => 'integer',
        'is_active' => 'boolean',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];
}
