<?php

namespace App\Models;

use App\Models\Mongo\DemoOrderLine;
use Illuminate\Database\Eloquent\Model;
use MongoDB\Laravel\Eloquent\HybridRelations;

class DemoOrder extends Model
{
    use HybridRelations;

    protected $fillable = [
        'title',
        'status',
    ];

    public function lines()
    {
        return $this->hasMany(DemoOrderLine::class, 'master_id', 'id');
    }
}
