<?php

namespace App\Publish\Sync;

use App\Models\AiGenSyncStep;
use App\Publish\DataFlowBinder;
use App\Publish\ImportFailure;
use App\Publish\PageSchemaBuilder;
use App\Publish\TenantWriter;

/**
 * 原子同步第 ③ 步：执行一步（契约 43 · 7.2 ③）。
 *
 * 写平台的调用和老逻辑（{@see \App\Publish\BlueprintSyncer} 的 syncXxx）完全一样，区别只在：
 *   - 每一步先由调用方写日志行，这里写到一半拿到平台 id 就先记上（touch），失败时退回也知道撤哪个；
 *   - 做完返回「怎么撤回」（inverse）和地址簿变化（map patch），而不是直接改一份共享的地址簿；
 *   - 失败直接抛，不吞：原子模式下一步失败就停下这一段。
 */
class SyncExecutor
{
    private ?DataFlowBinder $binder = null;

    /** @var array<string, mixed> */
    private array $map;

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $published
     * @param  array<string, mixed>  $map  执行到此刻的地址簿
     */
    public function __construct(
        private readonly TenantWriter $writer,
        private readonly SyncPlatform $platform,
        private readonly SyncJournal $journal,
        private readonly int $appId,
        private readonly array $current,
        private readonly array $published,
        array $map,
    ) {
        $this->map = $map;
    }

    /** @return array<string, mixed> */
    public function idMap(): array
    {
        return $this->map;
    }

    /**
     * 撤回信息里事先就能定下来的部分（旧名、旧 id），开始这一步时就写进日志。
     *
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>
     */
    public function inverseBefore(array $step): array
    {
        $key = (string) $step['object_key'];
        $columns = SyncSteps::mapOf($this->map, 'columns');

        return match ($step['kind'].'/'.$step['action']) {
            'app/rename' => ['op' => 'rename_app', 'name' => (string) ($step['old_name'] ?? '')],
            'column/create', 'column/restore' => ['op' => 'delete_column'],
            'column/rename' => ['op' => 'rename_column', 'column_id' => (int) ($columns[$key] ?? 0), 'name' => (string) ($step['old_name'] ?? '')],
            'column/move' => ['op' => 'move_column', 'column_id' => (int) ($columns[$key] ?? 0), 'parent_key' => $step['old_parent_key'] ?? null],
            'column/delete' => ['op' => 'restore_column', 'column_id' => (int) ($columns[$key] ?? 0)],
            'definition/save_version' => ($step['fresh'] ?? false) || ! ($step['had_previous'] ?? false)
                ? ['op' => 'none']
                : ['op' => 'revert_definition', 'column_id' => (int) ($columns[$key] ?? 0), 'blueprint' => 'published'],
            'definition/publish' => ['op' => 'none'],
            'print/create' => ['op' => 'delete_print', 'name' => (string) ($step['name'] ?? '')],
            'print/update' => ['op' => 'restore_print', 'template_id' => (int) ($step['template_id'] ?? 0), 'old_name' => (string) ($step['old_name'] ?? ''), 'column_key' => $key],
            'print/delete' => ['op' => 'recreate_print', 'template_id' => (int) ($step['template_id'] ?? 0), 'name' => (string) ($step['name'] ?? ''), 'column_key' => $key],
            'flow/create' => ($step['fresh'] ?? false) ? ['op' => 'none'] : ['op' => 'delete_flow'],
            'flow/enable' => ['op' => 'enable_flow', 'old_flow_id' => SyncSteps::idOf(SyncSteps::mapOf($this->map, 'flows')[$key] ?? null)],
            'data_flow/create' => ['op' => 'delete_data_flow'],
            'data_flow/replace' => ['op' => 'replace_data_flow', 'flow_id' => (int) ($step['flow_id'] ?? 0)],
            'data_flow/delete' => ['op' => 'recreate_data_flow', 'flow_id' => (int) ($step['flow_id'] ?? 0)],
            'page/save_version' => ['op' => 'republish_page', 'column_id' => (int) ($columns[$key] ?? 0), 'definition_id' => (int) ($step['definition_id'] ?? 0)],
            'page/create' => ['op' => 'none'],
            // R2 单据生成规则
            'doc_rule/create' => ['op' => 'delete_doc_rule'],
            'doc_rule/update' => ['op' => 'restore_doc_rule', 'rule_id' => (int) ($step['rule_id'] ?? 0)],
            'doc_rule/delete' => ['op' => 'recreate_doc_rule', 'rule_id' => (int) ($step['rule_id'] ?? 0)],
            default => ['op' => 'none'],
        };
    }

