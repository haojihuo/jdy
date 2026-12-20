<?php

namespace App\Models;

use App\Docgen\Rules\RuleConfig;
use App\Docgen\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 回写的记账：一条规则的一条回写 + 一张目标单据 + 一个事件只有一行。
 *
 * @property int $id
 * @property int $company_id
 * @property int $rule_id
 * @property string $wb_key
 * @property string $event
 * @property int $dst_system_id
 * @property int $dst_column_id
 * @property string $dst_record_id
 * @property int $instance_id
 * @property \Illuminate\Support\Carbon|null $event_at
 * @property string|null $record_title
 * @property string $status
 * @property string|null $reason
 * @property array|null $result
 * @property int $tries
 */
class DgWriteback extends Model
{
    use BelongsToCompany;

    public const STATUS_PENDING = 'pending';   // 等 worker 处理

    public const STATUS_DONE = 'done';         // 写了（含「值本来就是这个」「有更新的事件写过了」）

    public const STATUS_SKIPPED = 'skipped';   // 不用写（不满足条件、往上没找到单据、规则停用了）

    public const STATUS_FAILED = 'failed';     // 没成，要人看

    protected $table = 'dg_writebacks';

    protected $guarded = ['id'];

    protected $casts = [
        'rule_id' => 'integer',
        'dst_system_id' => 'integer',
        'dst_column_id' => 'integer',
        'instance_id' => 'integer',
        'tries' => 'integer',
        'result' => 'array',
        'event_at' => 'datetime',
        'locked_at' => 'datetime',
    ];

    /** 同一秒里的先后：单据先生成出来，流程后结束 */
    public function eventRank(): int
    {
        return $this->event === RuleConfig::ON_GENERATED ? 0 : 1;
    }
}
