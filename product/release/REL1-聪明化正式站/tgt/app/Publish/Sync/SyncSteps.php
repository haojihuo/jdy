<?php

namespace App\Publish\Sync;

/**
 * 原子同步第 ① 步：比较「最新蓝图 / 上次落库的蓝图 / 地址簿」，排成 create → update → delete 三段（契约 43 · 7.2）。
 *
 * 比较规则和 {@see \App\Publish\BlueprintSyncer} 的老逻辑一致（什么算变了、什么跳过），只是不再边比边写：
 * 先把要做的事全部列出来，预检通过后再按段执行，出错时才知道该退回哪些。
 *
 *   create：新栏目（父在子前、分组在单据前）→ 新单据的表单定义并发布 → 新打印模板 → 新审批流 → 新报表 → 新页面
 *   update：系统改名、栏目改名 / 移动 → 改过的单据另存新版定义（含指向新单据的选择数据）→ 审批流新版本并启用
 *           → 打印模板原地更新 → 报表整图替换并发布 → 页面另存并发布 → 没变的单据补默认发布权限
 *   delete：先删用的一方，再删被用的一方：报表 → 打印模板 → 单据栏目 → 分组栏目（深的先删）
 *
 * 每一步是一个数组：phase / kind / object_key / action / label，外加执行时要用的 needs（要先有哪些平台 id）
 * 和少量标记（fresh：所属栏目是这一趟新建的，栏目一退回它就跟着没了，不用单独撤回）。
 * 这里不碰平台、不改地址簿，纯计算。
 */
class SyncSteps
{
    public const CREATE = 'create';

    public const UPDATE = 'update';

    public const DELETE = 'delete';

    public const ROLLBACK = 'rollback';

