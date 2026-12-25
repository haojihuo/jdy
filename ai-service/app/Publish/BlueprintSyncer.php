<?php

namespace App\Publish;

use App\Models\AiGenSyncStep;
use App\Publish\Sync\SyncExecutor;
use App\Publish\Sync\SyncJournal;
use App\Publish\Sync\SyncPlatform;
use App\Publish\Sync\SyncPrecheck;
use App\Publish\Sync\SyncRollback;
use App\Publish\Sync\SyncSteps;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 把「已发布之后的蓝图改动」同步进租户库。
 *
 * 为什么不复用 {@see BlueprintImporter}：导入器是只建不改的。栏目靠
 * client_node_id 幂等键，同一个 key 再提交只会把已存在的那一行还回来，
 * 不会改名也不会移动；表单定义是 insert-only；审批流只要已启用就跳过。
 * 拿导入器去同步一次改动，结果是「什么都没发生」或者「多出一份草稿」。
 *
 * 所以同步走的是平台给人用的那几个写接口，和用户在 CUBE 系统设置里点出来的
 * 效果完全一致：
 *   栏目 → 建 / 改名 / 移动 / 删除
 *   表单 → 再存一版定义（平台语义就是「另存新版本」）
 *   审批流 → 新建版本 → 写入 → 启用（旧版降为 history，在途实例不受影响）
 *   打印模板 → 原地更新，没有就新建
 *   数据流 → 整图替换后重新发布，删掉的连物理表一起清
 *
 * 比较基准是上一次成功落库的那一版蓝图（published_blueprint_id）。只有真的
 * 变了的对象才去写，这样一次「改一个字段标签」不会把十几张表单全部另存一遍。
 */
class BlueprintSyncer
{
    /** @var array<string, mixed> */
    private array $idMap = [];

    /** @var array<int, array<string, mixed>> */
    private array $errors = [];

    /** @var array<int, string> 给用户看的「这次同步做了什么」 */
    private array $changes = [];

    /**
     * @param  array<string, mixed>  $current  最新蓝图
     * @param  array<string, mixed>  $published  上一次落库的蓝图
     * @param  array<string, mixed>  $idMap  导入时建立的地址簿
     */
    public function sync(
        TenantWriter $writer,
        int $appId,
        array $current,
        array $published,
        array $idMap,
    ): SyncOutcome {
        $this->idMap = $idMap;
        $this->errors = [];
        $this->changes = [];

        $this->syncApp($writer, $appId, $current, $published);
        $this->syncColumns($writer, $appId, $current, $published);
        $this->syncDefinitions($writer, $appId, $current, $published);
        $this->syncPrints($writer, $appId, $current, $published);
        $this->syncFlows($writer, $appId, $current, $published);
        $this->syncDataFlows($writer, $appId, $current, $published);
        $this->syncPages($writer, $appId, $current, $published);
        $this->syncDocRules($writer, $appId, $current, $published);

        return new SyncOutcome(
            $this->errors === [] ? 'succeeded' : 'partially_succeeded',
            $this->changes,
            $this->idMap,
            $this->errors,
            $appId,
        );
    }

    // ---------- 原子同步（契约 43 · 7.2，开关 ai_models.plan.atomic_sync） ----------

