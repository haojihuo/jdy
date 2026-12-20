<?php

namespace App\Models;

use App\Page\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 页面助手的一轮任务：用户说一句话 → 助手干到交活（或者失败、被停）。等人回答、等确认方案期间还是这一轮。
 *
 * @property int $id
 * @property int $company_id
 * @property int $page_id
 * @property int $system_id
 * @property int $column_id
 * @property int $user_id
 * @property string $status
 * @property int|null $active_page_id
 * @property string|null $model
 * @property int $model_index
 * @property bool $fallback_in_use
 * @property int $rounds
 * @property int $calls
 * @property int $input_tokens
 * @property int $output_tokens
 * @property float $points
 * @property int $work_ms
 * @property int $screenshots
 * @property bool $stop_requested
 * @property string|null $worker
 * @property int $attempts
 * @property array|null $activity
 * @property array|null $state
 */
class AssistRun extends Model
{
    use BelongsToCompany;

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const WAITING_USER = 'waiting_user';

    public const WAITING_PLAN = 'waiting_plan';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const STOPPED = 'stopped';

    /** 还没结束的 */
    public const ACTIVE = [self::QUEUED, self::RUNNING, self::WAITING_USER, self::WAITING_PLAN];

    protected $table = 'pg_assist_runs';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'page_id' => 'integer',
        'system_id' => 'integer',
        'column_id' => 'integer',
        'user_id' => 'integer',
        'active_page_id' => 'integer',
        'model_index' => 'integer',
        'fallback_in_use' => 'boolean',
        'rounds' => 'integer',
        'calls' => 'integer',
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'points' => 'float',
        'work_ms' => 'integer',
        'screenshots' => 'integer',
        'stop_requested' => 'boolean',
        'attempts' => 'integer',
        'activity' => 'array',
        'state' => 'array',
        'heartbeat_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /** 给界面的状态：排队也算在跑；结束了的都是 idle */
    public function publicStatus(): string
    {
        return match ($this->status) {
            self::QUEUED, self::RUNNING => 'running',
            self::WAITING_USER => 'waiting_user',
            self::WAITING_PLAN => 'waiting_plan',
            default => 'idle',
        };
    }
}
