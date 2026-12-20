<?php

namespace App\Domain\Rules;

use Illuminate\Database\Eloquent\Model;

/** 企业对一条平台「非强制」规则的开关。 */
class GenerationRuleOverride extends Model
{
    protected $table = 'ai_gen_rule_overrides';

    protected $fillable = ['company_id', 'rule_id', 'disabled', 'updated_by'];

    protected $casts = [
        'company_id' => 'integer',
        'rule_id' => 'integer',
        'disabled' => 'boolean',
        'updated_by' => 'integer',
    ];
}