    /**
     * 「要么全改，要么不改」：排步骤 → 预检 → 按 create / update / delete 执行 → 出错退回。
     *
     *   - 预检不过：平台一处不动，failed + SYNC_PRECHECK_FAILED；
     *   - create / update 段任一步失败：按日志倒序退回，全部退回成功 = rolled_back，地址簿还原；
     *   - delete 段失败：开发服实测删除可恢复（atomic_sync_delete_rollback 开），同样整体退回；
     *     开关关掉时不退回，标 incomplete，重试只把剩下的删完；
     *   - 退回也失败：incomplete（phase_reached = rollback），重试接着退回。
     *
     * 同一个 run 再调一次（重试）时按日志续做，做过的步骤不会再做。
     *
     * @param  array<string, mixed>  $current  这一趟要落到的蓝图
     * @param  array<string, mixed>  $published  上次落库的蓝图
     * @param  array<string, mixed>  $idMap  同步前的地址簿（重试时以日志里记下的为准）
     */
    public function syncAtomic(
        TenantWriter $writer,
        SyncPlatform $platform,
        SyncJournal $journal,
        int $appId,
        array $current,
        array $published,
        array $idMap,
        ?bool $deleteRollback = null,
    ): SyncOutcome {
        $deleteRollback ??= (bool) config('ai_models.plan.atomic_sync_delete_rollback', true);
        $steps = $journal->plan();

        // 第一次执行：排步骤、预检、记下清单
        if ($steps === null) {
            $planned = SyncSteps::plan($current, $published, $idMap);
            // R2：这家企业写不了单据生成规则（套餐 / 权限 / 服务没接上）时拿掉这几步，照实提醒，不拦整趟同步
            [$planned['steps'], $docWhy] = \App\Publish\Sync\DocRuleSync::dropIfUnavailable(
                $planned['steps'],
                new DocgenClient($writer->companyId(), $writer->operatorId()),
                $appId,
            );
            if ($docWhy !== null) {
                $planned['notices'][] = $docWhy.'。';
            }
            $errors = (new SyncPrecheck)->check($planned['steps'], $current, $idMap, $appId, $platform);

            if ($errors !== []) {
                Log::info('ai.sync.precheck_failed', ['run_id' => $journal->runId, 'problems' => count($errors)]);

                return $this->atomicOutcome('failed', [], $idMap, $errors, $appId, null);
            }

            $steps = $planned['steps'];
            $journal->savePlan($steps, $idMap);
            $journal->savePlanNotices($planned['notices']);
        }

        $before = $journal->idMapBefore() ?? $idMap;

        if ($journal->phaseReached() === SyncSteps::ROLLBACK) {
            return $this->rollbackAtomic($writer, $platform, $journal, $appId, $published, $before, null);
        }

        $rows = $journal->rows();
        $finished = [];

        foreach ($rows as $row) {
            if ($row->phase !== SyncSteps::ROLLBACK && $row->status === AiGenSyncStep::DONE && isset($row->inverse_json['plan_index'])) {
                $finished[(int) $row->inverse_json['plan_index']] = true;
            }
        }

        $executor = new SyncExecutor($writer, $platform, $journal, $appId, $current, $published, $journal->replay($before, $rows));
        $failure = null;
        $failedPhase = null;
        $reached = $journal->phaseReached();

        foreach ($steps as $index => $step) {
            if (isset($finished[$index])) {
                continue;
            }

            if ($reached !== $step['phase']) {
                $journal->reach($reached = (string) $step['phase']);
            }

            $row = $journal->start($step, $executor->inverseBefore($step), $index);

            try {
                if (($limit = $this->planBlocks($step, $writer, $journal)) !== null) {
                    throw $limit;
                }
                $result = $executor->run($step, $row);
                $journal->done($row, $result['platform_id'], $result['inverse'] + ['change' => $result['change']], $result['patch']);
            } catch (Throwable $e) {
                // 套餐放不下的新报表 / 新规则：跳过这一样，不把整趟退回；什么都还没写进去才算（写了一半的照旧退回）
                $limit = $this->planRefusal($step, $e, $writer);
                if ($limit !== null && (string) $row->refresh()->platform_id === '') {
                    $journal->done($row, null, ['op' => 'none', 'plan_skipped' => $limit->toArray(), 'change' => $limit->getMessage()]);

                    continue;
                }
                $journal->fail($row, $e);
                $failure = SyncJournal::errorOf($e, (string) $step['kind'], (string) $step['object_key']);
                $failedPhase = (string) $step['phase'];
                Log::warning('ai.sync.step_failed', [
                    'run_id' => $journal->runId,
                    'seq' => $row->seq,
                    'phase' => $failedPhase,
                    'kind' => $step['kind'],
                    'action' => $step['action'],
                    'error' => mb_substr($e->getMessage(), 0, 300),
                ]);

                break;
            }
        }

        if ($failure === null) {
            return $this->atomicOutcome('succeeded', $this->changesOf($journal), $executor->idMap(), self::planSkips($journal), $appId, $reached ?? SyncSteps::DELETE);
        }

        if ($failedPhase === SyncSteps::DELETE && ! $deleteRollback) {
            // 新建和改引用都已成功，删除放最后：停在这里不退回，往后补完
            return $this->atomicOutcome('incomplete', $this->changesOf($journal), $executor->idMap(), [
                [
                    'code' => 'SYNC_INCOMPLETE',
                    'message' => '同步没完成：新的改动都已写进系统，但删除旧内容时出错（'.($failure['message'] ?? '').'）。先点「继续同步」把剩下的删完，再接着改。',
                ],
                $failure,
            ], $appId, SyncSteps::DELETE);
        }

        return $this->rollbackAtomic($writer, $platform, $journal, $appId, $published, $before, $failure);
    }

    /**
     * 任务崩了（超时、致命错误）：先尝试把做过的退回，再报。
     *
     * @param  array<string, mixed>  $published
     * @param  array<string, mixed>  $idMap
     */
    public function rollbackAfterCrash(
        TenantWriter $writer,
        SyncPlatform $platform,
        SyncJournal $journal,
        int $appId,
        array $published,
        array $idMap,
        string $reason,
    ): SyncOutcome {
        $before = $journal->idMapBefore() ?? $idMap;

        return $this->rollbackAtomic($writer, $platform, $journal, $appId, $published, $before, [
            'code' => 'IMPORT_JOB_CRASHED',
            'message' => '后台同步任务异常退出：'.$reason,
        ]);
    }

