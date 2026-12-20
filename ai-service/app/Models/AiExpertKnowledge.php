<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 投喂给专家的一篇知识。
 *
 * raw_text 一律是纯文本：docx/pdf/xlsx 在浏览器里就已经解析完了，服务端不碰
 * 二进制。oss_file_id 只是留个原件档，方便日后回看「当初喂的是哪份文件」。
 */
class AiExpertKnowledge extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPILING = 'compiling';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    public const SOURCE_PASTE = 'paste';

    public const SOURCE_FILE = 'file';

    protected $table = 'ai_expert_knowledge';

    protected $fillable = [
        'expert_id',
        'title',
        'source_type',
        'oss_file_id',
        'file_name',
        'raw_text',
        'status',
        'compiled_json',
        'compile_error',
        'token_usage',
        'created_by',
    ];

    protected $casts = [
        'expert_id' => 'integer',
        'oss_file_id' => 'integer',
        'compiled_json' => 'array',
        'token_usage' => 'array',
    ];

    /**
     * 列表页不需要正文，几十万字拉出来只会把响应撑爆。
     * 要正文的地方显式 select 或走详情接口。
     */
    protected $hidden = ['raw_text'];

    public function expert(): BelongsTo
    {
        return $this->belongsTo(AiExpert::class, 'expert_id');
    }

    public function isReady(): bool
    {
        return $this->status === self::STATUS_READY;
    }
}
