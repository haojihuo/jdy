<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class OssFile extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'enterprise_id',
        'biz_domain',
        'biz_id',
        'driver',
        'bucket',
        'object_key',
        'origin_filename',
        'mime_type',
        'size',
        'checksum',
        'visibility',
        'status',
        'recycle_at',
        'purged_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'recycle_at' => 'datetime',
        'purged_at' => 'datetime',
    ];

    public function variants(): HasMany
    {
        return $this->hasMany(OssFileVariant::class, 'file_id');
    }
}
