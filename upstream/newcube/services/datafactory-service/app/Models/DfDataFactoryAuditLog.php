<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 数据工厂敏感操作审计（删除/发布/复制/调度/数据源/文件导入确认等）。
 */
class DfDataFactoryAuditLog extends Model
{
    public $timestamps = false;

    protected $table = 'df_data_factory_audit_logs';

    protected $guarded = [];

    protected $casts = [
        'detail_json' => 'array',
        'created_at' => 'datetime',
    ];
}
