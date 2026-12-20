<?php

namespace App\Domain\Generation\Import;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\ImportRunStatus;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Insight\Semantic\SemanticCardRepository;
use App\Models\AiGenImportRun;
use App\Models\AiGenSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 导入运行记录的生命周期。
 *
 * ai-service 不写租户库 —— 真正的落库由网关进程执行，因为只有网关侧
 * 才有 Bearer 鉴权、租户库就绪校验和订阅写拦截。这里只负责：
 *  - 发放一次导入的「令牌」（claim）：确认阶段就绪、锁住会话、返回要导的蓝图
 *  - 收集网关回报的进度与 id 映射
 *  - 记录最终结果并推进会话状态
 *
 * id 映射（client_node_id → column_id 等）是续传的全部依据：
 * 网关每建成一个对象就回报一次，中途挂了下次从映射表接着往后建。
 */
class ImportRunService
{
    public function __construct(
        private readonly BlueprintRepository $blueprints,
    ) {}

    /**
     * 领取一次导入。
     *
     * 同一会话不允许两次导入同时跑：已有 running 的记录就直接把它还回去，
     * 让网关继续（或让前端看到进度），而不是再建一条。
     *
     * @throws StageConflictException
     */
    public function claim(AiGenSession $session, ?int $userId = null): AiGenImportRun
    {
        if ($session->stage !== Stage::Import) {
            throw StageConflictException::wrongStage($session->stage, Stage::Import);
        }

        $record = $this->blueprints->latestConfirmed($session, Stage::Precheck);

        if ($record === null) {
            throw StageConflictException::upstreamNotConfirmed(Stage::Import, Stage::Precheck);
        }

        if (! $this->blueprints->latest($session)->precheckPassed()) {
            throw StageConflictException::precheckNotPassed();
        }

        return DB::transaction(function () use ($session, $record, $userId): AiGenImportRun {
            $running = $this->runsOfKind($session, AiGenImportRun::KIND_IMPORT)
                ->where('status', ImportRunStatus::Running->value)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($running !== null) {
                return $running;
            }

            // 上一次失败的记录直接续用：target_system_app_id 和 id_map 都还在，
            // 新建一条等于把已经建好的应用和栏目全忘掉，重跑会建出第二套
            $resumable = $this->runsOfKind($session, AiGenImportRun::KIND_IMPORT)
                ->whereIn('status', [ImportRunStatus::Failed->value, ImportRunStatus::PartiallySucceeded->value])
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $run = $resumable ?? new AiGenImportRun([
                'session_id' => $session->id,
                'company_id' => $session->company_id,
                'kind' => AiGenImportRun::KIND_IMPORT,
                'created_by' => $userId ?? $session->user_id,
                'attempt' => 0,
            ]);

            $run->fill([
                // 续传时也重新绑定蓝图版本：用户可能在失败后改了蓝图
                'blueprint_id' => $record->id,
                'status' => ImportRunStatus::Running->value,
                'attempt' => (int) $run->attempt + 1,
                'started_at' => now(),
                'finished_at' => null,
                'error_json' => null,
            ])->save();

            $session->update(['status' => SessionStatus::Importing->value]);

            return $run->refresh();
        });
    }

    /**
     * 网关回报进度。
     *
     * @param  array<string, mixed>  $progress
     * @param  array<string, mixed>  $idMap  与已有映射合并，不覆盖
     */
    public function progress(
        AiGenImportRun $run,
        array $progress = [],
        array $idMap = [],
        ?int $systemAppId = null,
    ): AiGenImportRun {
        $attributes = [];

        if ($progress !== []) {
            $attributes['progress_json'] = array_replace((array) $run->progress_json, $progress);
        }

        if ($idMap !== []) {
            $attributes['id_map_json'] = $this->mergeIdMap((array) $run->id_map_json, $idMap);
        }

        if ($systemAppId !== null && $systemAppId > 0) {
            $attributes['target_system_app_id'] = $systemAppId;
        }

        if ($attributes !== []) {
            $run->update($attributes);
        }

        return $run->refresh();
    }

    /**
     * 收尾。
     *
     * @param  array<string, mixed>  $progress
     * @param  array<string, mixed>  $idMap
     * @param  array<int, array>  $errors
     */
    public function finish(
        AiGenImportRun $run,
        ImportRunStatus $status,
        array $progress = [],
        array $idMap = [],
        array $errors = [],
        ?int $systemAppId = null,
    ): AiGenImportRun {
        $run = $this->progress($run, $progress, $idMap, $systemAppId);

        $run->update([
            'status' => $status->value,
            'error_json' => $errors === [] ? null : $errors,
            'finished_at' => now(),
        ]);

        $session = $run->session;

        // 演示数据那一趟只写数据不动结构：成败都不该把会话从「已发布」挪走
        if ($session !== null && ! $run->isDemo()) {
            $session->update($this->sessionAttributesFor($status, $session, $run));

            if ($status === ImportRunStatus::Succeeded) {
                $this->rebuildSemanticCards($session->refresh());
            }
        }

        return $run->refresh();
    }

