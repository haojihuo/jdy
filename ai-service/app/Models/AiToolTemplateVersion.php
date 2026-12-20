<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 平台后台 Y4：小工具模板每次保存的快照 */
class AiToolTemplateVersion extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'ai_tool_template_versions';

    protected $fillable = ['template_id', 'version', 'action', 'snapshot', 'reason', 'created_by', 'created_by_name'];

    protected $casts = [
        'template_id' => 'integer',
        'version' => 'integer',
        'snapshot' => 'array',
        'created_by' => 'integer',
    ];
}
