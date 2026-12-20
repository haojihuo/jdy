<?php

namespace App\Models;

use App\Docgen\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 上游单据的一个字段最后一次是被哪个事件回写的。
 * 同一张单据同一个字段按事件发生的时间写：晚到的旧事件见这里已经有更新的，就不写。
 *
 * @property int $id
 * @property int $company_id
 * @property int $system_id
 * @property int $column_id
 * @property string $record_id
 * @property string $field_code
 * @property int $event_ts
 * @property int $event_rank
 * @property int $writeback_id
 */
class DgWritebackMark extends Model
{
    use BelongsToCompany;

    protected $table = 'dg_writeback_marks';

    protected $guarded = ['id'];

    protected $casts = [
        'system_id' => 'integer',
        'column_id' => 'integer',
        'event_ts' => 'integer',
        'event_rank' => 'integer',
        'writeback_id' => 'integer',
    ];
}
