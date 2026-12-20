<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 平台后台 Y5：配置变更单（overlay 新增文件；表 ops_config_changes，迁移 2026_12_08_700001）。
 * 时间列一律存 UTC（不依赖 APP_TIMEZONE；root 执行器用 gmdate 写同一口径）。
 *
 * @property int $id
 * @property string $config_key
 * @property string $status
 */
class Jdy2OpsConfigChange extends Model
{
    protected $table = 'ops_config_changes';

    protected $guarded = ['id'];

    public $timestamps = false;   // created_at / updated_at 由控制器按 UTC 显式写

    public const OPEN = ['pending', 'approved', 'running'];

    public const STATUSES = ['pending', 'approved', 'running', 'succeeded', 'failed', 'rejected', 'withdrawn', 'expired'];

    public const REQUIRED_APPROVALS = 2;

    protected $casts = [
        'id' => 'integer',
        'requested_by' => 'integer',
        'requested_user' => 'integer',
        'review1_by' => 'integer',
        'review1_user' => 'integer',
        'review2_by' => 'integer',
        'review2_user' => 'integer',
        'closed_by' => 'integer',
        'exec_rc' => 'integer',
        'version' => 'integer',
    ];
}