    /**
     * @param  array<string, mixed>  $published
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>|null  $failure  这次出错的原因；续退回时为 null，从日志里找
     */
    private function rollbackAtomic(
        TenantWriter $writer,
        SyncPlatform $platform,
        SyncJournal $journal,
        int $appId,
        array $published,
        array $before,
        ?array $failure,
    ): SyncOutcome {
        $failure ??= $this->firstFailure($journal);
        $reason = (string) ($failure['message'] ?? '原因未知');

        $rollback = new SyncRollback;

        if ($rollback->run($journal, $writer, $platform, $appId, $published, $before)) {
            return $this->atomicOutcome('rolled_back', [], $rollback->idMap(), array_values(array_filter([
                [
                    'code' => 'SYNC_ROLLED_BACK',
                    'message' => '同步没成功，正在用的系统已经退回同步前的样子：'.$reason.'。你的改动还在工作台里，可以再点「同步到系统」。',
                ],
                $failure,
            ])), $appId, SyncSteps::ROLLBACK);
        }

        $stuck = $rollback->errors()[0]['message'] ?? '原因未知';

        return $this->atomicOutcome('incomplete', [], $rollback->idMap(), array_values(array_filter(array_merge([
            [
                'code' => 'SYNC_INCOMPLETE',
                'message' => '同步没完成：出错后退回同步前也没退完（'.$stuck.'）。先点「继续同步」把在用系统恢复好，再接着改。',
            ],
            $failure,
        ], $rollback->errors()))), $appId, SyncSteps::ROLLBACK);
    }

    /** @return array<string, mixed>|null */
    private function firstFailure(SyncJournal $journal): ?array
    {
        foreach ($journal->rows() as $row) {
            if ($row->phase !== SyncSteps::ROLLBACK && $row->status === AiGenSyncStep::FAILED && is_array($row->error_json)) {
                return $row->error_json;
            }
        }

        return null;
    }

    /** @return array<int, string> 做成了的改动（按日志，重试前做过的也算），加上要人工处理的提醒 */
    private function changesOf(SyncJournal $journal): array
    {
        $changes = [];

        foreach ($journal->rows() as $row) {
            $text = $row->inverse_json['change'] ?? null;

            if ($row->phase !== SyncSteps::ROLLBACK && $row->status === AiGenSyncStep::DONE && is_string($text) && $text !== '') {
                $changes[] = $text;
            }
        }

        foreach ($journal->planNotices() as $notice) {
            $changes[] = '提醒：'.$notice;
        }

        return array_values(array_unique($changes));
    }

    /**
     * @param  array<int, string>  $changes
     * @param  array<string, mixed>  $idMap
     * @param  array<int, array<string, mixed>>  $errors
     */
    private ?string $rulesOff = null;

    private bool $rulesAsked = false;

    /** 不用真去建就知道建不了的：套餐不许新建规则；报表页要用的报表刚被套餐挡下 */
    private function planBlocks(array $step, TenantWriter $writer, SyncJournal $journal): ?ImportFailure
    {
        if ($step['action'] !== 'create') {
            return null;
        }
        $key = (string) $step['object_key'];
        if ($step['kind'] === 'doc_rule') {
            if (! $this->rulesAsked) {
                [$this->rulesOff, $this->rulesAsked] = [PlanLimits::rulesOff($writer->companyId(), $writer->operatorId()), true];
            }

            return $this->rulesOff === null ? null : PlanLimits::skipped('doc_rules', $key, self::planName($step), $this->rulesOff, 403);
        }
        if ($step['kind'] === 'page') {
            $flows = array_column(array_filter((array) ($step['needs'] ?? []), static fn ($n): bool => is_array($n) && ($n[0] ?? '') === 'data_flows'), 1);
            foreach (self::planSkips($journal) as $skip) {
                if ($skip['step'] === 'data_flows' && in_array($skip['object_key'], $flows, true)) {
                    return PlanLimits::skipped('pages', $key, self::planName($step), '它要用的报表受套餐限制没有建成，报表补上它就跟着补上');
                }
            }
        }

        return null;
    }

    private function planRefusal(array $step, Throwable $e, TenantWriter $writer): ?ImportFailure
    {
        if (! $e instanceof ImportFailure || $step['action'] !== 'create' || ! in_array($step['kind'], ['data_flow', 'page', 'doc_rule'], true)) {
            return null;
        }
        if ($e->remoteCode === ImportFailure::PLAN_LIMIT) {
            return $e;
        }
        if ($step['kind'] === 'data_flow' && $e->remoteCode === ImportFailure::QUOTA_EXCEEDED) {
            $e = new ImportFailure('data_flows', (string) $step['object_key'], $e->getMessage(), 402, 'QUOTA_EXCEEDED', ['meter' => 'data_factory_cards'] + $e->data);
        }

        return PlanLimits::refusal($e, self::planName($step), $writer->companyId());
    }

    private static function planName(array $step): string
    {
        return ['data_flow' => '报表', 'page' => '报表页', 'doc_rule' => '单据生成规则'][$step['kind']].'「'.$step['label'].'」';
    }

    /** @return list<array<string, mixed>> 这一趟被套餐挡下的；续跑时前一段记下的也在 */
    private static function planSkips(SyncJournal $journal): array
    {
        $out = [];
        foreach ($journal->rows() as $row) {
            if ($row->phase !== SyncSteps::ROLLBACK && $row->status === AiGenSyncStep::DONE && is_array($row->inverse_json['plan_skipped'] ?? null)) {
                $out[] = $row->inverse_json['plan_skipped'];
            }
        }

        return $out;
    }

