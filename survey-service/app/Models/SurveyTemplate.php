<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $company_id
 * @property string|null $key
 * @property string $name
 * @property string $category
 * @property string|null $description
 * @property string $color
 * @property array<string, mixed> $schema
 * @property array<string, mixed> $settings
 * @property int $question_count
 * @property int $use_count
 * @property int $creator_id
 * @property bool $is_platform    平台后台 X5：平台企业的模板发布成平台模板（所有企业可见、只读）
 * @property int|null $published_by
 */
class SurveyTemplate extends Model
{
    protected $guarded = [];

    protected $casts = [
        'schema' => 'array',
        'settings' => 'array',
        'is_platform' => 'boolean',
        'published_at' => 'datetime',
    ];

    public function isBuiltin(): bool
    {
        return $this->company_id === 0;
    }

    /** 对 $companyId 这家企业来说是不是只读的公共模板：内置模板，或别的企业（平台企业）发布的平台模板 */
    public function isSharedFor(int $companyId): bool
    {
        return $this->company_id === 0 || ($this->is_platform && $this->company_id !== $companyId);
    }
}
