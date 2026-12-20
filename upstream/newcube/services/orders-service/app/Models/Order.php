<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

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
}
