<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $file_id
 * @property int $survey_id
 * @property int $company_id
 * @property string $question_id
 * @property int|null $response_id
 * @property string $path
 * @property string $name
 * @property int $size
 * @property string|null $mime
 * @property string|null $ip
 */
class SurveyFile extends Model
{
    protected $guarded = [];
}
