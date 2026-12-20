<?php

namespace App\Publish\Sync;

use App\Models\AiGenSyncStep;
use App\Publish\DataFlowBinder;
use App\Publish\ImportFailure;
use App\Publish\TenantWriter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 原子同步第 ⑤ 步：退回（契约 43 · 7.2 ⑤）。按日志倒序，对做过的步骤做反操作：
 *
 *   建的栏目 / 打印 / 报表 → 删掉（栏目是标记删除，地址簿里记进 columns_trashed，同 key 再建时恢复它）
 *   另存的新版表单定义   → 用上次落库蓝图里的旧定义再存一版（平台语义是「另存新版本」，等于切回旧版）
 *   审批流新版本         → 重新启用旧版本 id；平台不许时新建一版写入旧内容再启用
 *   打印模板原地更新     → 用旧内容再更新一次
 *   报表整图替换         → 用旧图再替换并发布
 *   页面另存             → 发布记录挪回旧版定义
 *   改名 / 移动           → 改回去
 *   删掉的栏目           → 恢复（平台标记删除，数据还在）；删掉的打印模板 / 报表 → 按旧内容重建
 *
 * 一步退不回就停下（后面的步骤可能依赖它），交给调用方标「同步没完成」；重试时从停下的地方接着退。
 * 每一步退回前后都记日志，可重复执行。
 */
class SyncRollback
{
    /** @var array<string, mixed> 退回过程中地址簿的样子（同步前 + 已做步骤 + 已退回步骤） */
    private array $map = [];

    private ?DataFlowBinder $binder = null;

    /** @var array<int, array<string, mixed>> */
    private array $errors = [];

