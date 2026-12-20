<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 工具发布快照：运行只读这里，表单绑定钉 version */
class AiToolVersion extends Model
{
    public $timestamps = false;

    protected $table = 'ai_tool_versions';

    protected $fillable = ['tool_id', 'version', 'definition', 'note', 'published_by', 'published_at'];

    protected $casts = [
        'tool_id' => 'integer',
        'version' => 'integer',
        'definition' => 'array',
        'published_by' => 'integer',
        'published_at' => 'datetime',
    ];

    /** @return array<string, mixed>|null */
    public static function definitionOf(int $toolId, int $version): ?array
    {
        $row = self::query()->where('tool_id', $toolId)->where('version', $version)->first();

        return $row?->definition;
    }
}