    private function atomicOutcome(string $status, array $changes, array $idMap, array $errors, int $appId, ?string $phase): SyncOutcome
    {
        return new SyncOutcome($status, $changes, $idMap, $errors, $appId, $phase, 'atomic');
    }

    // ---------- R2 单据生成规则（老同步：逐条写，失败只记错） ----------

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $published
     */
    private function syncDocRules(TenantWriter $writer, int $appId, array $current, array $published): void
    {
        $steps = array_values(array_filter(
            SyncSteps::plan($current, $published, $this->idMap)['steps'],
            static fn (array $s): bool => ($s['kind'] ?? '') === 'doc_rule',
        ));
        if ($steps === []) {
            return;
        }

        $docgen = new DocgenClient($writer->companyId(), $writer->operatorId());
        [$steps, $why] = \App\Publish\Sync\DocRuleSync::dropIfUnavailable($steps, $docgen, $appId);
        if ($why !== null) {
            $this->changes[] = '提醒：'.$why.'。';
        }

        foreach ($steps as $step) {
            try {
                $result = \App\Publish\Sync\DocRuleSync::run($docgen, $step, $current, $appId, $this->idMap);
            } catch (ImportFailure $e) {
                $this->errors[] = (PlanLimits::refusal($e, self::planName($step), $writer->companyId()) ?? $e)->toArray();

                continue;
            }
            $this->idMap = SyncJournal::applyPatch($this->idMap, $result['patch']);
            $this->changes[] = $result['change'];
        }
    }

    // ---------- 应用 ----------

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $published
     */
    private function syncApp(TenantWriter $writer, int $appId, array $current, array $published): void
    {
        $name = (string) ($current['app']['name'] ?? '');

        if ($name === '' || $name === (string) ($published['app']['name'] ?? '')) {
            return;
        }

        $this->attempt('app', $name, function () use ($writer, $appId, $name): void {
            $writer->renameApp($appId, $name);
            $this->changes[] = "系统改名为「{$name}」";
        });
    }

    // ---------- 栏目 ----------

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $published
     */
    private function syncColumns(TenantWriter $writer, int $appId, array $current, array $published): void
    {
        $now = $this->columnsByKey($current);
        $before = $this->columnsByKey($published);

        // 删除放最前面：先腾出位置，再处理新增与移动，避免同名冲突
        foreach ($before as $key => $column) {
            if (isset($now[$key])) {
                continue;
            }

            $columnId = (int) ($this->mapOf('columns')[$key] ?? 0);

            if ($columnId <= 0) {
                continue;
            }

            $this->attempt('columns', $key, function () use ($writer, $appId, $columnId, $column, $key): void {
                $writer->deleteColumn($appId, $columnId);
                $this->forget('columns', $key);
                $this->forget('definitions', $key);
                $this->changes[] = '删除栏目「'.$column['name'].'」';
            });
        }

        // 新增按「父在子前」建，否则子节点会因为找不到父 id 飘到根上
        foreach ($this->ordered($now) as $key => $column) {
            if (isset($before[$key]) || (int) ($this->mapOf('columns')[$key] ?? 0) > 0) {
                continue;
            }

            $parentId = $this->parentIdOf($column);

            $this->attempt('columns', $key, function () use ($writer, $appId, $column, $key, $parentId): void {
                $columnId = $writer->createColumn(
                    $appId,
                    (string) $column['node_type'],
                    mb_substr((string) $column['name'], 0, 100),
                    $parentId,
                    $key,
                );

                $this->remember('columns', $key, $columnId);
                $this->changes[] = '新增栏目「'.$column['name'].'」';
            });
        }

        // 改名与移动
        foreach ($now as $key => $column) {
            $old = $before[$key] ?? null;

            if ($old === null) {
                continue;
            }

            $columnId = (int) ($this->mapOf('columns')[$key] ?? 0);

            if ($columnId <= 0) {
                continue;
            }

            if ((string) $column['name'] !== (string) $old['name']) {
                $this->attempt('columns', $key, function () use ($writer, $appId, $columnId, $column, $old): void {
                    $writer->renameColumn($appId, $columnId, (string) $column['name']);
                    $this->changes[] = '栏目「'.$old['name'].'」改名为「'.$column['name'].'」';
                });
            }

            if (($column['parent_key'] ?? null) !== ($old['parent_key'] ?? null)) {
                $parentId = $this->parentIdOf($column);

                $this->attempt('columns', $key, function () use ($writer, $appId, $columnId, $column, $parentId): void {
                    $writer->moveColumn($appId, $columnId, $parentId);
                    $this->changes[] = '移动栏目「'.$column['name'].'」';
                });
            }
        }
    }

