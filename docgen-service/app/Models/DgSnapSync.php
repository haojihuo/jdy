<?php

namespace App\Models;

use App\Docgen\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 一条被回写过的记录，要同步到审批实例里那份单据内容上的字段。一条记录只有一行，后写的值盖先写的。
 *
 * @property int $id
 * @property int $company_id
 * @property int $system_id
 * @property int $column_id
 * @property string $record_id
 * @property array $fields
 * @property string $status
 * @property string|null $reason
 * @property int $tries
 */
class DgSnapSync extends Model
{
    use BelongsToCompany;

    public const STATUS_PENDING = 'pending';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    protected $table = 'dg_snap_syncs';

    protected $guarded = ['id'];

    protected $casts = [
        'system_id' => 'integer',
        'column_id' => 'integer',
        'fields' => 'array',
        'rev' => 'integer',
        'tries' => 'integer',
        'locked_at' => 'datetime',
    ];
}
