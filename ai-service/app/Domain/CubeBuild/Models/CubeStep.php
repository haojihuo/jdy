<?php

namespace App\Domain\CubeBuild\Models;

use Illuminate\Database\Eloquent\Model;

/** 一步 */
class CubeStep extends Model
{
    protected $table = 'ai_cube_steps';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'run_id' => 'integer',
        'batch_id' => 'integer',
        'seq' => 'integer',
        'plan_version' => 'integer',
        'params_json' => 'array',
        'writes' => 'boolean',
        'rule_json' => 'array',
        'attempts' => 'integer',
        'receipt_json' => 'array',
        'evidence_json' => 'array',
        'done_at' => 'datetime',
    ];

    /** 不会再做的状态 */
    public const SETTLED = ['done', 'skipped', 'taken_over', 'undone', 'void'];

    public function settled(): bool
    {
        return in_array($this->status, self::SETTLED, true);
    }

    /** 网关回报过「真的写成了」 */
    public function landed(): bool
    {
        return (bool) ($this->evidence_json['landed'] ?? false);
    }
}
