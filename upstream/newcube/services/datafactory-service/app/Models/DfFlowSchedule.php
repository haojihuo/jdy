<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 数据流调度规则：与 df_flows 一对一（app_id + flow_id 唯一）。
 */
class DfFlowSchedule extends Model
{
    protected $table = 'df_flow_schedules';

    protected $guarded = [];

    protected $casts = [
        'is_enabled' => 'integer',
        'retry_on_fail' => 'integer',
        'max_retry' => 'integer',
        'log_retention_days' => 'integer',
        'last_scheduled_at' => 'datetime',
        'next_run_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}