    // ---------- 表单定义 ----------

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $published
     */
    private function syncDefinitions(TenantWriter $writer, int $appId, array $current, array $published): void
    {
        $forms = is_array($current['forms'] ?? null) ? $current['forms'] : [];
        $old = is_array($published['forms'] ?? null) ? $published['forms'] : [];
        $columns = $this->columnsByKey($current);

        foreach ($forms as $key => $form) {
            $key = (string) $key;

            if (! isset($columns[$key]) || ! is_array($form)) {
                continue;
            }

            $existingDefinition = (int) ($this->mapOf('definitions')[$key] ?? 0);
            $columnId = (int) ($this->mapOf('columns')[$key] ?? 0);

            // 内容没变、而且已经落过库，就别再另存一版：平台每次保存都会新增一条
            // draft 记录，白存一版会把版本列表刷得没法看。
            // 但发布权限还是要查一遍：老版本导入时漏发的表单，靠这里补上
            if ($existingDefinition > 0 && $this->sameSchema($form, $old[$key] ?? null)) {
                if ($columnId > 0) {
                    $this->ensureFormPublished($writer, $appId, $columnId, $key, (string) ($columns[$key]['name'] ?? $key));
                }

                continue;
            }

            if ($columnId <= 0) {
                $this->errors[] = [
                    'step' => 'definitions',
                    'object_key' => $key,
                    'message' => '表单「'.($columns[$key]['name'] ?? $key).'」在租户库里找不到对应栏目，已跳过。',
                ];

                continue;
            }

            $this->attempt('definitions', $key, function () use ($writer, $appId, $columnId, $form, $key, $columns): void {
                $created = $writer->createDefinition(
                    $appId,
                    $columnId,
                    $this->resolveReferences($form, $appId),
                    $key,
                );

                $this->remember('definitions', $key, $created['id']);
                $this->changes[] = '更新表单「'.($columns[$key]['name'] ?? $key).'」的字段';
            });

            $this->ensureFormPublished($writer, $appId, $columnId, $key, (string) ($columns[$key]['name'] ?? $key));
        }
    }

    /**
     * 表单没有发布记录就补一条默认的（全员 · 本人数据）；已配置过的不动。
     *
     * 单独 attempt：补发失败只记一条错误，不影响定义本身已经同步成功这件事。
     */
    private function ensureFormPublished(TenantWriter $writer, int $appId, int $columnId, string $key, string $name): void
    {
        $this->attempt('definitions', $key, function () use ($writer, $appId, $columnId, $key, $name): void {
            if ($writer->publishForm($appId, $columnId, $key)) {
                $this->changes[] = '补齐表单「'.$name.'」的默认权限（全员 · 本人数据）';
            }
        });
    }

    /**
     * 两版表单的字段是不是同一份。
     *
     * 只比 formSchema 与 fieldSchema：runtimeState 里是选中项、折叠状态这类
     * 设计器的临时状态，跟着变一下不值得另存一个版本。
     *
     * @param  array<string, mixed>  $form
     */
    private function sameSchema(array $form, mixed $previous): bool
    {
        if (! is_array($previous)) {
            return false;
        }

        return json_encode([$form['formSchema'] ?? null, $form['fieldSchema'] ?? null])
            === json_encode([$previous['formSchema'] ?? null, $previous['fieldSchema'] ?? null]);
    }

    // ---------- 打印模板 ----------

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $published
     */
    private function syncPrints(TenantWriter $writer, int $appId, array $current, array $published): void
    {
        $now = $this->byColumnKey($current['print_templates'] ?? null);
        $before = $this->byColumnKey($published['print_templates'] ?? null);

        foreach ($now as $columnKey => $template) {
            $name = (string) ($template['name'] ?? '');
            $data = is_array($template['data'] ?? null) ? $template['data'] : [];

            if ($name === '' || $data === []) {
                continue;
            }

            if (isset($before[$columnKey]) && json_encode($before[$columnKey]) === json_encode($template)) {
                continue;
            }

            // 地址簿里打印模板是按名字存的（导入时就这么定的），改了名要按旧名字找
            $oldName = (string) ($before[$columnKey]['name'] ?? $name);
            $templateId = (int) ($this->mapOf('prints')[$oldName] ?? $this->mapOf('prints')[$name] ?? 0);
            $columnId = (int) ($this->mapOf('columns')[$columnKey] ?? 0);

            if ($columnId <= 0) {
                continue;
            }

            $this->attempt('prints', $name, function () use ($writer, $appId, $columnId, $templateId, $name, $oldName, $data, $template): void {
                if ($templateId > 0) {
                    $writer->updatePrintTemplate($appId, $templateId, $name, $data);

                    if ($oldName !== $name) {
                        $this->forget('prints', $oldName);
                    }

                    $this->remember('prints', $name, $templateId);
                } else {
                    $this->remember('prints', $name, $writer->createPrintTemplate($appId, $columnId, $name, $data));
                }

                $this->changes[] = '更新「'.($template['form_name'] ?? '').'」的打印模板';
            });
        }

        foreach ($before as $columnKey => $template) {
            if (isset($now[$columnKey])) {
                continue;
            }

            $name = (string) ($template['name'] ?? '');
            $templateId = (int) ($this->mapOf('prints')[$name] ?? 0);

            if ($templateId <= 0) {
                continue;
            }

            $this->attempt('prints', $name, function () use ($writer, $appId, $templateId, $name): void {
                $writer->deletePrintTemplate($appId, $templateId);
                $this->forget('prints', $name);
                $this->changes[] = "删除打印模板「{$name}」";
            });
        }
    }

