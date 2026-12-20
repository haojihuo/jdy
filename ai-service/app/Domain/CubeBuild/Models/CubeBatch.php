<?php

namespace App\Domain\CubeBuild\Models;

use Illuminate\Database\Eloquent\Model;

/** 一批 = 一张表单 / 一条审批流 / 一组分组 */
class CubeBatch extends Model
{
    protected $table = 'ai_cube_batches';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'run_id' => 'integer',
        'seq' => 'integer',
        'plan_version' => 'integer',
        'target_json' => 'array',
        'depends_json' => 'array',
        'base_json' => 'array',
        'fields_json' => 'array',
        'refs_json' => 'array',
        'written_json' => 'array',
        'claimed_epoch' => 'integer',
        'failures' => 'integer',
    ];

    public function uid(): string
    {
        return 'r'.$this->run_id.'b'.$this->seq;
    }
}
