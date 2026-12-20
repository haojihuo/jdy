<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsPrototype extends Model
{
    protected $table = 'hs_prototypes';

    protected $guarded = [];

    protected $casts = [
        'system_id' => 'int', 'session_id' => 'int', 'plan_id' => 'int', 'version' => 'int', 'rounds' => 'int',
        'spec' => 'array', 'pages' => 'array', 'roles' => 'array', 'files' => 'array', 'shots' => 'array', 'scores' => 'array',
        'approved_by' => 'int', 'approved_at' => 'datetime',
    ];

    /** 正在后台跑（不能再投一个 Job） */
    public const BUSY = ['generating', 'building', 'shooting', 'judging', 'fixing'];

    public function isBusy(): bool
    {
        return in_array($this->status, self::BUSY, true);
    }
}
