<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsMessage extends Model
{
    protected $table = 'hs_messages';

    protected $guarded = [];

    protected $casts = ['session_id' => 'int', 'meta' => 'array'];
}
