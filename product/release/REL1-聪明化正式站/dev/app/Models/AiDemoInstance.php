<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * 演示数据账本的一行：一条写进租户表单的演示数据。
 *
 * 清除演示数据只认这张表（见迁移文件注释）。
 */
class AiDemoInstance extends Model
{
    protected $table = 'ai_demo_instances';

    public const REASON_CLEARED = 'cleared';

    public const REASON_GONE = 'gone';

    public const REASON_ROLLED_BACK = 'system_rolled_back';

    public const APPROVAL_RUNNING = 'running';

    public const APPROVAL_APPROVED = 'approved';

    public const APPROVAL_REJECTED = 'rejected';

    public const APPROVAL_REVOKED = 'revoked';

    /** 启了流但自动审批没走完（节点没人、动作被拒等） */
    public const APPROVAL_STUCK = 'stuck';

    protected $fillable = [
        'company_id',
        'session_id',
        'system_id',
        'definition_id',
        'column_id',
        'form_key',
        'mongo_instance_id',
        'index_id',
        'created_by',
        'approval_instance_id',
        'approval_status',
        'batch',
        'deleted_at',
        'delete_reason',
        'last_error',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'session_id' => 'integer',
        'system_id' => 'integer',
        'definition_id' => 'integer',
        'column_id' => 'integer',
        'index_id' => 'integer',
        'created_by' => 'integer',
        'approval_instance_id' => 'integer',
        'deleted_at' => 'datetime',
    ];

    /** 还在租户库里活着（没被清除）的账本行 */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNull('deleted_at');
    }

    /** 某公司某套系统的账本；company_id 必带，跨公司永远看不到别人的行 */
    public function scopeForSystem(Builder $query, int $companyId, int $systemId): Builder
    {
        return $query->where('company_id', $companyId)->where('system_id', $systemId);
    }

    public function markDeleted(string $reason): void
    {
        $this->forceFill([
            'deleted_at' => now(),
            'delete_reason' => $reason,
            'last_error' => null,
        ])->save();
    }
}
