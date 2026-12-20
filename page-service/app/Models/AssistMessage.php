<?php

namespace App\Models;

use App\Page\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 一轮任务里发给模型的一条消息，按 JSON 原样存（assistant 消息含思考内容和工具调用，整条带回）。
 *
 * @property int $id
 * @property int $company_id
 * @property int $run_id
 * @property int $seq
 * @property string $role
 * @property array $payload
 * @property string|null $model
 */
class AssistMessage extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $table = 'pg_assist_messages';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'run_id' => 'integer',
        'seq' => 'integer',
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

    /** 中文原样存（不转成 \uXXXX），坏了的字节换成替代符，不让一条消息存不进去 */
    protected function asJson($value, $flags = 0)
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