    /** 地址簿里记「这一趟或以前删掉的栏目」，同 key 再建时恢复它而不是新建（平台按 client_node_id 唯一，删了的也占着） */
    public const TRASHED = 'columns_trashed';

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $published
     * @param  array<string, mixed>  $idMap
     * @return array{steps: array<int, array<string, mixed>>, notices: array<int, string>}
     */
    public static function plan(array $current, array $published, array $idMap): array
    {
        $create = [];
        $update = [];
        $delete = [];
        $notices = [];

        $now = self::columnsByKey($current);
        $before = self::columnsByKey($published);
        $columnIds = self::mapOf($idMap, 'columns');
        $trashed = self::mapOf($idMap, self::TRASHED);

        // ---- 应用 ----
        $appName = (string) ($current['app']['name'] ?? '');
        if ($appName !== '' && $appName !== (string) ($published['app']['name'] ?? '')) {
            $update[] = self::step(self::UPDATE, 'app', 'app', 'rename', $appName, [], [
                'name' => $appName,
                'old_name' => (string) ($published['app']['name'] ?? ''),
            ]);
        }

        // ---- 栏目 ----
        $fresh = [];
        foreach (self::creationOrder($now) as $key => $column) {
            if (isset($before[$key]) || (int) ($columnIds[$key] ?? 0) > 0) {
                continue;
            }

            $fresh[$key] = true;
            $needs = $column['parent_key'] !== null ? [['columns', $column['parent_key']]] : [];
            $create[] = self::step(self::CREATE, 'column', $key, (int) ($trashed[$key] ?? 0) > 0 ? 'restore' : 'create', $column['name'], $needs);
        }

        foreach ($now as $key => $column) {
            $old = $before[$key] ?? null;

            if ($old === null) {
                continue;
            }

            if ($column['name'] !== $old['name']) {
                $update[] = self::step(self::UPDATE, 'column', $key, 'rename', $column['name'], [['columns', $key]], [
                    'name' => $column['name'],
                    'old_name' => $old['name'],
                ]);
            }

            if ($column['parent_key'] !== $old['parent_key']) {
                $needs = [['columns', $key]];
                if ($column['parent_key'] !== null) {
                    $needs[] = ['columns', $column['parent_key']];
                }
                $update[] = self::step(self::UPDATE, 'column', $key, 'move', $column['name'], $needs, [
                    'parent_key' => $column['parent_key'],
                    'old_parent_key' => $old['parent_key'],
                ]);
            }
        }

        // ---- 表单定义 ----
        $forms = is_array($current['forms'] ?? null) ? $current['forms'] : [];
        $oldForms = is_array($published['forms'] ?? null) ? $published['forms'] : [];
        $definitionIds = self::mapOf($idMap, 'definitions');
        $republish = [];

        foreach ($forms as $key => $form) {
            $key = (string) $key;

            if (! isset($now[$key]) || ! is_array($form)) {
                continue;
            }

            $name = $now[$key]['name'];

            if ((int) ($definitionIds[$key] ?? 0) > 0 && ! isset($fresh[$key]) && self::sameSchema($form, $oldForms[$key] ?? null)) {
                // 没变：不另存（平台每存一次多一个版本），只补发布权限（老版本导入漏发的靠这里补上）
                if ((int) ($columnIds[$key] ?? 0) > 0) {
                    $republish[] = self::step(self::UPDATE, 'definition', $key, 'publish', $name, [['columns', $key]]);
                }

                continue;
            }

            if (isset($fresh[$key])) {
                $create[] = self::step(self::CREATE, 'definition', $key, 'save_version', $name, [['columns', $key]], ['fresh' => true]);
            } else {
                $update[] = self::step(self::UPDATE, 'definition', $key, 'save_version', $name, [['columns', $key]], [
                    'had_previous' => is_array($oldForms[$key] ?? null),
                ]);
            }
        }

        // ---- 审批流（排在打印前面：契约 7.2 update 段的顺序） ----
        $flowsNow = self::byColumnKey($current['approval_flows'] ?? null);
        $flowsBefore = self::byColumnKey($published['approval_flows'] ?? null);
        $flowIds = self::mapOf($idMap, 'flows');
        $flowUpdates = [];

        foreach ($flowsNow as $columnKey => $entry) {
            $flow = is_array($entry['flow'] ?? null) ? $entry['flow'] : null;

            if ($flow === null || ($flow['nodes'] ?? []) === []) {
                continue;
            }

            $existingId = self::idOf($flowIds[$columnKey] ?? null);
            $wasSame = isset($flowsBefore[$columnKey])
                && json_encode($flowsBefore[$columnKey]['flow'] ?? null) === json_encode($flow);

            if ($wasSame && $existingId > 0) {
                continue;
            }

            $label = (string) ($entry['form_name'] ?? $columnKey);

            if ($existingId > 0) {
                $flowUpdates[] = self::step(self::UPDATE, 'flow', $columnKey, 'enable', $label, [['columns', $columnKey], ['flows', $columnKey]]);
            } else {
                $create[] = self::step(self::CREATE, 'flow', $columnKey, 'create', $label, [['columns', $columnKey]], ['fresh' => isset($fresh[$columnKey])]);
            }
        }

        foreach ($flowsBefore as $columnKey => $entry) {
            if (isset($flowsNow[$columnKey]) || self::idOf($flowIds[$columnKey] ?? null) <= 0) {
                continue;
            }

            // 平台不许删启用中的审批流版本：栏目也一起删的话跟着栏目走，否则如实提醒去手工停用
            if (! isset($now[$columnKey])) {
                continue;
            }

            $notices[] = '「'.($entry['form_name'] ?? $columnKey).'」的审批流已从蓝图移除，但平台不允许删除启用中的审批流版本，请手工停用。';
        }

        // ---- 打印模板 ----
        $printsNow = self::byColumnKey($current['print_templates'] ?? null);
        $printsBefore = self::byColumnKey($published['print_templates'] ?? null);
        $printIds = self::mapOf($idMap, 'prints');
        $printUpdates = [];

        foreach ($printsNow as $columnKey => $template) {
            $name = (string) ($template['name'] ?? '');
            $data = is_array($template['data'] ?? null) ? $template['data'] : [];

            if ($name === '' || $data === []) {
                continue;
            }

            if (isset($printsBefore[$columnKey]) && json_encode($printsBefore[$columnKey]) === json_encode($template)) {
                continue;
            }

            // 地址簿里打印模板按名字存，改了名要按旧名字找
            $oldName = (string) ($printsBefore[$columnKey]['name'] ?? $name);
            $templateId = (int) ($printIds[$oldName] ?? $printIds[$name] ?? 0);
            $label = (string) ($template['form_name'] ?? $name);

            if ($templateId > 0) {
                $printUpdates[] = self::step(self::UPDATE, 'print', $columnKey, 'update', $label, [['columns', $columnKey]], [
                    'name' => $name,
                    'old_name' => $oldName,
                    'template_id' => $templateId,
                ]);
            } else {
                $create[] = self::step(self::CREATE, 'print', $columnKey, 'create', $label, [['columns', $columnKey]], ['name' => $name]);
            }
        }

        $printDeletes = [];
        foreach ($printsBefore as $columnKey => $template) {
            if (isset($printsNow[$columnKey])) {
                continue;
            }

            $name = (string) ($template['name'] ?? '');
            $templateId = (int) ($printIds[$name] ?? 0);

            // 地址簿里没有 = 平台上本来就没有这张模板，没东西可删
            if ($templateId > 0) {
                $printDeletes[] = self::step(self::DELETE, 'print', $columnKey, 'delete', $name, [], [
                    'name' => $name,
                    'template_id' => $templateId,
                ]);
            }
        }

        // ---- 报表（数据工厂） ----
        $dataNow = self::byPatternCode($current['data_flows'] ?? null);
        $dataBefore = self::byPatternCode($published['data_flows'] ?? null);
        $dataIds = self::mapOf($idMap, 'data_flows');
        $dataUpdates = [];
        $dataCreated = [];

        foreach ($dataNow as $patternCode => $flow) {
            $name = (string) ($flow['name'] ?? '');
            $flowId = self::idOf($dataIds[$patternCode] ?? null);

            if ($name === '' || ($flow['data']['nodes'] ?? []) === []) {
                continue;
            }

            if ($flowId > 0 && json_encode($dataBefore[$patternCode] ?? null) === json_encode($flow)) {
                continue;
            }

            $needs = [['columns', (string) ($flow['__columnKey'] ?? '')]];
            foreach (self::placeholderKeys($flow) as $sourceKey) {
                $needs[] = ['columns', $sourceKey];
            }

            if ($flowId > 0) {
                $dataUpdates[] = self::step(self::UPDATE, 'data_flow', $patternCode, 'replace', $name, $needs, ['flow_id' => $flowId]);
            } else {
                $dataCreated[$patternCode] = true;
                $create[] = self::step(self::CREATE, 'data_flow', $patternCode, 'create', $name, $needs);
            }
        }

        $dataDeletes = [];
        foreach ($dataBefore as $patternCode => $flow) {
            if (isset($dataNow[$patternCode])) {
                continue;
            }

            $flowId = self::idOf($dataIds[$patternCode] ?? null);

            if ($flowId > 0) {
                $dataDeletes[] = self::step(self::DELETE, 'data_flow', $patternCode, 'delete', (string) ($flow['name'] ?? $patternCode), [], [
                    'flow_id' => $flowId,
                ]);
            }
        }

        // ---- 页面 ----
        $pagesNow = self::pagesByKey($current);
        $pagesBefore = self::pagesByKey($published);
        $pageIds = self::mapOf($idMap, 'pages');
        $pageUpdates = [];

        foreach ($pagesNow as $columnKey => $page) {
            $name = (string) ($page['name'] ?? '');

            if ($name === '' || ! isset($now[$columnKey])) {
                continue;
            }

            $pageId = (int) ($pageIds[$columnKey] ?? 0);

            if ($pageId > 0 && json_encode($pagesBefore[$columnKey] ?? null) === json_encode($page)) {
                continue;
            }

            $needs = [['columns', $columnKey]];
            if ((string) ($page['page_type'] ?? '') !== 'dashboard') {
                $needs[] = ['data_flows', (string) ($page['pattern_code'] ?? '')];
            }

            if ($pageId > 0) {
                $pageUpdates[] = self::step(self::UPDATE, 'page', $columnKey, 'save_version', $name, $needs, ['definition_id' => $pageId]);
            } else {
                $create[] = self::step(self::CREATE, 'page', $columnKey, 'create', $name, $needs, ['fresh' => isset($fresh[$columnKey])]);
            }
        }

        // ---- R2 单据生成规则（docgen）：要两张表单的新定义都在平台上了才能存，排在所有表单更新之后；删的排在删除段最前 ----
        [$docSteps, $docDeletes] = self::docRuleSteps($current, $published, $idMap, $now);

        // ---- 删栏目：单据在前，分组在后；同类里深的先删 ----
        $columnDeletes = [];
        foreach ($before as $key => $column) {
            if (isset($now[$key]) || (int) ($columnIds[$key] ?? 0) <= 0) {
                continue;
            }

            $columnDeletes[] = [
                'step' => self::step(self::DELETE, 'column', $key, 'delete', $column['name'], [['columns', $key]], [
                    'node_type' => $column['node_type'],
                ]),
                'group' => $column['node_type'] === 'group' ? 1 : 0,
                'depth' => self::depth($before, $key),
            ];
        }

        usort($columnDeletes, static fn (array $a, array $b): int => [$a['group'], -$a['depth']] <=> [$b['group'], -$b['depth']]);

        $steps = array_merge(
            self::sortCreate($create),
            $update,
            $flowUpdates,
            $printUpdates,
            $dataUpdates,
            $pageUpdates,
            $republish,
            $docSteps,
            $docDeletes,
            $dataDeletes,
            $printDeletes,
            array_column($columnDeletes, 'step'),
        );

        return ['steps' => $steps, 'notices' => $notices, 'fresh' => array_keys($fresh), 'data_created' => array_keys($dataCreated)];
    }

