<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DfDataset extends Model
{
    protected $table = 'df_datasets';

    protected $guarded = [];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function connection(): BelongsTo
    {
        return $this->belongsTo(DfExternalConnection::class, 'connection_id');
    }

    public function fields(): HasMany
    {
        return $this->hasMany(DfDatasetField::class, 'dataset_id');
    }
}
