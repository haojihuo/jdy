<?php

namespace App\Models\Mongo;

use App\Models\DemoOrder;
use MongoDB\Laravel\Eloquent\Model;

class DemoOrderLine extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'demo_order_lines';

    protected $fillable = [
        'master_id',
        'sku',
        'qty',
        'meta',
    ];

    protected $casts = [
        'qty' => 'integer',
        'meta' => 'array',
    ];

    public function order()
    {
        return $this->belongsTo(DemoOrder::class, 'master_id', 'id');
    }
}
