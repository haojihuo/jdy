<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebOfficeGrant extends Model
{
    protected $table = 'weboffice_grants';

    protected $fillable = ['file_id', 'user_id', 'user_name', 'can_edit', 'basis', 'granted_by'];

    protected $casts = ['user_id' => 'integer', 'can_edit' => 'boolean', 'granted_by' => 'integer'];
}
