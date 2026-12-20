<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 平台后台 Y4（契约 24；A4 C7）：AI 额度 / 限流 / SSE 的平台库配置（一行一个设置项；没有行 = env 默认） */
class AiPlatformSetting extends Model
{
    protected $table = 'ai_platform_settings';

    protected $fillable = ['key', 'value', 'reason', 'updated_by', 'updated_by_name'];

    protected $casts = [
        'updated_by' => 'integer',
    ];
}