    /**
     * 结构落库成功后重建这套系统的「语义卡」（AI 问数用的表单知识）。
     *
     * 语义卡是派生数据，生成失败不能影响发布结果，所以只记日志。
     */
    private function rebuildSemanticCards(AiGenSession $session): void
    {
        try {
            app(SemanticCardRepository::class)->syncFromSession($session);
        } catch (\Throwable $e) {
            Log::warning('ai-insight: 发布后生成语义卡失败', [
                'session_id' => $session->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 领取一次「往已发布系统里填演示数据」。
     *
     * 前置条件只有一个：系统已经发布（有 target_system_app_id）。id_map 从最近一次
     * 成功落库继承 —— 那里面有 formKey → definition_id / column_id，是写数据的地址簿。
     * 同一会话同时只跑一趟；上一趟无论成败都开新记录，因为重跑就是重新填一遍。
     *
     * @throws StageConflictException
     */
    public function claimDemo(AiGenSession $session, ?int $userId = null): AiGenImportRun
    {
        if (! $session->isStudio()) {
            throw StageConflictException::studioOnly();
        }

        if ((int) $session->target_system_app_id <= 0 || (int) $session->published_blueprint_id <= 0) {
            throw StageConflictException::notPublished();
        }

        return DB::transaction(function () use ($session, $userId): AiGenImportRun {
            $running = $this->runsOfKind($session, AiGenImportRun::KIND_DEMO)
                ->where('status', ImportRunStatus::Running->value)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($running !== null) {
                return $running;
            }

            $run = new AiGenImportRun([
                'session_id' => $session->id,
                'company_id' => $session->company_id,
                'kind' => AiGenImportRun::KIND_DEMO,
                'blueprint_id' => $session->published_blueprint_id,
                'status' => ImportRunStatus::Running->value,
                'target_system_app_id' => $session->target_system_app_id,
                'id_map_json' => $this->latestIdMap($session),
                'attempt' => 1,
                'created_by' => $userId ?? $session->user_id,
                'started_at' => now(),
            ]);

            $run->save();

            return $run->refresh();
        });
    }

    /** @return array<string, mixed> */
    private function sessionAttributesFor(
        ImportRunStatus $status,
        AiGenSession $session,
        AiGenImportRun $run,
    ): array {
        $attributes = match ($status) {
            // 全绿才算走完：部分成功仍停在导入阶段，让用户看着清单决定续传还是放弃
            ImportRunStatus::Succeeded => [
                'stage' => Stage::Done->value,
                'status' => SessionStatus::Completed->value,
            ],
            ImportRunStatus::RolledBack => [
                'stage' => Stage::Import->value,
                'status' => SessionStatus::Abandoned->value,
            ],
            default => [
                'stage' => Stage::Import->value,
                'status' => SessionStatus::Failed->value,
            ],
        };

        if (! $session->isStudio()) {
            return $attributes;
        }

        // 工作台的会话在发布后还要继续接 AI 修改指令，所以不能落到 completed ——
        // 那是 isTerminal() 的状态，beginGeneration 会一律拒绝。改用 phase 表达
        // 「已发布」，status 保持 active，同时记下同步基准（已落库的蓝图版本）。
        return match (true) {
            $status === ImportRunStatus::Succeeded => [
                'stage' => Stage::Done->value,
                'status' => SessionStatus::Active->value,
                'phase' => SessionPhase::Published->value,
                'target_system_app_id' => $run->target_system_app_id,
                'published_blueprint_id' => $run->blueprint_id,
            ],
            // 只差几张报表（套餐额度打满，或报表的数据源表单还是空表）：系统照样
            // 标成已发布，让他能进去用、能继续改。阶段留在 import 而不是 done，
            // 这样条件满足之后同一条运行记录还能续传，把缺的报表补上，而不是
            // 重新建出第二套系统。
            $run->blockedOnlySoftly() => [
                'stage' => Stage::Import->value,
                'status' => SessionStatus::Active->value,
                'phase' => SessionPhase::Published->value,
                'target_system_app_id' => $run->target_system_app_id,
                'published_blueprint_id' => $run->blueprint_id,
            ],
            $status === ImportRunStatus::RolledBack => [
                'stage' => Stage::Import->value,
                'status' => SessionStatus::Active->value,
                'phase' => SessionPhase::Ready->value,
                'target_system_app_id' => null,
                'published_blueprint_id' => null,
            ],
            default => $attributes + ['phase' => SessionPhase::Ready->value],
        };
    }

    /**
     * 领取一次「发布后的差异同步」。
     *
     * 与 claim() 的差别在于它不建东西、只推差异，所以前置条件也不同：
     * 会话必须已发布（有 target_system_app_id 与 published_blueprint_id），
     * 且最新蓝图确实不等于已落库的那一版。
     *
     * @throws StageConflictException
     */
    public function claimSync(AiGenSession $session, ?int $userId = null): AiGenImportRun
    {
        if (! $session->isStudio()) {
            throw StageConflictException::studioOnly();
        }

        if ((int) $session->target_system_app_id <= 0 || (int) $session->published_blueprint_id <= 0) {
            throw StageConflictException::notPublished();
        }

        $latest = $this->blueprints->latestRecord($session);

        if ($latest === null || (int) $latest->id === (int) $session->published_blueprint_id) {
            throw StageConflictException::nothingToSync();
        }

        return DB::transaction(function () use ($session, $latest, $userId): AiGenImportRun {
            $running = $this->runsOfKind($session, AiGenImportRun::KIND_SYNC)
                ->where('status', ImportRunStatus::Running->value)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($running !== null) {
                return $running;
            }

            // 同步不像导入那样续传：每一趟都是拿「最新 vs 已落库」重新算差异，
            // 上一趟失败的那些改动仍然在这次的差异里，所以直接开新记录。
            // id_map 从最近一次成功的落库继承，那是租户库对象的地址簿。
            $run = new AiGenImportRun([
                'session_id' => $session->id,
                'company_id' => $session->company_id,
                'kind' => AiGenImportRun::KIND_SYNC,
                'blueprint_id' => $latest->id,
                'status' => ImportRunStatus::Running->value,
                'target_system_app_id' => $session->target_system_app_id,
                'id_map_json' => $this->latestIdMap($session),
                'attempt' => 1,
                'created_by' => $userId ?? $session->user_id,
                'started_at' => now(),
            ]);

            $run->save();

            return $run->refresh();
        });
    }

    /**
     * 同步收尾。
     *
     * 只有全绿才把 published_blueprint_id 推到这一版：部分失败时基准必须停在
     * 原处，否则那些没推成功的改动会被当成「已落库」，再也不会重试。
     *
     * @param  array<int, string>  $changes
     * @param  array<string, mixed>  $idMap
     * @param  array<int, array>  $errors
     */
    public function finishSync(
        AiGenImportRun $run,
        ImportRunStatus $status,
        array $changes = [],
        array $idMap = [],
        array $errors = [],
    ): AiGenImportRun {
        $run = $this->progress($run, [], $idMap);

        $run->update([
            'status' => $status->value,
            'changes_json' => $changes,
            'error_json' => $errors === [] ? null : $errors,
            'finished_at' => now(),
        ]);

        $session = $run->session;

        if ($session !== null && $status === ImportRunStatus::Succeeded) {
            $session->update(['published_blueprint_id' => $run->blueprint_id]);
            $this->rebuildSemanticCards($session->refresh());
        }

        return $run->refresh();
    }

    /**
     * 最近一趟。
     *
     * 不指定 kind 时只看会改结构的两种（import / sync）：前端的发布进度、
     * 「差几张报表」提示都读的是它，中间插进来一趟演示数据不该把这些挤掉。
     */
    public function latest(AiGenSession $session, ?string $kind = null): ?AiGenImportRun
    {
        $query = AiGenImportRun::query()->where('session_id', $session->id);

        if ($kind !== null) {
            $query->where('kind', $kind);
        } else {
            $query->whereIn('kind', AiGenImportRun::STRUCTURAL_KINDS);
        }

        return $query->orderByDesc('id')->first();
    }

    public function find(AiGenSession $session, int $runId): ?AiGenImportRun
    {
        return AiGenImportRun::query()
            ->where('session_id', $session->id)
            ->where('id', $runId)
            ->first();
    }

    /** @return Builder<AiGenImportRun> */
    private function runsOfKind(AiGenSession $session, string $kind): Builder
    {
        return AiGenImportRun::query()
            ->where('session_id', $session->id)
            ->where('kind', $kind);
    }

    /**
     * 租户库对象的地址簿：最近一次成功（或部分成功）的落库留下的 id 映射。
     *
     * @return array<string, mixed>
     */
    private function latestIdMap(AiGenSession $session): array
    {
        $run = AiGenImportRun::query()
            ->where('session_id', $session->id)
            ->whereIn('kind', AiGenImportRun::STRUCTURAL_KINDS)
            ->whereIn('status', [
                ImportRunStatus::Succeeded->value,
                ImportRunStatus::PartiallySucceeded->value,
            ])
            ->orderByDesc('id')
            ->first();

        return is_array($run?->id_map_json) ? $run->id_map_json : [];
    }

    /**
     * 合并 id 映射。
     *
     * 每一类对象一个子映射（columns / definitions / prints / flows），
     * 逐类合并而不是整体覆盖 —— 网关是分步回报的，整体覆盖会把上一步的映射抹掉。
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergeIdMap(array $current, array $incoming): array
    {
        foreach ($incoming as $kind => $map) {
            if (! is_array($map)) {
                $current[$kind] = $map;

                continue;
            }

            $current[$kind] = array_replace(
                is_array($current[$kind] ?? null) ? $current[$kind] : [],
                $map,
            );
        }

        return $current;
    }
}
