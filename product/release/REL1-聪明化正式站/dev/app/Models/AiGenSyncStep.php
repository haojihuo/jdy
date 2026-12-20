<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 同步日志的一行：一趟同步里对平台做的一步（契约 43 · 7.3）。
 *
 * phase 为 create / update / delete 的是正向步骤；rollback 的是退回时对某一步做的反操作
 * （inverse_json.of_seq 指回被退回的那一步）。
 */
class AiGenSyncStep extends Model
{
    protected $table = 'ai_gen_sync_steps';

    public const STARTED = 'started';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const COMPENSATED = 'compensated';

    public const COMPENSATE_FAILED = 'compensate_failed';

    protected $fillable = [
        'company_id',
        'session_id',
        'run_id',
        'seq',
        'phase',
        'kind',
        'object_key',
        'action',
        'platform_id',
        'inverse_json',
        'status',
        'error_json',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'session_id' => 'integer',
        'run_id' => 'integer',
        'seq' => 'integer',
        'inverse_json' => 'array',
        'error_json' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}
