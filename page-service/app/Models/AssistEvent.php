<?php

namespace App\Models;

use App\Page\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 给界面看的一条事件。payload 是事件自己的字段（docs/assistant-api.md §2）。
 *
 * @property int $id
 * @property int $company_id
 * @property int $page_id
 * @property int|null $run_id
 * @property int $seq
 * @property int $rev
 * @property string $type
 * @property string|null $ref
 * @property array $payload
 */
class AssistEvent extends Model
{
    use BelongsToCompany;

    protected $table = 'pg_assist_events';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'page_id' => 'integer',
        'run_id' => 'integer',
        'seq' => 'integer',
        'rev' => 'integer',
        'payload' => 'array',
    ];

    protected function asJson($value, $flags = 0)
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
