<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OssFileVariant extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'file_id',
        'variant_code',
        'driver',
        'bucket',
        'object_key',
        'mime_type',
        'size',
        'width',
        'height',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function file(): BelongsTo
    {
        return $this->belongsTo(OssFile::class, 'file_id');
    }
}
