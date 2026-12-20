<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 每次模型调用一行：阶段、角色、厂商、模型、token、耗时、状态。费用统计与评测都从这里出。
 */
class HsModelCall extends Model
{
    protected $table = 'hs_model_calls';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = [
        'prompt_tokens' => 'int',
        'completion_tokens' => 'int',
        'reasoning_tokens' => 'int',
        'cached_tokens' => 'int',
        'duration_ms' => 'int',
        'attempts' => 'int',
        'candidate_index' => 'int',
        'http_status' => 'int',
        'company_id' => 'int',
        'user_id' => 'int',
        'points' => 'float',
        'billed_at' => 'datetime',
    ];
}
