<?php

namespace App\Models;

use App\Page\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 一次模型请求（重试的每一次各记一行）。
 *
 * @property int $id
 * @property int $company_id
 * @property int $page_id
 * @property int $run_id
 * @property int $user_id
 * @property string $provider
 * @property string $model
 * @property string $status
 * @property int $prompt_tokens
 * @property int $completion_tokens
 * @property int $cached_tokens
 * @property float|null $points
 */
class AssistCall extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $table = 'pg_assist_calls';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'page_id' => 'integer',
        'run_id' => 'integer',
        'user_id' => 'integer',
        'round' => 'integer',
        'attempt' => 'integer',
        'fallback' => 'boolean',
        'http_status' => 'integer',
        'prompt_tokens' => 'integer',
        'completion_tokens' => 'integer',
        'reasoning_tokens' => 'integer',
        'cached_tokens' => 'integer',
        'first_chunk_ms' => 'integer',
        'duration_ms' => 'integer',
        'points' => 'float',
        'billed_at' => 'datetime',
        'created_at' => 'datetime',
    ];
}