    // ---------- 审批流 ----------

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $published
     */
    private function syncFlows(TenantWriter $writer, int $appId, array $current, array $published): void
    {
        $now = $this->byColumnKey($current['approval_flows'] ?? null);
        $before = $this->byColumnKey($published['approval_flows'] ?? null);

        foreach ($now as $columnKey => $entry) {
            $flow = is_array($entry['flow'] ?? null) ? $entry['flow'] : null;

            if ($flow === null || ($flow['nodes'] ?? []) === []) {
                continue;
            }

            $wasSame = isset($before[$columnKey])
                && json_encode($before[$columnKey]['flow'] ?? null) === json_encode($flow);

            $existing = $this->mapOf('flows')[$columnKey] ?? null;
            $existingId = (int) (is_array($existing) ? ($existing['id'] ?? 0) : $existing);

            if ($wasSame && $existingId > 0) {
                continue;
            }

            $columnId = (int) ($this->mapOf('columns')[$columnKey] ?? 0);

            if ($columnId <= 0) {
                continue;
            }

            $this->attempt('flows', $columnKey, function () use ($writer, $appId, $columnId, $columnKey, $flow, $entry, $existingId): void {
                // 已经有启用版本：开新版本写进去再启用，不去改正在跑的那一版
                $flowId = $existingId > 0
                    ? $writer->createApprovalFlowVersion($appId, $columnId, $columnKey)
                    : $writer->createApprovalFlow($appId, $columnId, $flow, $columnKey);

                if ($existingId > 0) {
                    $writer->saveApprovalFlow($appId, $columnId, $flowId, $flow, $columnKey);
                }

                $writer->enableApprovalFlow($appId, $flowId, $columnKey);
                $this->remember('flows', $columnKey, ['id' => $flowId, 'enabled' => true]);
                $this->changes[] = '更新「'.($entry['form_name'] ?? '').'」的审批流';
            });
        }

        // 审批流被删掉（表单从流程表单改回普通表单）：平台不允许删 active 版本，
        // 这里如实记一条提示让用户自己去停用，不假装同步干净了
        foreach ($before as $columnKey => $entry) {
            if (isset($now[$columnKey])) {
                continue;
            }

            $existing = $this->mapOf('flows')[$columnKey] ?? null;

            if ((int) (is_array($existing) ? ($existing['id'] ?? 0) : $existing) > 0) {
                $this->errors[] = [
                    'step' => 'flows',
                    'object_key' => $columnKey,
                    'message' => '「'.($entry['form_name'] ?? $columnKey).'」的审批流已从蓝图移除，但平台不允许删除启用中的审批流版本，请手工停用。',
                ];
            }
        }
    }

    // ---------- 数据工厂 ----------

    /**
     * 数据流的差异同步。
     *
     * 比审批流简单：数据流没有版本概念，flows/save 带上 flow_id 就是整图替换，
     * 替换完再发布一次，输出表跟着重算。删掉的那条直接删，连物理表一起清掉 ——
     * 留着一张不再刷新的旧表比没有更害人。
     *
     * 按版式 code 对齐而不是栏目：同一张表单上可以挂好几张报表。
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $published
     */
    private function syncDataFlows(TenantWriter $writer, int $appId, array $current, array $published): void
    {
        $now = $this->byPatternCode($current['data_flows'] ?? null);
        $before = $this->byPatternCode($published['data_flows'] ?? null);
        $dataFactoryAppId = (int) config('atomic.data_factory_app_id', 1);

        $binder = new DataFlowBinder(
            $writer,
            $dataFactoryAppId,
            $appId,
            array_map('intval', $this->mapOf('columns')),
            DataFlowBinder::fieldCodesOf(array_values($now)),
        );

        foreach ($now as $patternCode => $flow) {
            $name = (string) ($flow['name'] ?? '');
            $existing = $this->mapOf('data_flows')[$patternCode] ?? null;
            $flowId = (int) (is_array($existing) ? ($existing['id'] ?? 0) : $existing);

            if ($name === '' || ($flow['data']['nodes'] ?? []) === []) {
                continue;
            }

            if ($flowId > 0 && json_encode($before[$patternCode] ?? null) === json_encode($flow)) {
                continue;
            }

            if ((int) ($this->mapOf('columns')[(string) ($flow['__columnKey'] ?? '')] ?? 0) <= 0) {
                continue;
            }

            $this->attempt('data_flows', $patternCode, function () use (
                $writer,
                $binder,
                $dataFactoryAppId,
                $patternCode,
                $flow,
                $name,
                $flowId,
            ): void {
                $saved = $writer->saveDataFlow(
                    $dataFactoryAppId,
                    $name,
                    $binder->bind($flow),
                    DataFlowBinder::edgesOf($flow),
                    $flowId > 0 ? $flowId : null,
                    $patternCode,
                );

                $writer->publishDataFlow($dataFactoryAppId, $saved, $patternCode);
                $this->remember('data_flows', $patternCode, ['id' => $saved, 'published' => true]);
                $this->changes[] = ($flowId > 0 ? '更新' : '新增').'数据工厂报表「'.$name.'」';

                $preset = (string) ($flow['schedule'] ?? '');

                if ($preset !== '') {
                    $writer->scheduleDataFlow($dataFactoryAppId, $saved, $preset, $patternCode);
                }
            });
        }

        foreach ($before as $patternCode => $flow) {
            if (isset($now[$patternCode])) {
                continue;
            }

            $existing = $this->mapOf('data_flows')[$patternCode] ?? null;
            $flowId = (int) (is_array($existing) ? ($existing['id'] ?? 0) : $existing);

            if ($flowId <= 0) {
                continue;
            }

            $this->attempt('data_flows', $patternCode, function () use ($writer, $dataFactoryAppId, $flowId, $patternCode, $flow): void {
                $writer->deleteDataFlow($dataFactoryAppId, $flowId);
                $this->forget('data_flows', $patternCode);
                $this->changes[] = '删除数据工厂报表「'.($flow['name'] ?? $patternCode).'」';
            });
        }
    }

