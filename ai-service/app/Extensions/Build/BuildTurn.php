<?php

namespace App\Extensions\Build;

use Illuminate\Database\Eloquent\Model;

/** 对话里的一句 */
class BuildTurn extends Model
{
    protected $table = 'ext_build_turns';

    protected $fillable = ['session_id', 'seq', 'role', 'kind', 'text', 'payload', 'points', 'client_token'];

    protected $casts = ['session_id' => 'integer', 'seq' => 'integer', 'payload' => 'array', 'points' => 'float'];
}
