<?php

namespace App\Models;

use App\Docgen\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 「按来源更新」的记账：并单出来的目标单据，按来源单据现在的内容把对应的行（和主表的汇总数）更新一遍。
 *
 * @property int $id
 * @property int $company_id
 * @property int $rule_id
 * @property int $dst_system_id
 * @property int $dst_column_id
 * @property string $dst_record_id
 * @property string $src_record_id
 * @property string $origin
 * @property int $requested_by
 * @property string|null $record_title
 * @property string $status
 * @property string|null $reason
 * @property array|null $result
 * @property int $tries
 */
class DgFollow extends Model
{
    use BelongsToCompany;

    public const STATUS_PENDING = 'pending';   // 等 worker 处理

    public const STATUS_DONE = 'done';         // 更新了（含「本来就一样」）

    public const STATUS_SKIPPED = 'skipped';   // 不用更新（已封账、目标单据删了、规则停用了……）

    public const STATUS_FAILED = 'failed';     // 没成，要人看

    public const ORIGIN_WRITEBACK = 'writeback';

    public const ORIGIN_MANUAL = 'manual';

    /** 并单刚建成，补写只读的汇总数（当场没写成才会有这种记录） */
    public const ORIGIN_CREATE = 'create';

    protected $table = 'dg_follows';

    protected $guarded = ['id'];

    protected $casts = [
        'rule_id' => 'integer',
        'dst_system_id' => 'integer',
        'dst_column_id' => 'integer',
        'requested_by' => 'integer',
        'tries' => 'integer',
        'result' => 'array',
        'locked_at' => 'datetime',
    ];
}
