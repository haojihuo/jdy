<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfFlowNode extends Model
{
    public const ALLOWED_NODE_TYPES = [
        'input',
        'join',
        'union',
        'aggregate',
        'filter',
        'field',
        'row_filter',
        'dedupe',
        'multi_join',
        'output',
    ];

    public static function isAllowedNodeType(string $type): bool
    {
        return in_array($type, self::ALLOWED_NODE_TYPES, true);
    }

    protected $table = 'df_flow_nodes';

    protected $guarded = [];

    protected $casts = [
        'config_json' => 'array',
        'pos_x' => 'decimal:2',
        'pos_y' => 'decimal:2',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}
