<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Order extends Model
{
    protected $fillable = [
        'company_id',
        'title',
        'status',
        'total_amount',
        'lines',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'lines' => 'array',
            'meta' => 'array',
            'total_amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