    /**
     * 执行一步。
     *
     * @param  array<string, mixed>  $step
     * @return array{platform_id: int|string|null, inverse: array<string, mixed>, patch: array{set?: array, unset?: array}, change: string|null}
     *
     * @throws ImportFailure
     */
    public function run(array $step, AiGenSyncStep $row): array
    {
        $key = (string) $step['object_key'];
        $result = match ($step['kind']) {
            'app' => $this->app($step),
            'column' => $this->column($step, $key),
            'definition' => $this->definition($step, $key, $row),
            'print' => $this->print($step, $key, $row),
            'flow' => $this->flow($step, $key, $row),
            'data_flow' => $this->dataFlow($step, $key, $row),
            'page' => $this->page($step, $key, $row),
            'doc_rule' => DocRuleSync::run(
                new \App\Publish\DocgenClient($this->writer->companyId(), $this->writer->operatorId()),
                $step, $this->current, $this->appId, $this->map,
                fn (int $id) => $this->journal->touch($row, $id),
            ),
            default => throw new ImportFailure((string) $step['kind'], $key, '不认识的同步步骤'),
        };

        $result += ['platform_id' => null, 'inverse' => [], 'patch' => [], 'change' => null];
        $this->map = SyncJournal::applyPatch($this->map, $result['patch']);

        return $result;
    }

    // ---------- 各类对象 ----------

    /** @param array<string, mixed> $step */
    private function app(array $step): array
    {
        $this->writer->renameApp($this->appId, (string) $step['name']);

        return ['change' => '系统改名为「'.$step['name'].'」'];
    }

    /** @param array<string, mixed> $step */
    private function column(array $step, string $key): array
    {
        $columnId = (int) (SyncSteps::mapOf($this->map, 'columns')[$key] ?? 0);
        $column = SyncSteps::columnsByKey($this->current)[$key] ?? null;

        switch ($step['action']) {
            case 'create':
                $id = $this->writer->createColumn(
                    $this->appId,
                    (string) $column['node_type'],
                    mb_substr((string) $column['name'], 0, 100),
                    $this->parentIdOf($column['parent_key'] ?? null),
                    $key,
                );

                return [
                    'platform_id' => $id,
                    'inverse' => ['new_id' => $id],
                    'patch' => ['set' => [['columns', $key, $id]]],
                    'change' => '新增栏目「'.$column['name'].'」',
                ];

            case 'restore':
                // 同一个 key 以前建过又删了：平台按 client_node_id 唯一，删了的也占着，再建会撞，所以恢复它再改成现在的样子
                $id = (int) (SyncSteps::mapOf($this->map, SyncSteps::TRASHED)[$key] ?? 0);
                $this->platform->restoreColumn($this->appId, $id);
                $this->writer->renameColumn($this->appId, $id, mb_substr((string) $column['name'], 0, 100));
                $this->writer->moveColumn($this->appId, $id, $this->parentIdOf($column['parent_key'] ?? null));

                return [
                    'platform_id' => $id,
                    'inverse' => ['new_id' => $id],
                    'patch' => ['set' => [['columns', $key, $id]], 'unset' => [[SyncSteps::TRASHED, $key]]],
                    'change' => '新增栏目「'.$column['name'].'」',
                ];

            case 'rename':
                $this->writer->renameColumn($this->appId, $columnId, (string) $step['name']);

                return ['platform_id' => $columnId, 'change' => '栏目「'.$step['old_name'].'」改名为「'.$step['name'].'」'];

            case 'move':
                $this->writer->moveColumn($this->appId, $columnId, $this->parentIdOf($step['parent_key'] ?? null));

                return ['platform_id' => $columnId, 'change' => '移动栏目「'.$step['label'].'」'];

            case 'delete':
                try {
                    $this->writer->deleteColumn($this->appId, $columnId);
                } catch (ImportFailure $e) {
                    // 重试时上一次可能已经删掉了
                    if ($e->httpStatus !== 404) {
                        throw $e;
                    }
                }

                return [
                    'platform_id' => $columnId,
                    'patch' => [
                        'unset' => [['columns', $key], ['definitions', $key], ['pages', $key]],
                        'set' => [[SyncSteps::TRASHED, $key, $columnId]],
                    ],
                    'change' => '删除栏目「'.$step['label'].'」',
                ];
        }

        throw new ImportFailure('columns', $key, '不认识的栏目操作');
    }

