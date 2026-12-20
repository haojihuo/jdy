<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 企业对外部 AI 的五项授权（见迁移 create_ai_company_consents_table） */
class AiCompanyConsent extends Model
{
    public const FLAGS = ['allow_external_ai', 'allow_images', 'allow_files', 'allow_personal_data'];

    protected $table = 'ai_company_consents';

    protected $primaryKey = 'company_id';

    public $incrementing = false;

    protected $fillable = [
        'company_id', 'allow_external_ai', 'allow_images', 'allow_files', 'allow_personal_data',
        'providers', 'terms_acknowledged', 'granted_by', 'granted_at', 'updated_by',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'allow_external_ai' => 'boolean',
        'allow_images' => 'boolean',
        'allow_files' => 'boolean',
        'allow_personal_data' => 'boolean',
        'providers' => 'array',
        'terms_acknowledged' => 'boolean',
        'granted_by' => 'integer',
        'granted_at' => 'datetime',
        'updated_by' => 'integer',
    ];
}
