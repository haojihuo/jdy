<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsSource extends Model
{
    protected $table = 'hs_sources';

    protected $guarded = [];

    protected $casts = ['skim' => 'array', 'length' => 'int', 'fetched_at' => 'datetime'];
}