    /** @param array<string, mixed> $step */
    private function definition(array $step, string $key, AiGenSyncStep $row): array
    {
        $columnId = (int) (SyncSteps::mapOf($this->map, 'columns')[$key] ?? 0);
        $name = (string) $step['label'];

        if ($step['action'] === 'publish') {
            $wrote = $this->writer->publishForm($this->appId, $columnId, $key);

            return ['change' => $wrote ? '补齐表单「'.$name.'」的默认权限（全员 · 本人数据）' : null, 'inverse' => ['published_default' => $wrote]];
        }

        $form = is_array($this->current['forms'][$key] ?? null) ? $this->current['forms'][$key] : [];
        $created = $this->writer->createDefinition($this->appId, $columnId, SyncSteps::resolveReferences($form, $this->appId, $this->map), $key);
        $this->journal->touch($row, $created['id']);

        // 发布权限：已配置过的不动，从没发布过的补默认值（老逻辑同款）
        $wrote = $this->writer->publishForm($this->appId, $columnId, $key);

        return [
            'platform_id' => $created['id'],
            'inverse' => ['new_id' => $created['id'], 'published_default' => $wrote],
            'patch' => ['set' => [['definitions', $key, $created['id']]]],
            'change' => '更新表单「'.$name.'」的字段',
        ];
    }

    /** @param array<string, mixed> $step */
    private function print(array $step, string $key, AiGenSyncStep $row): array
    {
        $name = (string) ($step['name'] ?? '');
        $label = (string) $step['label'];

        if ($step['action'] === 'delete') {
            try {
                $this->writer->deletePrintTemplate($this->appId, (int) $step['template_id']);
            } catch (ImportFailure $e) {
                if ($e->httpStatus !== 404) {
                    throw $e;
                }
            }

            return [
                'platform_id' => (int) $step['template_id'],
                'patch' => ['unset' => [['prints', $name]]],
                'change' => '删除打印模板「'.$name.'」',
            ];
        }

        $template = SyncSteps::byColumnKey($this->current['print_templates'] ?? null)[$key] ?? [];
        $data = is_array($template['data'] ?? null) ? $template['data'] : [];

        if ($step['action'] === 'update') {
            $templateId = (int) $step['template_id'];
            $this->writer->updatePrintTemplate($this->appId, $templateId, $name, $data);
            $unset = (string) $step['old_name'] !== $name ? [['prints', (string) $step['old_name']]] : [];

            return [
                'platform_id' => $templateId,
                'patch' => ['unset' => $unset, 'set' => [['prints', $name, $templateId]]],
                'change' => '更新「'.$label.'」的打印模板',
            ];
        }

        $columnId = (int) (SyncSteps::mapOf($this->map, 'columns')[$key] ?? 0);
        $id = $this->writer->createPrintTemplate($this->appId, $columnId, $name, $data);

        return [
            'platform_id' => $id,
            'inverse' => ['new_id' => $id],
            'patch' => ['set' => [['prints', $name, $id]]],
            'change' => '更新「'.$label.'」的打印模板',
        ];
    }

    /** @param array<string, mixed> $step */
    private function flow(array $step, string $key, AiGenSyncStep $row): array
    {
        $entry = SyncSteps::byColumnKey($this->current['approval_flows'] ?? null)[$key] ?? [];
        $flow = is_array($entry['flow'] ?? null) ? $entry['flow'] : ['nodes' => []];
        $columnId = (int) (SyncSteps::mapOf($this->map, 'columns')[$key] ?? 0);

        if ($step['action'] === 'enable') {
            // 已经有启用版本：开新版本写进去再启用，旧版降为历史，在途的单子不受影响
            $flowId = $this->writer->createApprovalFlowVersion($this->appId, $columnId, $key);
            $this->journal->touch($row, $flowId);
            $this->writer->saveApprovalFlow($this->appId, $columnId, $flowId, $flow, $key);
        } else {
            $flowId = $this->writer->createApprovalFlow($this->appId, $columnId, $flow, $key);
            $this->journal->touch($row, $flowId);
        }

        $this->writer->enableApprovalFlow($this->appId, $flowId, $key);

        return [
            'platform_id' => $flowId,
            'inverse' => ['new_id' => $flowId],
            'patch' => ['set' => [['flows', $key, ['id' => $flowId, 'enabled' => true]]]],
            'change' => '更新「'.($entry['form_name'] ?? '').'」的审批流',
        ];
    }

