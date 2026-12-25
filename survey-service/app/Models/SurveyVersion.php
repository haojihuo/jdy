<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 每次发布时的题目留底。
 *
 * @property int $id
 * @property int $survey_id
 * @property int $company_id
 * @property int $version
 * @property array<string, mixed> $schema
 */
class SurveyVersion extends Model
{
    protected $guarded = [];

    protected $casts = ['schema' => 'array', 'published_at' => 'datetime'];
}