    // ---------- 仪表盘 / 聚合页 ----------

    /**
     * 页面定义和表单定义一样：改了就另存一版，平台没有原地改的接口。
     *
     * 删除不用管 —— 页面栏目跟着 syncColumns 一起删，定义留在库里也没有入口
     * 能读到它。反过来新增的页面栏目此时已经建好了，这里只补定义。
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $published
     */
    private function syncPages(TenantWriter $writer, int $appId, array $current, array $published): void
    {
        $now = $this->pagesByKey($current);
        $before = $this->pagesByKey($published);

        if ($now === []) {
            return;
        }

        $columnIds = array_map('intval', $this->mapOf('columns'));
        $columnNames = [];

        foreach ($this->columnsByKey($current) as $key => $column) {
            $columnNames[$key] = (string) $column['name'];
        }

        $schemas = new PageSchemaBuilder;

        foreach ($now as $columnKey => $page) {
            $columnId = (int) ($columnIds[$columnKey] ?? 0);
            $name = (string) ($page['name'] ?? '');

            if ($columnId <= 0 || $name === '') {
                continue;
            }

            // 已经存过一版而且内容没变：不另存，否则每次同步都多一个版本号
            if ((int) ($this->mapOf('pages')[$columnKey] ?? 0) > 0
                && json_encode($before[$columnKey] ?? null) === json_encode($page)) {
                continue;
            }

            $isDashboard = (string) ($page['page_type'] ?? '') === 'dashboard';

            $schema = $isDashboard
                ? $schemas->dashboard(
                    $columnId,
                    $name,
                    is_array($page['widgets'] ?? null) ? $page['widgets'] : [],
                    $columnIds,
                    $columnNames,
                    $page,
                    PageSchemaBuilder::fieldTypes($current),
                )
                : $this->aggregateSchema($schemas, $page, $name);

            if ($schema === null) {
                continue;
            }

            $this->attempt('pages', $columnKey, function () use (
                $writer,
                $appId,
                $columnId,
                $columnKey,
                $schema,
                $name,
                $isDashboard,
            ): void {
                $definitionId = $isDashboard
                    ? $writer->createDashboardDefinition($appId, $columnId, $schema, $name)
                    : $writer->createAggregateDefinition($appId, $columnId, $schema, $name);

                // 新版本存成草稿后运行态仍指着旧版，要把发布记录挪到新的 definition_id 上；
                // 从未发布过的（旧版导入漏发的）也顺手补上
                $writer->publishPage($appId, $columnId, $definitionId, $name);

                $existed = (int) ($this->mapOf('pages')[$columnKey] ?? 0) > 0;
                $this->remember('pages', $columnKey, $definitionId);
                $this->changes[] = ($existed ? '更新' : '新增')
                    .($isDashboard ? '仪表盘「' : '报表页「').$name.'」';
            });
        }
    }

    /**
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>|null 对应的报表还没建出来时返回 null
     */
    private function aggregateSchema(PageSchemaBuilder $schemas, array $page, string $name): ?array
    {
        $flow = $this->mapOf('data_flows')[(string) ($page['pattern_code'] ?? '')] ?? null;
        $flowId = (int) (is_array($flow) ? ($flow['id'] ?? 0) : $flow);

        return $flowId > 0 ? $schemas->aggregate($name, $page, $flowId) : null;
    }

