<?php

namespace App\Models;

use App\Docgen\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 一次「生成」。队列就是这张表：status = queued 的由 worker 认领。
 *
 * @property int $id
 * @property int $company_id
 * @property int $rule_id
 * @property int $rule_version
 * @property array $rule_snapshot
 * @property string $trigger_type
 * @property int $triggered_by
 * @property string $run_token
 * @property string $status
 * @property int $total
 * @property int $ok_count
 * @property int $fail_count
 * @property string|null $error
 */
class DgJob extends Model
{
    use BelongsToCompany;

    public const TRIGGER_MANUAL = 'manual';

    public const TRIGGER_AUTO = 'auto';

    /** 先做的：手工点的、审批触发的 */
    public const LANE_FIRST = 0;

    /** 后做的：「表单提交后」自动生成的 */
    public const LANE_SUBMITTED = 1;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_DONE = 'done';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_FAILED = 'failed';

    protected $table = 'dg_jobs';

    protected $guarded = ['id'];

    protected $casts = [
        'rule_snapshot' => 'array',
        'rule_id' => 'integer',
        'rule_version' => 'integer',
        'triggered_by' => 'integer',
        'lane' => 'integer',
        'total' => 'integer',
        'ok_count' => 'integer',
        'fail_count' => 'integer',
        'locked_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_DONE, self::STATUS_PARTIAL, self::STATUS_FAILED], true);
    }
}
