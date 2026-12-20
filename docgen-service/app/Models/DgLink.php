<?php

namespace App\Models;

use App\Docgen\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 单据关系：来源的一条记录（或其中一行）→ 目标的一条记录。多对多：并单就是多行指向同一个目标。
 *
 * @property int $id
 * @property int $company_id
 * @property string $link_key
 * @property string|null $group_key  并单：同一次合并的几条关系共用（= 任务明细的 link_key）
 * @property string|null $row_state  并单：来源在目标子表里的那一行还在不在（空 = 在）
 * @property int $rule_id
 * @property int $job_id
 * @property int $item_id
 * @property int $src_system_id
 * @property int $src_column_id
 * @property string $src_record_id
 * @property int|null $src_row_no
 * @property string|null $src_row_hash
 * @property int $src_row_occ
 * @property int $dst_system_id
 * @property int $dst_column_id
 * @property int $dst_definition_id
 * @property string $dst_record_id
 * @property string $status
 * @property int $created_by
 */
class DgLink extends Model
{
    use BelongsToCompany;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_VOID = 'void';

    /** 并单的占位：合并已经排上、目标单据还没建出来（dst_record_id 是空串）。上查下查、回写都不认它 */
    public const STATUS_PENDING = 'pending';

    /** row_state：并单出来的行被人从目标子表里删了，不再跟着来源更新 */
    public const ROW_GONE = 'gone';

    protected $table = 'dg_links';

    protected $guarded = ['id'];

    protected $casts = [
        'rule_id' => 'integer',
        'job_id' => 'integer',
        'item_id' => 'integer',
        'src_system_id' => 'integer',
        'src_column_id' => 'integer',
        'src_row_no' => 'integer',
        'src_row_occ' => 'integer',
        'dst_system_id' => 'integer',
        'dst_column_id' => 'integer',
        'dst_definition_id' => 'integer',
        'created_by' => 'integer',
        'voided_by' => 'integer',
        'voided_at' => 'datetime',
    ];
}
