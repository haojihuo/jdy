<?php

namespace App\Models;

use App\Hs\Concerns\OptimisticLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Hazard extends Model
{
    use OptimisticLock;

    public const LEVELS = ['low' => '低', 'medium' => '中', 'high' => '高'];

    public const STATUSES = ['reported' => '待整改', 'rectifying' => '整改中', 'rectified' => '待复查', 'reviewed' => '已闭环', 'rejected' => '复查不通过'];

    /** 数据范围列（base-kit 约定；默认就是这两个，写出来更清楚） */
    public static string $scopeUserColumn = 'created_by';

    public static string $scopeDeptColumn = 'dept_id';

    protected $fillable = [
        'no', 'title', 'description', 'location', 'level', 'status', 'dept_id', 'created_by', 'reporter_name',
        'rectifier_id', 'rectifier_name', 'rectify_deadline', 'rectify_measure', 'rectified_at',
        'reviewer_id', 'reviewer_name', 'review_result', 'review_comment', 'reviewed_at',
    ];

    /** 新建返回里就带上 version / status，前端拿去做乐观锁 */
    protected $attributes = ['version' => 1, 'status' => 'reported', 'level' => 'medium'];

    protected $casts = [
        'rectify_deadline' => 'date:Y-m-d',
        'rectified_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'dept_id' => 'integer',
        'created_by' => 'integer',
        'rectifier_id' => 'integer',
        'reviewer_id' => 'integer',
        'version' => 'integer',
    ];

    protected $appends = ['level_text', 'status_text', 'overdue'];

    public function logs(): HasMany
    {
        return $this->hasMany(HazardLog::class)->orderBy('id');
    }

    public function getLevelTextAttribute(): string
    {
        return self::LEVELS[$this->level] ?? $this->level;
    }

    public function getStatusTextAttribute(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** 未闭环且已过整改期限 */
    public function getOverdueAttribute(): bool
    {
        return $this->rectify_deadline !== null
            && in_array($this->status, ['reported', 'rectifying', 'rejected'], true)
            && $this->rectify_deadline->isBefore(now()->startOfDay());
    }

    public function isOpenForRectify(): bool
    {
        return in_array($this->status, ['reported', 'rectifying', 'rejected'], true);
    }
}
