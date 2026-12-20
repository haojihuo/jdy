<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $survey_id
 * @property int $company_id
 * @property int $version
 * @property array<string, mixed> $answers
 * @property array<string, array<string, string>>|null $others
 * @property int|null $user_id
 * @property string|null $user_name
 * @property string|null $device_id
 * @property string|null $ip
 * @property string|null $ua
 * @property int $duration_sec
 * @property float|null $score
 * @property array<string, array{score: float, max: float, status: string}>|null $exam_result
 * @property bool $timed_out
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon $submitted_at
 */
class SurveyResponse extends Model
{
    protected $guarded = [];

    protected $casts = [
        'answers' => 'array',
        'others' => 'array',
        'score' => 'float',
        'exam_result' => 'array',
        'timed_out' => 'boolean',
        'started_at' => 'datetime',
        'submitted_at' => 'datetime',
    ];

    public function survey(): BelongsTo
    {
        return $this->belongsTo(Survey::class);
    }
}
