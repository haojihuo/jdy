<?php

namespace App\Domain\Generation\Import;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\ImportRunStatus;
use App\Domain\Generation\Publishing\PublishChat;
use App\Domain\Generation\Publishing\PublishFacts;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Insight\Semantic\SemanticCardRepository;
use App\Models\AiGenBlueprint;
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

            // E3 隐患 1：已建好的对象续传时会跳过，不能把最新蓝图整个记成「已落库」
            $blueprintId = (int) $record->id;
            if ($resumable !== null && $session->isStudio()) {
                [$blueprintId, $idMap] = $this->resumeFrom($session, $resumable, $userId);
                $resumable->id_map_json = $idMap;
            }

            $run = $resumable ?? new AiGenImportRun([
                'session_id' => $session->id,
                'company_id' => $session->company_id,
                'kind' => AiGenImportRun::KIND_IMPORT,
                'created_by' => $userId ?? $session->user_id,
                'attempt' => 0,
            ]);

            $run->fill([
                // 续传时也重新绑定蓝图版本：用户可能在失败后改了蓝图
                'blueprint_id' => $blueprintId,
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

    /** 一趟导入最长跑多久（ImportBlueprintJob::$timeout 半小时，加一点余量）。过了还是 running，就是任务早没了 */
    private const STALE_MINUTES = 35;

    /** 已经有一趟在跑、而且任务还活着：再点一次「发布」不该再派一个任务，两个任务会各建一份 */
    public function importInFlight(AiGenSession $session): bool
    {
        return $this->runsOfKind($session, AiGenImportRun::KIND_IMPORT)
            ->where('status', ImportRunStatus::Running->value)
            ->where('started_at', '>', now()->subMinutes(self::STALE_MINUTES))
            ->exists();
    }

    /**
     * 续传要写哪一版、从哪份地址簿接着建（见 AsBuilt）。
     *
     * 改动只落在还没建的对象上：直接用最新那一版，发完就是最新的。改到了已建好的对象：存一份「平台真实样子」
     * 的快照，用它续传、也把它记成已落库，剩下的差异就会显示成「有改动没同步」。
     *
     * @return array{0: int, 1: array<string, mixed>}  蓝图记录编号、地址簿
     */
    private function resumeFrom(AiGenSession $session, AiGenImportRun $run, ?int $userId): array
    {
        $idMap = is_array($run->id_map_json) ? $run->id_map_json : [];

        // 只差报表时系统已经算发布了，中间可能同步过：平台此刻的样子以最近那趟同步为准
        $synced = $this->runsOfKind($session, AiGenImportRun::KIND_SYNC)->where('id', '>', $run->id)->exists();
        if ($synced && ($map = $this->latestIdMap($session)) !== []) {
            $idMap = $map;
        }

        $latest = $this->blueprints->latestRecord($session);
        $baseId = (int) ($session->published_blueprint_id ?: $run->blueprint_id);

        if ($latest === null || $baseId === (int) $latest->id) {
            return [(int) ($latest?->id ?? $run->blueprint_id), $idMap];
        }

        $base = AiGenBlueprint::query()->where('session_id', $session->id)->whereKey($baseId)->first();
        if (! is_array($base?->blueprint_json) || ! is_array($latest->blueprint_json)) {
            return [(int) $latest->id, $idMap];
        }

        $composed = AsBuilt::compose($base->blueprint_json, $latest->blueprint_json, $idMap);
        $idMap = AsBuilt::markStale($idMap, $composed['stale']);

        if ($composed['same']) {
            return [(int) $latest->id, $idMap];
        }

        return [(int) $this->blueprints->saveSnapshot($session, $composed['blueprint'], $userId)->id, $idMap];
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

        // E3：同样的平台故障连着几次了，据此不再劝人「再点一次」
        $attributes = $run->isDemo() ? [] : ['progress_json' => array_replace((array) $run->progress_json, ['streak' => PublishFacts::nextStreak($run, $status, $errors)])];

        $run->update($attributes + [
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
            if ($status !== ImportRunStatus::RolledBack) {
                PublishChat::announce($session);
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

        // 「同步没完成」（契约 43 · 7.4）：不开新记录，续跑那一条 —— 停在退回途中就接着退回，停在删除段就接着删完。
        // 放在「没有新改动」判断之前：这时蓝图被锁着，最新版本本来就不会变
        $incomplete = $this->resumableSync($session);

        if ($incomplete !== null) {
            return $incomplete;
        }

        $latest = $this->blueprints->latestRecord($session);

        // 没有新改动，但上次同步有几样被套餐挡下：升级后允许再推一次，只补没建的
        if ($latest === null || ((int) $latest->id === (int) $session->published_blueprint_id && ! \App\Domain\Generation\Publishing\PublishGap::retryableBySync($session))) {
            throw StageConflictException::nothingToSync();
        }

        // 首次发布查自检，同步也要查：同步动的是正在用的系统（E3 隐患 2）。没有自检记录的老版本不拦
        $issues = \App\Domain\Generation\Blueprint\Blueprint::fromArray($latest->blueprint_json)->precheckIssues();
        if (in_array('error', array_column(array_filter($issues, 'is_array'), 'level'), true)) {
            throw StageConflictException::precheckNotPassed();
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

            $atomic = (bool) config('ai_models.plan.atomic_sync', false);
            $idMap = $this->latestIdMap($session);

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
                'id_map_json' => $idMap,
                'attempt' => 1,
                'created_by' => $userId ?? $session->user_id,
                'started_at' => now(),
            ]);

            // 原子同步：领取时就定下这一趟走哪种（中途改开关不影响），并记下同步前的地址簿，退回时还原成它
            if ($atomic) {
                $run->forceFill([
                    'sync_mode' => self::SYNC_ATOMIC,
                    'progress_json' => ['id_map_before' => $idMap === [] ? (object) [] : $idMap],
                ]);
            }

            $run->save();

            return $run->refresh();
        });
    }

    public const SYNC_ATOMIC = 'atomic';

    /**
     * 最近一趟同步是「同步没完成」就把它重新领出来（running、attempt+1）；否则 null。
     *
     * @throws StageConflictException
     */
    private function resumableSync(AiGenSession $session): ?AiGenImportRun
    {
        return DB::transaction(function () use ($session): ?AiGenImportRun {
            $last = $this->runsOfKind($session, AiGenImportRun::KIND_SYNC)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($last === null || $last->status !== ImportRunStatus::Incomplete) {
                return null;
            }

            $last->forceFill([
                'status' => ImportRunStatus::Running->value,
                'attempt' => (int) $last->attempt + 1,
                'started_at' => now(),
                'finished_at' => null,
            ])->save();

            return $last->refresh();
        });
    }

    /** 这一趟是不是原子同步（契约 43 · 7.2） */
    public static function isAtomic(AiGenImportRun $run): bool
    {
        return ($run->getAttribute('sync_mode') ?? null) === self::SYNC_ATOMIC;
    }

    /**
     * 「同步没完成」锁（契约 43 · 7.5）：本会话最近一次同步是 incomplete 时，蓝图不许再写。
     */
    public static function syncIncomplete(int $sessionId): bool
    {
        $status = AiGenImportRun::query()
            ->where('session_id', $sessionId)
            ->where('kind', AiGenImportRun::KIND_SYNC)
            ->orderByDesc('id')
            ->value('status');

        return ($status instanceof ImportRunStatus ? $status->value : $status) === ImportRunStatus::Incomplete->value;
    }

    /**
     * 给前端顶栏用的同步状态（契约 43 · 7.5）。
     *
     * @return array{sync_state: string|null, incomplete_phase: string|null, steps_summary: array{done: int, failed: int, compensated: int}|null}
     */
    public function syncState(AiGenImportRun $run): array
    {
        if (! $run->isSync()) {
            return ['sync_state' => null, 'incomplete_phase' => null, 'steps_summary' => null];
        }

        $state = match ($run->status) {
            ImportRunStatus::Incomplete => 'incomplete',
            ImportRunStatus::RolledBack => 'rolled_back',
            default => 'ok',
        };

        $phase = null;
        if ($state === 'incomplete') {
            $phase = ($run->getAttribute('phase_reached') ?? null) === 'rollback' ? 'rollback' : 'delete';
        }

        $summary = null;
        if (self::isAtomic($run)) {
            $summary = (new \App\Publish\Sync\SyncJournal((int) $run->company_id, (int) $run->session_id, (int) $run->id))->summary();
        }

        return ['sync_state' => $state, 'incomplete_phase' => $phase, 'steps_summary' => $summary];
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
        ?string $phaseReached = null,
    ): AiGenImportRun {
        if (self::isAtomic($run)) {
            // 原子同步回报的是完整地址簿（删掉的对象已经从里面去掉，退回时已还原），整份替换，不逐类合并
            if ($idMap !== [] || $status === ImportRunStatus::RolledBack) {
                $run->forceFill(['id_map_json' => $idMap])->save();
            }

            if ($phaseReached !== null && in_array($phaseReached, ['create', 'update', 'delete', 'rollback'], true)) {
                $run->forceFill(['phase_reached' => $phaseReached])->save();
            }
        } else {
            $run = $this->progress($run, [], $idMap);
        }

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
        if ($session !== null) {
            PublishChat::announce($session);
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
     * 原子同步退回成功（rolled_back）的那一趟也算：退回时打印模板、报表是按旧内容重建的，id 变了，
     * 删了又恢复 / 建了又删的栏目也记在它的地址簿里，它才是平台此刻的真实样子。
     *
     * @return array<string, mixed>
     */
    public function latestIdMap(AiGenSession $session): array
    {
        $run = AiGenImportRun::query()
            ->where('session_id', $session->id)
            ->whereIn('kind', AiGenImportRun::STRUCTURAL_KINDS)
            ->where(function (Builder $query): void {
                $query->whereIn('status', [
                    ImportRunStatus::Succeeded->value,
                    ImportRunStatus::PartiallySucceeded->value,
                ])->orWhere(function (Builder $query): void {
                    $query->where('kind', AiGenImportRun::KIND_SYNC)
                        ->where('sync_mode', self::SYNC_ATOMIC)
                        ->where('status', ImportRunStatus::RolledBack->value);
                });
            })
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
