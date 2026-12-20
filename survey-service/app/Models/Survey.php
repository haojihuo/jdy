<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $title
 * @property string $status
 * @property array<string, mixed> $schema
 * @property array<string, mixed>|null $published_schema
 * @property int $published_version
 * @property array<string, mixed> $settings
 * @property int $owner_id
 * @property string|null $owner_name
 * @property int $response_count
 * @property \Illuminate\Support\Carbon|null $published_at
 * @property \Illuminate\Support\Carbon|null $last_response_at
 */
class Survey extends Model
{
    use HasFactory;
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_ENDED = 'ended';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_PAUSED, self::STATUS_ENDED];

    protected $guarded = [];

    protected $casts = [
        'schema' => 'array',
        'published_schema' => 'array',
        'settings' => 'array',
        'published_at' => 'datetime',
        'last_response_at' => 'datetime',
    ];

    public function responses(): HasMany
    {
        return $this->hasMany(SurveyResponse::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(SurveyFile::class);
    }

    public function shareUrl(): string
    {
        return config('survey.public_base').'/'.$this->code;
    }

    public function requiresLogin(): bool
    {
        return (($this->settings['access'] ?? 'public') === 'login');
    }

    /**
     * 当前是否可填写；不可填时给出原因码。
     *
     * @return array{open: bool, reason: string, message: string}
     */
    public function openState(?int $now = null): array
    {
        $now ??= time();
        if ($this->status === self::STATUS_DRAFT || $this->published_schema === null) {
            return ['open' => false, 'reason' => 'draft', 'message' => '问卷尚未发布'];
        }
        if ($this->status === self::STATUS_PAUSED) {
            return ['open' => false, 'reason' => 'paused', 'message' => '问卷已暂停收集，请稍后再试'];
        }
        if ($this->status === self::STATUS_ENDED) {
            return ['open' => false, 'reason' => 'ended', 'message' => '问卷已结束，感谢关注'];
        }
        $start = $this->settings['start_at'] ?? null;
        if (is_string($start) && $start !== '' && ($ts = strtotime($start)) !== false && $ts > $now) {
            return ['open' => false, 'reason' => 'not_started', 'message' => '问卷将于 '.date('Y-m-d H:i', $ts).' 开始'];
        }
        $end = $this->settings['end_at'] ?? null;
        if (is_string($end) && $end !== '' && ($ts = strtotime($end)) !== false && $ts <= $now) {
            return ['open' => false, 'reason' => 'ended', 'message' => '问卷已截止，感谢关注'];
        }
        $max = (int) ($this->settings['max_responses'] ?? 0);
        if ($max > 0 && $this->response_count >= $max) {
            return ['open' => false, 'reason' => 'full', 'message' => '问卷回收已满，感谢关注'];
        }

        return ['open' => true, 'reason' => 'open', 'message' => ''];
    }
}