    /**
     * 单据生成规则的步骤（kind = doc_rule）。地址簿 doc_rules：规则 key => {id, enabled}。
     *   没有平台编号 → create（建草稿再启用）；有编号但内容变了或还没启用 → update（存一版再启用）；
     *   上次发布有、这次没有 → delete。新建和更新都记在 update 段（要等表单新定义发布完），删除在 delete 段。
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $published
     * @param  array<string, mixed>  $idMap
     * @param  array<string, array<string, mixed>>  $now
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private static function docRuleSteps(array $current, array $published, array $idMap, array $now): array
    {
        $rulesNow = self::docRulesByKey($current);
        $rulesBefore = self::docRulesByKey($published);
        $ids = self::mapOf($idMap, 'doc_rules');
        $upserts = [];
        $deletes = [];

        foreach ($rulesNow as $key => $rule) {
            // 还没配上的（目标有必填项生成时填不了）：不写进平台；平台上原来有的也先不动，等配全了再更新
            if (is_array($rule['missing'] ?? null) && $rule['missing'] !== []) {
                continue;
            }
            $source = (string) ($rule['source'] ?? '');
            $target = (string) ($rule['target'] ?? '');

            if (! isset($now[$source], $now[$target])) {
                continue;
            }

            $entry = $ids[$key] ?? null;
            $ruleId = self::idOf($entry);
            $label = (string) ($rule['name'] ?? ($now[$source]['name'].' → '.$now[$target]['name']));
            $needs = [['columns', $source], ['columns', $target]];
            $same = isset($rulesBefore[$key]) && json_encode($rulesBefore[$key]) === json_encode($rule);

            if ($ruleId > 0 && $same && (! is_array($entry) || ($entry['enabled'] ?? true) === true)) {
                continue;
            }

            $upserts[] = $ruleId > 0
                ? self::step(self::UPDATE, 'doc_rule', $key, 'update', $label, $needs, ['rule_id' => $ruleId])
                : self::step(self::UPDATE, 'doc_rule', $key, 'create', $label, $needs);
        }

        foreach ($ids as $key => $entry) {
            $key = (string) $key;
            $ruleId = self::idOf($entry);

            if (isset($rulesNow[$key]) && isset($now[(string) ($rulesNow[$key]['source'] ?? '')], $now[(string) ($rulesNow[$key]['target'] ?? '')])) {
                continue; // 还在（配全的在上面更新；还没配上的先不动）
            }

            if ($ruleId > 0) {
                $old = $rulesBefore[$key] ?? [];
                $deletes[] = self::step(self::DELETE, 'doc_rule', $key, 'delete', (string) ($old['name'] ?? $key), [], ['rule_id' => $ruleId]);
            }
        }

        return [$upserts, $deletes];
    }

    /**
     * @param  array<string, mixed>  $blueprint
     * @return array<string, array<string, mixed>>
     */
    public static function docRulesByKey(array $blueprint): array
    {
        $map = [];

        foreach (is_array($blueprint['doc_rules'] ?? null) ? $blueprint['doc_rules'] : [] as $rule) {
            $key = is_array($rule) ? (string) ($rule['key'] ?? '') : '';

            if ($key !== '') {
                $map[$key] = $rule;
            }
        }

        return $map;
    }

