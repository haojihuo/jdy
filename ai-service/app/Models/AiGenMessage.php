<?php

namespace App\Models;

use App\Domain\Generation\Stage;
use Illuminate\Database\Eloquent\Model;
use App\Domain\Attachments\AiSessionAttachment;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiGenMessage extends Model
{
    /** payload_json 里的标记：这条内容只给这个人看（按他的数据权限查出来的业务数据） */
    public const PRIVATE_TO = 'private_to';

    protected $table = 'ai_gen_messages';

    protected $fillable = [
        'session_id',
        'client_id',
        'turn_id',
        'stage',
        'role',
        'kind',
        'is_conversation',
        'content',
        'reasoning_content',
        'token_usage',
        'model',
        'blueprint_id',
        'selection_json',
        'ops_json',
        'payload_json',
        'proposal_id',
        'repair_of_id',
        'repair_round',
        // 计划模式（契约 43 · 2.1）：这条 AI 回复是在哪种模式下出的
        'edit_mode',
    ];

    protected $casts = [
        'session_id' => 'integer',
        'stage' => Stage::class,
        'is_conversation' => 'boolean',
        'token_usage' => 'array',
        'blueprint_id' => 'integer',
        'selection_json' => 'array',
        'ops_json' => 'array',
        'payload_json' => 'array',
        'proposal_id' => 'integer',
        'repair_of_id' => 'integer',
        'repair_round' => 'integer',
    ];

    /** 思维链体积大且可能泄露提示词，永不进入 API 响应 */
    protected $hidden = ['reasoning_content'];

    public function privateTo(): ?int
    {
        $to = is_array($this->payload_json) ? ($this->payload_json[self::PRIVATE_TO] ?? null) : null;

        return $to === null ? null : (int) $to;
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(AiGenSession::class, 'session_id');
    }

    /** 随这条消息发出去的附件 */
    public function attachments(): HasMany
    {
        return $this->hasMany(AiSessionAttachment::class, 'message_id')->select(AiSessionAttachment::CARD_COLUMNS)->orderBy('id');
    }
}
