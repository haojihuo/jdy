<?php

namespace App\Models;

use App\Docgen\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 自动生成的触发记账：一条规则 + 一个审批实例只有一行。
 *
 * @property int $id
 * @property int $company_id
 * @property int $rule_id
 * @property int $source_system_id
 * @property int $source_column_id
 * @property int $instance_id
 * @property string $source_record_id
 * @property string|null $record_title
 * @property string $flow_status
 * @property int $initiator_id
 * @property string $status
 * @property string|null $reason
 * @property int|null $job_id
 * @property int $retry_no
 * @property int $tries
 */
class DgTrigger extends Model
{
    use BelongsToCompany;

    public const STATUS_PENDING = 'pending';   // 等 worker 处理

    public const STATUS_QUEUED = 'queued';     // 已经排了生成任务，还没做完

    public const STATUS_DONE = 'done';         // 生成完了

    public const STATUS_SKIPPED = 'skipped';   // 不用生成（不满足条件、已经生成过、规则停用了）

    public const STATUS_FAILED = 'failed';     // 没成，要人看

    protected $table = 'dg_triggers';

    protected $guarded = ['id'];

    protected $casts = [
        'rule_id' => 'integer',
        'source_system_id' => 'integer',
        'source_column_id' => 'integer',
        'instance_id' => 'integer',
        'initiator_id' => 'integer',
        'finisher_id' => 'integer',
        'job_id' => 'integer',
        'retry_no' => 'integer',
        'tries' => 'integer',
        'ended_at' => 'datetime',
        'locked_at' => 'datetime',
    ];

    /** 生成任务的防重复凭证：同一次处理（含 worker 中途没了重做）只会排出一个任务；人点重试才换 */
    public function runToken(): string
    {
        return 'auto-'.$this->id.'-'.$this->retry_no;
    }
}
