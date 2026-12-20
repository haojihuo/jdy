<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsUpload extends Model
{
    protected $table = 'hs_uploads';

    protected $guarded = [];

    protected $casts = ['system_id' => 'int', 'size' => 'int'];
}
