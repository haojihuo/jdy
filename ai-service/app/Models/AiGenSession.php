<?php

namespace App\Models;

use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\KnowledgePack;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AiGenSession extends Model
{
    use SoftDeletes;

    protected $table = 'ai_gen_sessions';

    protected $fillable = [
        'company_id',
        'user_id',
        'mode',
        'stage',
        'status',
        'phase',
        'title',
        'system_name',
        'name_locked',
        'prefs_json',
        'product_json',
        'intent_text',
        'domain',
        'expert_id',
        'expert_pack_version',
        'routing_json',
        'clarify_round',
        'completeness_json',
        'target_system_app_id',
        'published_blueprint_id',
        'model',
        'token_usage',
        'last_error',
        'progress_json',
        'turn_json',
        'working_json',
        'attach_scope_json',
        // E3：检查器「不用管」的几条 + 最近一次角色复核
        'review_json',
        // 计划模式（契约 43 · 2.1）：null = 没选过按默认；direct / plan = 客户选过
        'edit_mode',
        'heartbeat_at',
        'confirmed_stage_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'user_id' => 'integer',
        'mode' => SessionMode::class,
        'stage' => Stage::class,
        'status' => SessionStatus::class,
        'phase' => SessionPhase::class,
        'expert_id' => 'integer',
        'expert_pack_version' => 'integer',
        'routing_json' => 'array',
        'product_json' => 'array',
        'name_locked' => 'boolean',
        'prefs_json' => 'array',
        'clarify_round' => 'integer',
        'completeness_json' => 'array',
        'target_system_app_id' => 'integer',
        'published_blueprint_id' => 'integer',
        'token_usage' => 'array',
        'progress_json' => 'array',
        'turn_json' => 'array',
        'working_json' => 'array',
        'attach_scope_json' => 'array',
        'review_json' => 'array',
        'heartbeat_at' => 'datetime',
        'confirmed_stage_at' => 'datetime',
    ];

    public function blueprints(): HasMany
    {
        return $this->hasMany(AiGenBlueprint::class, 'session_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AiGenMessage::class, 'session_id');
    }

    public function importRuns(): HasMany
    {
        return $this->hasMany(AiGenImportRun::class, 'session_id');
    }

    public function latestBlueprint(?Stage $stage = null): ?AiGenBlueprint
    {
        return $this->blueprints()
            ->when($stage !== null, fn ($q) => $q->where('stage', $stage->value))
            ->orderByDesc('version')
            ->first();
    }

    public function latestImportRun(): ?AiGenImportRun
    {
        return $this->importRuns()->orderByDesc('id')->first();
    }

    public function expert(): BelongsTo
    {
        return $this->belongsTo(AiExpert::class, 'expert_id');
    }

    /** 工作台里点「创建系统」建出来、还没说过需求的会话（契约 30 · 2.1） */
    public function isBlank(): bool
    {
        return $this->isStudio() && trim((string) $this->intent_text) === '';
    }

    public function isStudio(): bool
    {
        return ($this->mode ?? SessionMode::Wizard)->isStudio();
    }

    /**
     * 这次生成有没有专家接管。
     *
     * 专家能力全部挂在这个判断下面 —— 老向导（wizard）永远为 false，工作台
     * 会话没匹配到专家时也为 false，两者都原样走通用流程。
     */
    public function hasExpert(): bool
    {
        return $this->isStudio() && $this->expert_id !== null;
    }

    /**
     * 本次生成锁定的那一版知识包。
     *
     * 取的是会话记下的 expert_pack_version 而不是专家的当前版本：知识包随时
     * 可能被重新编译，生成到一半换蓝本会让目录和字段对不上。
     *
     * 有子专家时是整支团队合并后的那一份（契约 30 · 2.8）。
     */
    public function knowledgePack(): KnowledgePack
    {
        if (ExpertTeam::hasMembers($this)) {
            return ExpertTeam::pack($this);
        }

        if (! $this->hasExpert()) {
            return KnowledgePack::empty();
        }

        return $this->expert?->knowledgePack($this->expert_pack_version) ?? KnowledgePack::empty();
    }

    /**
     * 相位。老会话（wizard，或 studio 建表前留下的行）没写这一列，
     * 按阶段推导一个，免得前端到处判空。
     */
    public function phaseOrDerived(): SessionPhase
    {
        return $this->phase ?? SessionPhase::fromStage($this->stage);
    }
}
