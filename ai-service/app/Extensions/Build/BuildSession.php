<?php

namespace App\Extensions\Build;

use Illuminate\Database\Eloquent\Model;

/** 一个「说话生成扩展」的对话。只有建它的人能看、能动 */
class BuildSession extends Model
{
    public const ACTIVE = 'active';

    public const PUBLISHED = 'published';

    public const CLOSED = 'closed';

    protected $table = 'ext_build_sessions';

    protected $fillable = [
        'company_id', 'user_id', 'origin', 'studio_session_id', 'tool_id', 'status', 'stage', 'title',
        'meta', 'target', 'pending_asks', 'asks_used', 'rev', 'busy_until', 'last_run_id', 'points',
    ];

    protected $casts = [
        'company_id' => 'integer', 'user_id' => 'integer', 'studio_session_id' => 'integer', 'tool_id' => 'integer',
        'meta' => 'array', 'target' => 'array', 'pending_asks' => 'array', 'asks_used' => 'integer', 'rev' => 'integer',
        'busy_until' => 'datetime', 'last_run_id' => 'integer', 'points' => 'float',
    ];

    public function busy(): bool
    {
        return $this->busy_until !== null && $this->busy_until->isFuture();
    }

    /** @return array<string, mixed> */
    public function metaArray(): array
    {
        return is_array($this->meta) ? $this->meta : [];
    }
}
