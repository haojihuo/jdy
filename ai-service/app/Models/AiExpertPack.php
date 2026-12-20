<?php

namespace App\Models;

use App\Domain\Expert\KnowledgePack;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 某一次编译产出的成品知识包。
 *
 * 每次重新编译出新版本而不是原地改：正在生成中的会话记着自己用的是哪一版，
 * 换了知识包不该让它中途改主意；出了问题也能对着两版 diff 看是哪条知识带偏了。
 */
class AiExpertPack extends Model
{
    protected $table = 'ai_expert_packs';

    protected $fillable = [
        'expert_id',
        'version',
        'pack_json',
        'stats_json',
        'is_current',
        'created_by',
    ];

    protected $casts = [
        'expert_id' => 'integer',
        'version' => 'integer',
        'pack_json' => 'array',
        'stats_json' => 'array',
        'is_current' => 'boolean',
    ];

    public function expert(): BelongsTo
    {
        return $this->belongsTo(AiExpert::class, 'expert_id');
    }

    public function knowledgePack(): KnowledgePack
    {
        return KnowledgePack::fromArray($this->pack_json);
    }
}
