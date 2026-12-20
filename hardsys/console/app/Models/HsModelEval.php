<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsModelEval extends Model
{
    protected $table = 'hs_model_evals';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = [
        'metrics' => 'array',
        'passed' => 'bool',
        'score' => 'float',
        'duration_ms' => 'int',
    ];
}