    /** @param array<string, mixed> $step */
    private function dataFlow(array $step, string $key, AiGenSyncStep $row): array
    {
        $dataFactoryAppId = (int) config('atomic.data_factory_app_id', 1);

        if ($step['action'] === 'delete') {
            try {
                $this->writer->deleteDataFlow($dataFactoryAppId, (int) $step['flow_id']);
            } catch (ImportFailure $e) {
                if ($e->httpStatus !== 404) {
                    throw $e;
                }
            }

            return [
                'platform_id' => (int) $step['flow_id'],
                'patch' => ['unset' => [['data_flows', $key]]],
                'change' => '删除数据工厂报表「'.$step['label'].'」',
            ];
        }

        $flow = SyncSteps::byPatternCode($this->current['data_flows'] ?? null)[$key] ?? [];
        $flowId = $step['action'] === 'replace' ? (int) $step['flow_id'] : 0;
        $name = (string) ($flow['name'] ?? $key);

        $this->binder ??= new DataFlowBinder(
            $this->writer,
            $dataFactoryAppId,
            $this->appId,
            array_map('intval', SyncSteps::mapOf($this->map, 'columns')),
            DataFlowBinder::fieldCodesOf(array_values(SyncSteps::byPatternCode($this->current['data_flows'] ?? null))),
        );

        $saved = $this->writer->saveDataFlow(
            $dataFactoryAppId,
            $name,
            $this->binder->bind($flow),
            DataFlowBinder::edgesOf($flow),
            $flowId > 0 ? $flowId : null,
            $key,
        );
        $this->journal->touch($row, $saved);

        $this->writer->publishDataFlow($dataFactoryAppId, $saved, $key);

        $preset = (string) ($flow['schedule'] ?? '');
        if ($preset !== '') {
            $this->writer->scheduleDataFlow($dataFactoryAppId, $saved, $preset, $key);
        }

        return [
            'platform_id' => $saved,
            'inverse' => ['new_id' => $saved],
            'patch' => ['set' => [['data_flows', $key, ['id' => $saved, 'published' => true]]]],
            'change' => ($flowId > 0 ? '更新' : '新增').'数据工厂报表「'.$name.'」',
        ];
    }

    /** @param array<string, mixed> $step */
    private function page(array $step, string $key, AiGenSyncStep $row): array
    {
        $page = SyncSteps::pagesByKey($this->current)[$key] ?? [];
        $columnIds = array_map('intval', SyncSteps::mapOf($this->map, 'columns'));
        $columnId = (int) ($columnIds[$key] ?? 0);
        $name = (string) ($page['name'] ?? $key);
        $isDashboard = (string) ($page['page_type'] ?? '') === 'dashboard';
        $schemas = new PageSchemaBuilder;

        if ($isDashboard) {
            $names = [];
            foreach (SyncSteps::columnsByKey($this->current) as $columnKey => $column) {
                $names[$columnKey] = (string) $column['name'];
            }

            $schema = $schemas->dashboard($columnId, $name, is_array($page['widgets'] ?? null) ? $page['widgets'] : [], $columnIds, $names, $page, PageSchemaBuilder::fieldTypes($this->current));
        } else {
            $flowId = SyncSteps::idOf(SyncSteps::mapOf($this->map, 'data_flows')[(string) ($page['pattern_code'] ?? '')] ?? null);

            if ($flowId <= 0) {
                throw new ImportFailure('pages', $key, '报表页「'.$name.'」的数据来源报表还没建好。');
            }

            $schema = $schemas->aggregate($name, $page, $flowId);
        }

        $definitionId = $isDashboard
            ? $this->writer->createDashboardDefinition($this->appId, $columnId, $schema, $name)
            : $this->writer->createAggregateDefinition($this->appId, $columnId, $schema, $name);
        $this->journal->touch($row, $definitionId);

        // 新版本存成草稿后运行态仍指着旧版，要把发布记录挪到新的 definition_id 上
        $this->writer->publishPage($this->appId, $columnId, $definitionId, $name);

        return [
            'platform_id' => $definitionId,
            'inverse' => ['new_id' => $definitionId],
            'patch' => ['set' => [['pages', $key, $definitionId]]],
            'change' => ($step['action'] === 'save_version' ? '更新' : '新增').($isDashboard ? '仪表盘「' : '报表页「').$name.'」',
        ];
    }

    private function parentIdOf(mixed $parentKey): ?int
    {
        if (! is_string($parentKey) || $parentKey === '') {
            return null;
        }

        $parentId = (int) (SyncSteps::mapOf($this->map, 'columns')[$parentKey] ?? 0);

        return $parentId > 0 ? $parentId : null;
    }
}
