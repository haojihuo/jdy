<?php

namespace App\Domain\CapabilityFit;

use Illuminate\Database\Eloquent\Model;

/**
 * 一个生成会话的能力匹配表（ai_capability_fits）。
 *
 * items 每一项：{point_key, point, solution, targets[], reason, confidence, page?: {name, parent_key},
 *               overridden?: bool, original_solution?: string, override_reason?: string}
 *
 * @property int $id
 * @property int $company_id
 * @property int $session_id
 * @property string $status
 * @property array|null $items
 * @property string|null $summary
 * @property string|null $error
 * @property int $runs
 */
class CapabilityFitRecord extends Model
{
    public const PENDING = 'pending';

    public const DONE = 'done';

    public const FAILED = 'failed';

    protected $table = 'ai_capability_fits';

    protected $fillable = ['company_id', 'session_id', 'status', 'items', 'summary', 'error', 'runs'];

    protected $casts = [
        'company_id' => 'integer',
        'session_id' => 'integer',
        'items' => 'array',
        'runs' => 'integer',
    ];
}
