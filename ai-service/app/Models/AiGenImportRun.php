<?php

namespace App\Models;

use App\Domain\Generation\ImportRunStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiGenImportRun extends Model
{
    protected $table = 'ai_gen_import_runs';

    protected $fillable = [
        'session_id',
        'company_id',
        'kind',
        'blueprint_id',
        'status',
        'target_system_app_id',
        'progress_json',
        'changes_json',
        'id_map_json',
        'error_json',
        'attempt',
        'created_by',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'session_id' => 'integer',
        'company_id' => 'integer',
        'blueprint_id' => 'integer',
        'status' => ImportRunStatus::class,
        'target_system_app_id' => 'integer',
        'progress_json' => 'array',
        'changes_json' => 'array',
        'id_map_json' => 'array',
        'error_json' => 'array',
        'attempt' => 'integer',
        'created_by' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public const KIND_IMPORT = 'import';

    public const KIND_SYNC = 'sync';

    /** 发布后往表单里填演示数据的那一趟。不动结构，只写数据，所以不影响会话阶段 */
    public const KIND_DEMO = 'demo';

    /** 会改租户库结构的两种趟：它们的 id_map 才是对象地址簿 */
    public const STRUCTURAL_KINDS = [self::KIND_IMPORT, self::KIND_SYNC];

    /** 套餐额度打满时数据工厂回的业务码，由网关原样带上来 */
    public const QUOTA_EXCEEDED = 'PLAN_DATA_FACTORY_QUOTA_EXCEEDED';

    /** 报表的数据源表单还是空表，数据工厂发布时推不出输出列（见 Publish\ImportFailure::SOURCE_EMPTY） */
    public const SOURCE_EMPTY = 'DATA_FLOW_SOURCE_EMPTY';

    /** 套餐挡下、跳过没建的（见 Publish\PlanLimits） */
    public const PLAN_LIMIT = 'PLAN_LIMIT';

    /** 不影响系统主体、条件满足后能续传补齐的那几种失败 */
    public const SOFT_CODES = [self::QUOTA_EXCEEDED, self::SOURCE_EMPTY, self::PLAN_LIMIT];

    public function isSync(): bool
    {
        return ($this->kind ?? self::KIND_IMPORT) === self::KIND_SYNC;
    }

    public function isDemo(): bool
    {
        return ($this->kind ?? self::KIND_IMPORT) === self::KIND_DEMO;
    }

    /**
     * 这一趟是不是只被套餐额度挡住了。
     *
     * 网关把额度截断连带的失败（报表没建成，报表页也就没数据）标成同一个业务码，
     * 所以判据就是「记下来的失败全都出自额度」。这种系统主体是完整的：栏目、表单、
     * 审批流、打印模板一个不少，差的只是几张报表 —— 当发布失败处理的话，用户既
     * 看不到已经建好的系统，也没法在工作台里继续改，而他唯一能做的只是升级套餐。
     */
    public function blockedOnlyByQuota(): bool
    {
        return $this->blockedOnlyBy([self::QUOTA_EXCEEDED]);
    }

    /**
     * 这一趟是不是只被「软」原因挡住：套餐额度，或报表的数据源表单还是空的。
     * 两种情况系统主体都完整可用，也都能在条件满足后按这条记录续传把报表补上。
     */
    public function blockedOnlySoftly(): bool
    {
        return $this->blockedOnlyBy(self::SOFT_CODES);
    }

    /**
     * 软失败里各出现了哪些业务码（去重），给界面按原因措辞用。
     *
     * @return array<int, string>
     */
    public function softReasons(): array
    {
        $codes = [];

        foreach (is_array($this->error_json) ? $this->error_json : [] as $error) {
            $code = is_array($error) ? ($error['remote_code'] ?? null) : null;

            if (is_string($code) && in_array($code, self::SOFT_CODES, true)) {
                $codes[$code] = true;
            }
        }

        return array_keys($codes);
    }

    /**
     * 失败清单逐条归类（见 ImportFailure::kindOf）。H2：给「继续发布」的常驻提示用。
     *
     * @return array<int, array<string, mixed>> 每条原样带上 kind
     */
    public function classifiedErrors(): array
    {
        $out = [];

        foreach (is_array($this->error_json) ? $this->error_json : [] as $error) {
            if (is_array($error)) {
                $out[] = $error + ['kind' => \App\Publish\ImportFailure::kindOf($error)];
            }
        }

        return $out;
    }

    /**
     * 这一趟没走完，但已经建出了应用：部分成功（主体都在），或中途失败但 app 已建。
     * 这种会话不该再表现得像「从没发布过」，界面要给「继续发布」。
     */
    public function partiallyBuilt(): bool
    {
        if (($this->kind ?? self::KIND_IMPORT) !== self::KIND_IMPORT) {
            return false;
        }

        return $this->status === ImportRunStatus::PartiallySucceeded
            || ($this->status === ImportRunStatus::Failed && (int) $this->target_system_app_id > 0);
    }

    /**
     * 剩下的失败是不是全都是「等一等、再续传就能好」的：软原因、下游临时故障、
     * 跟着它们一起没建成的报表页、或只差定时刷新。没有一条要用户先改设计。
     */
    public function blockedOnlyRetryably(): bool
    {
        $errors = $this->classifiedErrors();

        if ($errors === [] || $this->status !== ImportRunStatus::PartiallySucceeded) {
            return false;
        }

        foreach ($errors as $error) {
            if ($error['kind'] === \App\Publish\ImportFailure::KIND_NEEDS_FIX) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<int, string>  $codes */
    private function blockedOnlyBy(array $codes): bool
    {
        $errors = is_array($this->error_json) ? $this->error_json : [];

        if ($errors === [] || $this->status !== ImportRunStatus::PartiallySucceeded) {
            return false;
        }

        foreach ($errors as $error) {
            if (! is_array($error) || ! in_array($error['remote_code'] ?? null, $codes, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 哪些步骤还差几个对象没建。
     *
     * 从进度里数而不是从失败清单里数：额度撞墙之后剩下的报表连尝试都没尝试，
     * 它们不在失败清单里，但对用户来说一样是「还差这么多」。
     *
     * @return array<string, int>
     */
    public function shortfall(): array
    {
        $out = [];

        foreach ((is_array($this->progress_json) ? $this->progress_json : [])['steps'] ?? [] as $step) {
            if (! is_array($step)) {
                continue;
            }

            $missing = (int) ($step['total'] ?? 0) - (int) ($step['done'] ?? 0);

            if ($missing > 0) {
                $out[(string) ($step['key'] ?? '')] = $missing;
            }
        }

        return $out;
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(AiGenSession::class, 'session_id');
    }

    public function blueprint(): BelongsTo
    {
        return $this->belongsTo(AiGenBlueprint::class, 'blueprint_id');
    }
}
