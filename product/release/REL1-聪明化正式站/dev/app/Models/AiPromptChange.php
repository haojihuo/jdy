<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 平台后台 X4：提示词「设为生效」的双审单（通用双审组件 E2 的后端一侧） */
class AiPromptChange extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const WITHDRAWN = 'withdrawn';

    protected $table = 'ai_prompt_changes';

    protected $fillable = [
        'slot', 'action', 'template_id', 'company_ids', 'base_state', 'note', 'status',
        'requested_by', 'requested_by_name', 'reviewed_by', 'reviewed_by_name', 'reviewed_at', 'review_note',
    ];

    protected $casts = [
        'template_id' => 'integer',
        'company_ids' => 'array',
        'base_state' => 'array',
        'requested_by' => 'integer',
        'reviewed_by' => 'integer',
        'reviewed_at' => 'datetime',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(AiPromptTemplate::class, 'template_id');
    }
}
