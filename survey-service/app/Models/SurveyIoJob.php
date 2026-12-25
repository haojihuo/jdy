<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 题目导入记录。
 *
 * @property int $id
 * @property string $job_no
 * @property int $company_id
 * @property int|null $survey_id
 * @property string $mode
 * @property string $client_token
 * @property string $request_hash
 * @property array<string, int>|null $counts
 * @property array<string, mixed>|null $before_schema
 * @property string|null $after_rev
 */
class SurveyIoJob extends Model
{
    protected $guarded = [];

    protected $casts = ['counts' => 'array', 'before_schema' => 'array', 'undone_at' => 'datetime'];
}
