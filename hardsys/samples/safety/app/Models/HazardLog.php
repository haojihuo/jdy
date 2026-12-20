<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HazardLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['hazard_id', 'action', 'user_id', 'user_name', 'comment'];

    protected $casts = ['created_at' => 'datetime'];
}