    /**
     * 两类页面按栏目 key 合成一张表。
     *
     * @param  array<string, mixed>  $blueprint
     * @return array<string, array<string, mixed>>
     */
    private function pagesByKey(array $blueprint): array
    {
        $map = [];

        foreach ([['dashboards', 'dashboard'], ['aggregate_pages', 'aggregate']] as [$listKey, $pageType]) {
            foreach (is_array($blueprint[$listKey] ?? null) ? $blueprint[$listKey] : [] as $page) {
                $key = is_array($page) ? (string) ($page['__columnKey'] ?? '') : '';

                if ($key !== '') {
                    $map[$key] = $page + ['page_type' => $pageType];
                }
            }
        }

        return $map;
    }

    // ---------- 引用回填 ----------

    /**
     * 与导入一致：把 __targetFormKey 换成真实的 system_id / column_id。
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function resolveReferences(array $schema, int $appId): array
    {
        $fields = is_array($schema['fieldSchema'] ?? null) ? $schema['fieldSchema'] : [];

        foreach ($fields as $index => $field) {
            if (! is_array($field) || ($field['type'] ?? '') !== 'select_data') {
                continue;
            }

            $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
            $targetKey = (string) ($settings['__targetFormKey'] ?? '');
            unset($settings['__targetFormKey']);

            $targetColumnId = (int) ($this->mapOf('columns')[$targetKey] ?? 0);

            if ($targetColumnId > 0) {
                $settings['sourceSystemId'] = $appId;
                $settings['sourceColumnId'] = $targetColumnId;

                $targetDefinitionId = (int) ($this->mapOf('definitions')[$targetKey] ?? 0);

                if ($targetDefinitionId > 0) {
                    $settings['sourceDefinitionId'] = $targetDefinitionId;
                }
            }

            $fields[$index]['specialSettings'] = $settings;
        }

        $schema['fieldSchema'] = array_values($fields);

        return $schema;
    }

    // ---------- 工具 ----------

    /**
     * @param  array<string, mixed>  $blueprint
     * @return array<string, array<string, mixed>>
     */
    private function columnsByKey(array $blueprint): array
    {
        $map = [];

        foreach (is_array($blueprint['columns'] ?? null) ? $blueprint['columns'] : [] as $column) {
            $key = is_array($column) ? (string) ($column['key'] ?? '') : '';

            if ($key === '') {
                continue;
            }

            $map[$key] = [
                'key' => $key,
                'name' => (string) ($column['name'] ?? $key),
                'node_type' => (string) ($column['node_type'] ?? 'form'),
                'parent_key' => is_string($column['parent_key'] ?? null) && $column['parent_key'] !== ''
                    ? (string) $column['parent_key']
                    : null,
            ];
        }

        return $map;
    }

    /**
     * 父在子前。
     *
     * @param  array<string, array<string, mixed>>  $columns
     * @return array<string, array<string, mixed>>
     */
    private function ordered(array $columns): array
    {
        $tops = [];
        $children = [];

        foreach ($columns as $key => $column) {
            if ($column['parent_key'] === null) {
                $tops[$key] = $column;
            } else {
                $children[$key] = $column;
            }
        }

        return $tops + $children;
    }

    /** @param array<string, mixed> $column */
    private function parentIdOf(array $column): ?int
    {
        $parentKey = $column['parent_key'] ?? null;

        if (! is_string($parentKey) || $parentKey === '') {
            return null;
        }

        $parentId = (int) ($this->mapOf('columns')[$parentKey] ?? 0);

        return $parentId > 0 ? $parentId : null;
    }

    /**
     * 数据流按版式 code 索引 —— 同一张表单上可以挂好几张报表，用栏目当键会互相盖掉。
     *
     * @return array<string, array<string, mixed>>
     */
    private function byPatternCode(mixed $items): array
    {
        $map = [];

        foreach (is_array($items) ? $items : [] as $item) {
            $code = is_array($item) ? (string) ($item['pattern_code'] ?? '') : '';

            if ($code !== '') {
                $map[$code] = $item;
            }
        }

        return $map;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function byColumnKey(mixed $items): array
    {
        $map = [];

        foreach (is_array($items) ? $items : [] as $item) {
            $key = is_array($item) ? (string) ($item['__columnKey'] ?? '') : '';

            // 同一栏目多份（打印模板可以有正本副本）只同步第一份，其余留给人工
            if ($key !== '' && ! isset($map[$key])) {
                $map[$key] = $item;
            }
        }

        return $map;
    }

    /**
     * 单个对象失败不中断整趟：同步是「尽力把差异推下去」，
     * 一张表单存不进去不该让后面九张也停在原地。
     */
    private function attempt(string $step, string $objectKey, callable $work): void
    {
        try {
            $work();
        } catch (ImportFailure $e) {
            $this->errors[] = $e->toArray();
        }
    }

    /** @return array<string, mixed> */
    private function mapOf(string $kind): array
    {
        return is_array($this->idMap[$kind] ?? null) ? $this->idMap[$kind] : [];
    }

    private function remember(string $kind, string $key, mixed $value): void
    {
        $map = $this->mapOf($kind);
        $map[$key] = $value;
        $this->idMap[$kind] = $map;
    }

    private function forget(string $kind, string $key): void
    {
        $map = $this->mapOf($kind);
        unset($map[$key]);
        $this->idMap[$kind] = $map;
    }
}
