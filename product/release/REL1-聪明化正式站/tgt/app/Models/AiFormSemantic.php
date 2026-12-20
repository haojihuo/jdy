<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 一张表单的语义卡。card 的结构见 App\Insight\Semantic\SemanticCardBuilder。
 */
class AiFormSemantic extends Model
{
    protected $table = 'ai_form_semantics';

    protected $fillable = [
        'company_id',
        'system_app_id',
        'column_id',
        'definition_id',
        'column_key',
        'name',
        'node_type',
        'card',
        'source',
        'fingerprint',
        'stale',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'system_app_id' => 'integer',
        'column_id' => 'integer',
        'definition_id' => 'integer',
        'card' => 'array',
        'stale' => 'boolean',
    ];

    /** Agent 在工具里引用表单用的稳定 key：优先蓝图 key，没有就用栏目 id */
    public function formKey(): string
    {
        return $this->column_key ?: ('col_'.$this->column_id);
    }
}