    /**
     * create 段内部按种类排：栏目 → 定义 → 打印 → 审批流 → 报表 → 页面（栏目本身已经父在子前）。
     *
     * @param  array<int, array<string, mixed>>  $steps
     * @return array<int, array<string, mixed>>
     */
    private static function sortCreate(array $steps): array
    {
        $rank = ['column' => 0, 'definition' => 1, 'print' => 2, 'flow' => 3, 'data_flow' => 4, 'page' => 5];
        $indexed = [];

        foreach (array_values($steps) as $i => $step) {
            $indexed[] = [$rank[$step['kind']] ?? 9, $i, $step];
        }

        usort($indexed, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_column($indexed, 2);
    }

    /**
     * @param  array<int, array{0: string, 1: string}>  $needs
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function step(string $phase, string $kind, string $key, string $action, string $label, array $needs = [], array $extra = []): array
    {
        return [
            'phase' => $phase,
            'kind' => $kind,
            'object_key' => $key,
            'action' => $action,
            'label' => $label,
            'needs' => $needs,
        ] + $extra;
    }

    // ---------- 与 BlueprintSyncer 同一套比较工具（老逻辑那份原样留在 BlueprintSyncer 里，开关关掉时一字不变） ----------

    /**
     * @param  array<string, mixed>  $blueprint
     * @return array<string, array{key: string, name: string, node_type: string, parent_key: string|null}>
     */
    public static function columnsByKey(array $blueprint): array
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
     * 建栏目的顺序：父在子前；同一层里分组在单据前。
     *
     * @param  array<string, array<string, mixed>>  $columns
     * @return array<string, array<string, mixed>>
     */
    public static function creationOrder(array $columns): array
    {
        $rows = [];
        $i = 0;

        foreach ($columns as $key => $column) {
            $rows[] = [self::depth($columns, $key), $column['node_type'] === 'group' ? 0 : 1, $i++, $key, $column];
        }

        usort($rows, static fn (array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        $out = [];
        foreach ($rows as $row) {
            $out[$row[3]] = $row[4];
        }

        return $out;
    }

    /** @param array<string, array<string, mixed>> $columns */
    private static function depth(array $columns, string $key): int
    {
        $depth = 0;
        $seen = [];

        while (($parent = $columns[$key]['parent_key'] ?? null) !== null && isset($columns[$parent]) && ! isset($seen[$parent])) {
            $seen[$parent] = true;
            $key = $parent;
            $depth++;
        }

        return $depth;
    }

    /** @param array<string, mixed> $form */
    public static function sameSchema(array $form, mixed $previous): bool
    {
        if (! is_array($previous)) {
            return false;
        }

        return json_encode([$form['formSchema'] ?? null, $form['fieldSchema'] ?? null])
            === json_encode([$previous['formSchema'] ?? null, $previous['fieldSchema'] ?? null]);
    }

    /** @return array<string, array<string, mixed>> */
    public static function byColumnKey(mixed $items): array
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

    /** @return array<string, array<string, mixed>> */
    public static function byPatternCode(mixed $items): array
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
     * @param  array<string, mixed>  $blueprint
     * @return array<string, array<string, mixed>>
     */
    public static function pagesByKey(array $blueprint): array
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

    /**
     * 报表输入节点里 `{{cube:栏目key}}` 指向的栏目。
     *
     * @param  array<string, mixed>  $flow
     * @return array<int, string>
     */
    public static function placeholderKeys(array $flow): array
    {
        $keys = [];

        foreach (is_array($flow['data']['nodes'] ?? null) ? $flow['data']['nodes'] : [] as $node) {
            $code = is_array($node) ? (string) ($node['config']['dataset_code'] ?? '') : '';

            if (preg_match('/^\{\{cube:(.+)\}\}$/', $code, $m) === 1) {
                $keys[$m[1]] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * 与导入一致：把 __targetFormKey 换成真实的 system_id / column_id（/ definition_id）。
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $idMap
     * @return array<string, mixed>
     */
    public static function resolveReferences(array $schema, int $appId, array $idMap): array
    {
        $fields = is_array($schema['fieldSchema'] ?? null) ? $schema['fieldSchema'] : [];
        $columns = self::mapOf($idMap, 'columns');
        $definitions = self::mapOf($idMap, 'definitions');

        foreach ($fields as $index => $field) {
            if (! is_array($field) || ($field['type'] ?? '') !== 'select_data') {
                continue;
            }

            $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
            $targetKey = (string) ($settings['__targetFormKey'] ?? '');
            unset($settings['__targetFormKey']);

            $targetColumnId = (int) ($columns[$targetKey] ?? 0);

            if ($targetColumnId > 0) {
                $settings['sourceSystemId'] = $appId;
                $settings['sourceColumnId'] = $targetColumnId;

                $targetDefinitionId = (int) ($definitions[$targetKey] ?? 0);

                if ($targetDefinitionId > 0) {
                    $settings['sourceDefinitionId'] = $targetDefinitionId;
                }
            }

            $fields[$index]['specialSettings'] = $settings;
        }

        $schema['fieldSchema'] = array_values($fields);

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $idMap
     * @return array<string, mixed>
     */
    public static function mapOf(array $idMap, string $kind): array
    {
        return is_array($idMap[$kind] ?? null) ? $idMap[$kind] : [];
    }

    /** 地址簿里审批流 / 报表存的是 {id, …} 或直接一个 id */
    public static function idOf(mixed $entry): int
    {
        return (int) (is_array($entry) ? ($entry['id'] ?? 0) : $entry);
    }
}
