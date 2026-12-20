<?php

namespace App\Domain\Context;

use Illuminate\Database\Eloquent\Model;

/**
 * 企业级生成上下文开关（表 ai_context_settings）。没有行 = 默认全开。
 *
 * @property int $company_id
 * @property bool $web_search_enabled
 * @property bool $attachments_enabled
 * @property ?int $updated_by
 */
class AiContextSetting extends Model
{
    protected $table = 'ai_context_settings';

    protected $primaryKey = 'company_id';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = [
        'company_id' => 'integer',
        'web_search_enabled' => 'boolean',
        'attachments_enabled' => 'boolean',
        'updated_by' => 'integer',
    ];

    /** @return array{web_search_enabled: bool, attachments_enabled: bool} */
    public static function forCompany(int $companyId): array
    {
        $row = $companyId > 0 ? self::query()->find($companyId) : null;

        return [
            'web_search_enabled' => $row === null ? true : (bool) $row->web_search_enabled,
            'attachments_enabled' => $row === null ? true : (bool) $row->attachments_enabled,
        ];
    }
}