    /**
     * @param  array<string, mixed>  $published  上次落库的蓝图（旧内容都从这里取）
     * @param  array<string, mixed>  $before  同步前的地址簿
     * @return bool true = 全部退回
     */
    public function run(
        SyncJournal $journal,
        TenantWriter $writer,
        SyncPlatform $platform,
        int $appId,
        array $published,
        array $before,
    ): bool {
        $journal->reach(SyncSteps::ROLLBACK);
        $this->errors = [];
        $this->binder = null;

        $rows = $journal->rows();
        $this->map = $journal->replay($before, $rows);

        $pending = $rows
            ->filter(fn (AiGenSyncStep $row): bool => $row->phase !== SyncSteps::ROLLBACK && $this->needsUndo($row))
            ->sortByDesc('seq');

        foreach ($pending as $row) {
            $inverse = is_array($row->inverse_json) ? $row->inverse_json : [];
            $op = (string) ($inverse['op'] ?? 'none');

            $comp = $journal->startCompensation($row, $op);

            try {
                [$extraPatch, $platformId] = $this->undo($op, $row, $inverse, $writer, $platform, $appId, $published, $before);
                $patch = $this->restorePatch(is_array($inverse['map'] ?? null) ? $inverse['map'] : [], $before);
                $patch = self::mergePatch($patch, $extraPatch);
                $this->map = SyncJournal::applyPatch($this->map, $patch);
                $journal->compensated($row, $comp, $patch, $platformId);
            } catch (Throwable $e) {
                $journal->compensateFailed($row, $comp, $e);
                $this->errors[] = SyncJournal::errorOf($e, (string) $row->kind, (string) $row->object_key);
                Log::warning('ai.sync.rollback_failed', [
                    'run_id' => $journal->runId,
                    'seq' => $row->seq,
                    'kind' => $row->kind,
                    'op' => $op,
                    'error' => mb_substr($e->getMessage(), 0, 300),
                ]);

                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> 退回后的地址簿 */
    public function idMap(): array
    {
        return $this->map;
    }

    /** @return array<int, array<string, mixed>> */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * 要不要退：做完了的、上次退失败的、或者写到一半（已经拿到平台 id）就失败 / 中断的。
     */
    private function needsUndo(AiGenSyncStep $row): bool
    {
        return match ($row->status) {
            AiGenSyncStep::DONE, AiGenSyncStep::COMPENSATE_FAILED => true,
            AiGenSyncStep::FAILED, AiGenSyncStep::STARTED => (string) $row->platform_id !== '',
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $inv
     * @param  array<string, mixed>  $published
     * @param  array<string, mixed>  $before
     * @return array{0: array{set?: array, unset?: array}, 1: int|string|null}
     */
    private function undo(
        string $op,
        AiGenSyncStep $row,
        array $inv,
        TenantWriter $writer,
        SyncPlatform $platform,
        int $appId,
        array $published,
        array $before,
    ): array {
        $key = (string) $row->object_key;
        $newId = (int) ($inv['new_id'] ?? 0) ?: (int) $row->platform_id;

        switch ($op) {
            case 'none':
                // 平台上不用单独撤（如新栏目里的定义，栏目一删就没了），只把地址簿改回去
                return [[], null];

            case 'rename_app':
                $writer->renameApp($appId, (string) $inv['name']);

                return [[], null];

            case 'delete_column':
                $this->tolerate404(fn () => $writer->deleteColumn($appId, $newId));

                return [['set' => [[SyncSteps::TRASHED, $key, $newId]]], $newId];

            case 'restore_column':
                $platform->restoreColumn($appId, (int) $inv['column_id']);

                return [['unset' => [[SyncSteps::TRASHED, $key]]], (int) $inv['column_id']];

            case 'rename_column':
                $writer->renameColumn($appId, (int) $inv['column_id'], (string) $inv['name']);

                return [[], null];

            case 'move_column':
                $parentKey = $inv['parent_key'] ?? null;
                $parentId = is_string($parentKey) && $parentKey !== ''
                    ? (int) (SyncSteps::mapOf($this->map, 'columns')[$parentKey] ?? SyncSteps::mapOf($before, 'columns')[$parentKey] ?? 0)
                    : 0;
                $writer->moveColumn($appId, (int) $inv['column_id'], $parentId > 0 ? $parentId : null);

                return [[], null];

            case 'revert_definition':
                $form = $published['forms'][$key] ?? null;

                if (! is_array($form)) {
                    return [[], null];
                }

                $created = $writer->createDefinition(
                    $appId,
                    (int) $inv['column_id'],
                    SyncSteps::resolveReferences($form, $appId, $this->map),
                    $key,
                );

                return [['set' => [['definitions', $key, $created['id']]]], $created['id']];

            case 'delete_print':
                $this->tolerate404(fn () => $writer->deletePrintTemplate($appId, $newId));

                return [[], $newId];

            case 'restore_print':
                $old = SyncSteps::byColumnKey($published['print_templates'] ?? null)[(string) ($inv['column_key'] ?? $key)] ?? null;

                if (! is_array($old) || ! is_array($old['data'] ?? null)) {
                    throw new ImportFailure('prints', $key, '上次落库的蓝图里找不到这张打印模板的旧内容，没法改回去。');
                }

                $writer->updatePrintTemplate($appId, (int) $inv['template_id'], (string) $inv['old_name'], $old['data']);

                return [[], (int) $inv['template_id']];

            case 'delete_doc_rule':
            case 'restore_doc_rule':
            case 'recreate_doc_rule':
                // R2 单据生成规则（实现在 DocRuleSync，原子同步和老同步共用）
                return DocRuleSync::undo(
                    new \App\Publish\DocgenClient($writer->companyId(), $writer->operatorId()),
                    $op, $key, $newId, $inv, $published, $appId, $this->map,
                );

            case 'recreate_print':
                $old = SyncSteps::byColumnKey($published['print_templates'] ?? null)[(string) ($inv['column_key'] ?? $key)] ?? null;
                $columnId = (int) (SyncSteps::mapOf($this->map, 'columns')[(string) ($inv['column_key'] ?? $key)] ?? 0);

                if (! is_array($old) || ! is_array($old['data'] ?? null) || $columnId <= 0) {
                    throw new ImportFailure('prints', $key, '没法按旧内容重建这张打印模板（旧内容或所属单据找不到了）。');
                }

                $name = (string) $inv['name'];
                $id = $writer->createPrintTemplate($appId, $columnId, $name, $old['data']);

                return [['set' => [['prints', $name, $id]]], $id];

            case 'delete_flow':
                $writer->deleteApprovalFlow($appId, $newId);

                return [[], $newId];

            case 'enable_flow':
                return $this->restoreFlow($writer, $appId, $key, (int) $inv['old_flow_id'], $published);

            case 'delete_data_flow':
                $this->tolerate404(fn () => $writer->deleteDataFlow($this->dataFactoryAppId(), $newId));

                return [[], $newId];

            case 'replace_data_flow':
            case 'recreate_data_flow':
                $old = SyncSteps::byPatternCode($published['data_flows'] ?? null)[$key] ?? null;

                if (! is_array($old)) {
                    throw new ImportFailure('data_flows', $key, '上次落库的蓝图里找不到这张报表的旧内容，没法恢复。');
                }

                $flowId = $op === 'replace_data_flow' ? (int) $inv['flow_id'] : null;
                $saved = $this->saveDataFlow($writer, $appId, $key, $old, $published, $flowId);

                return [['set' => [['data_flows', $key, ['id' => $saved, 'published' => true]]]], $saved];

            case 'republish_page':
                $writer->publishPage($appId, (int) $inv['column_id'], (int) $inv['definition_id'], $key);

                return [[], (int) $inv['definition_id']];
        }

        throw new ImportFailure((string) $row->kind, $key, '不认识的撤回方式：'.$op);
    }

    /**
     * 审批流退回：重新启用旧版本（2026-12-17 开发服实测平台允许启用历史版本）；
     * 万一平台不许，就新建一版写入旧内容再启用 —— 在途的单子不受影响，只是版本号多一版。
     *
     * @param  array<string, mixed>  $published
     * @return array{0: array{set?: array}, 1: int}
     */
    private function restoreFlow(TenantWriter $writer, int $appId, string $key, int $oldFlowId, array $published): array
    {
        try {
            $writer->enableApprovalFlow($appId, $oldFlowId, $key);

            return [['set' => [['flows', $key, ['id' => $oldFlowId, 'enabled' => true]]]], $oldFlowId];
        } catch (ImportFailure $e) {
            $old = SyncSteps::byColumnKey($published['approval_flows'] ?? null)[$key]['flow'] ?? null;
            $columnId = (int) (SyncSteps::mapOf($this->map, 'columns')[$key] ?? 0);

            if (! is_array($old) || $columnId <= 0) {
                throw $e;
            }

            $flowId = $writer->createApprovalFlowVersion($appId, $columnId, $key);
            $writer->saveApprovalFlow($appId, $columnId, $flowId, $old, $key);
            $writer->enableApprovalFlow($appId, $flowId, $key);

            return [['set' => [['flows', $key, ['id' => $flowId, 'enabled' => true]]]], $flowId];
        }
    }

    /**
     * @param  array<string, mixed>  $flow
     * @param  array<string, mixed>  $published
     */
    private function saveDataFlow(TenantWriter $writer, int $appId, string $code, array $flow, array $published, ?int $flowId): int
    {
        $dataFactoryAppId = $this->dataFactoryAppId();

        $this->binder ??= new DataFlowBinder(
            $writer,
            $dataFactoryAppId,
            $appId,
            array_map('intval', SyncSteps::mapOf($this->map, 'columns')),
            DataFlowBinder::fieldCodesOf(array_values(SyncSteps::byPatternCode($published['data_flows'] ?? null))),
        );

        $saved = $writer->saveDataFlow(
            $dataFactoryAppId,
            (string) ($flow['name'] ?? $code),
            $this->binder->bind($flow),
            DataFlowBinder::edgesOf($flow),
            $flowId !== null && $flowId > 0 ? $flowId : null,
            $code,
        );

        $writer->publishDataFlow($dataFactoryAppId, $saved, $code);

        $preset = (string) ($flow['schedule'] ?? '');
        if ($preset !== '') {
            $writer->scheduleDataFlow($dataFactoryAppId, $saved, $preset, $code);
        }

        return $saved;
    }

    /**
     * 把一步在地址簿上改过的那些格子恢复成同步前的值。
     *
     * @param  array{set?: array, unset?: array}  $forward
     * @param  array<string, mixed>  $before
     * @return array{set: array, unset: array}
     */
    private function restorePatch(array $forward, array $before): array
    {
        $out = ['set' => [], 'unset' => []];
        $touched = [];

        foreach (['set', 'unset'] as $type) {
            foreach (is_array($forward[$type] ?? null) ? $forward[$type] : [] as $item) {
                $touched[(string) ($item[0] ?? '')."\0".(string) ($item[1] ?? '')] = [(string) ($item[0] ?? ''), (string) ($item[1] ?? '')];
            }
        }

        foreach ($touched as [$kind, $key]) {
            if ($kind === '' || $key === '') {
                continue;
            }

            $old = SyncSteps::mapOf($before, $kind);

            if (array_key_exists($key, $old)) {
                $out['set'][] = [$kind, $key, $old[$key]];
            } else {
                $out['unset'][] = [$kind, $key];
            }
        }

        return $out;
    }

    /**
     * @param  array{set?: array, unset?: array}  $a
     * @param  array{set?: array, unset?: array}  $b  后套上，覆盖 $a
     * @return array{set: array, unset: array}
     */
    private static function mergePatch(array $a, array $b): array
    {
        $bKeys = [];
        foreach (['set', 'unset'] as $type) {
            foreach ($b[$type] ?? [] as $item) {
                $bKeys[(string) $item[0]."\0".(string) $item[1]] = true;
            }
        }

        $keep = static fn (array $items): array => array_values(array_filter(
            $items,
            static fn (array $item): bool => ! isset($bKeys[(string) $item[0]."\0".(string) $item[1]]),
        ));

        return [
            'set' => array_merge($keep($a['set'] ?? []), $b['set'] ?? []),
            'unset' => array_merge($keep($a['unset'] ?? []), $b['unset'] ?? []),
        ];
    }

    /** 删一个已经不在的对象算成功：重试时上一次可能已经删掉了 */
    private function tolerate404(callable $call): void
    {
        try {
            $call();
        } catch (ImportFailure $e) {
            if ($e->httpStatus !== 404) {
                throw $e;
            }
        }
    }

    private function dataFactoryAppId(): int
    {
        return (int) config('atomic.data_factory_app_id', 1);
    }
}
