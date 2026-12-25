<?php

namespace App\Models;

use App\Docgen\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 自动化的触发记账：一条规则 + 一个审批实例（或一张首次提交的单）只有一行。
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
 * @property string $kind
 * @property string|null $event_key
 * @property string|null $source
 * @property string $stage
 * @property string|null $notify_status
 * @property int $notify_count
 * @property string|null $notify_note
 * @property string|null $reason_code
 * @property string|null $root_key  算在哪张最初的单子头上（系统号:记录号）
 * @property int $root_docs  在那张单子头上占了几张
 * @property array|null $notify_progress  通知发到哪了
 */
class DgTrigger extends Model
{
    use BelongsToCompany;

    public const STATUS_PENDING = 'pending';   // 等 worker 处理

    public const STATUS_QUEUED = 'queued';     // 已经排了生成任务，还没做完

    public const STATUS_DONE = 'done';         // 生成完了

    public const STATUS_SKIPPED = 'skipped';   // 不用生成（不满足条件、已经生成过、规则停用了）

    public const STATUS_FAILED = 'failed';     // 没成，要人看

    public const KIND_FLOW = 'flow';           // 来源单据的审批流程结束了

    public const KIND_SUBMITTED = 'submitted'; // 普通表单首次提交

    /** reason_code：被哪一道上限拦下来的（空 = 别的原因），前端按它给不同的说明 */
    public const CODE_QUEUE_FULL = 'queue_full';

    public const CODE_SHARE_RATE = 'share_rate';

    public const CODE_ROOT_LIMIT = 'root_limit';

    public const CODE_DEPTH_LIMIT = 'depth_limit';

    /** 平台暂时连不上，自动试了很多次都没成 */
    public const CODE_PLAN_EXPIRED = 'plan_expired';
    public const CODE_UNAVAILABLE = 'unavailable';

    public const STAGE_GENERATE = 'generate';

    public const STAGE_NOTIFY = 'notify';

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
        'notify_count' => 'integer',
        'notify_progress' => 'array',
        'root_docs' => 'integer',
        'ended_at' => 'datetime',
        'locked_at' => 'datetime',
    ];

    /** 生成任务的防重复凭证：同一次处理（含 worker 中途没了重做）只会排出一个任务；人点重试才换 */
    public function runToken(): string
    {
        return 'auto-'.$this->id.'-'.$this->retry_no;
    }
}
