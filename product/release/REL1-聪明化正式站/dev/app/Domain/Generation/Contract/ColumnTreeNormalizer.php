<?php

namespace App\Domain\Generation\Contract;

/**
 * 栏目树规范化。
 *
 * 平台侧的硬约束（services/company-service SystemColumnService::assertParentValid）：
 * 只有 node_type=group 的节点能当父节点，form / flow_form 永远是叶子。模型很容易
 * 把从属表单挂到主表单下面，所以这里做确定性修复 —— 上提到最近的祖先分组，而不是
 * 报错回灌。结构性意图没丢，还省一轮调用。
 *
 * 输出的 columns 一定满足：父节点先于子节点出现（导入按数组顺序建就不会缺父）。
 */
class ColumnTreeNormalizer
{
    public const NODE_GROUP = 'group';

    public const NODE_FORM = 'form';

    public const NODE_FLOW_FORM = 'flow_form';

    /**
     * 平台其实还支持 dashboard / aggregate，但它们不由字段构成，
     * 不在本生成器的范围内，模型给了也一律按 form 处理。
     */
    private const NODE_TYPES = [self::NODE_GROUP, self::NODE_FORM, self::NODE_FLOW_FORM];

    private const NODE_ALIASES = [
        'folder' => self::NODE_GROUP,
        'category' => self::NODE_GROUP,
        'directory' => self::NODE_GROUP,
        'dir' => self::NODE_GROUP,
        'menu' => self::NODE_GROUP,
        'module' => self::NODE_GROUP,
        'flow' => self::NODE_FLOW_FORM,
        'workflow' => self::NODE_FLOW_FORM,
        'process' => self::NODE_FLOW_FORM,
        'process_form' => self::NODE_FLOW_FORM,
        'approval' => self::NODE_FLOW_FORM,
        'approval_form' => self::NODE_FLOW_FORM,
        'table' => self::NODE_FORM,
        'sheet' => self::NODE_FORM,
        'list' => self::NODE_FORM,
        'page' => self::NODE_FORM,
        'dashboard' => self::NODE_FORM,
        'aggregate' => self::NODE_FORM,
    ];

    /** 平台 system_columns.name 上限 100，但树里超过 20 字就没法看了 */
    private const MAX_NAME = 20;

    /**
     * 超过这个数只提示，不拦。
     *
     * 通用生成给 60 —— 模型自由发挥到这个量级多半是在凑数。有专家驱动时调用方
     * 会传一个大得多的值：一套安全生产或 ERP 本来就有上百张表单，按 60 提示
     * 只会教会用户忽略提示。
     */
    public const DEFAULT_SOFT_MAX_COLUMNS = 60;

    /** 平台自己的缺省名，保持一致 */
    private const DEFAULT_NAMES = [
        self::NODE_GROUP => '未命名分组',
        self::NODE_FORM => '未命名表单',
        self::NODE_FLOW_FORM => '未命名流程表单',
    ];

    /** @var array<int, array{level: string, code: string, message: string, path: string|null, hint: string|null}> */
    private array $notes = [];

    /**
     * @param  array<int, mixed>  $raw  模型给的扁平栏目列表
     * @param  array<int, string>  $selectedModuleKeys  用户勾选的模块，用于覆盖度校验
     * @return array{columns: array<int, array>, notes: array<int, array>}
     */
    public function normalize(
        array $raw,
        array $selectedModuleKeys = [],
        int $softMaxColumns = self::DEFAULT_SOFT_MAX_COLUMNS,
        ?array $knownModuleKeys = null,
        // F5（HK5 H1）：给了中文名（手工 / 口语改目录这条路，提示是给用户看的）就按中文名说，不露模块 key；
        // 生成时不给，提示回灌给模型，模型要的是 key
        array $moduleNames = [],
    ): array {
        $this->notes = [];

        $entries = $this->buildEntries($raw);
        $entries = $this->resolveParents($entries);
        $entries = $this->dropEmptyGroups($entries);

        $columns = $this->emitDepthFirst($entries);

        $this->checkNames($columns);
        $this->checkModuleCoverage($columns, $selectedModuleKeys, $knownModuleKeys, $moduleNames);

        if (count($columns) > $softMaxColumns) {
            $this->warn('outline.many_columns', '栏目数量偏多（'.count($columns).' 个），可在确认前删掉不需要的节点。', 'columns');
        }

        return ['columns' => $columns, 'notes' => $this->notes];
    }

    // ---------- 第一趟：key 与类型 ----------

    /** @return array<string, array> newKey => entry */
    private function buildEntries(array $raw): array
    {
        // 类型判定要先知道谁被当成了父节点，所以先按模型给的原始 key 收集一遍引用
        $referencedAsParent = [];

        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }

            $parent = trim((string) ($item['parent_key'] ?? $item['parentKey'] ?? ''));

            // 自引用不算「被当成父节点」，否则一张自己指自己的表单会被误判成分组，
            // 接着因为没有子表单而被当空分组删掉，整个节点就这么丢了
            if ($parent !== '' && $parent !== trim((string) ($item['key'] ?? ''))) {
                $referencedAsParent[$parent] = true;
            }
        }

        $keys = new BlueprintKeyGenerator;
        $keyMap = [];
        $entries = [];

        foreach ($raw as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $rawKey = trim((string) ($item['key'] ?? ''));
            $nodeType = $this->resolveNodeType($item['node_type'] ?? $item['nodeType'] ?? null, isset($referencedAsParent[$rawKey]));

            $key = $keys->generate(
                $this->stripNodePrefix($rawKey),
                $nodeType === self::NODE_GROUP ? 'grp_' : 'frm_',
                'node_'.($index + 1),
            );

            // 同一个原始 key 出现两次时，后者的引用也只能落到第一个上，别无选择
            if ($rawKey !== '' && ! isset($keyMap[$rawKey])) {
                $keyMap[$rawKey] = $key;
            }

            $name = $this->resolveName($item['name'] ?? null, $nodeType, $key);

            $entries[$key] = [
                'key' => $key,
                'name' => $name,
                'node_type' => $nodeType,
                'raw_parent' => trim((string) ($item['parent_key'] ?? $item['parentKey'] ?? '')),
                'parent_key' => null,
                'module' => $this->stringOrNull($item['module'] ?? null, 64),
                'purpose' => (string) mb_substr(trim((string) ($item['purpose'] ?? $item['description'] ?? '')), 0, 120),
                'needs_print' => (bool) ($item['needsPrint'] ?? $item['needs_print'] ?? false),
                'order' => $index,
            ];
        }

        foreach ($entries as $key => $entry) {
            $rawParent = $entry['raw_parent'];

            if ($rawParent === '') {
                continue;
            }

            $mapped = $keyMap[$rawParent] ?? null;

            if ($mapped === null) {
                $this->warn(
                    'column.parent_missing',
                    "栏目「{$entry['name']}」的父节点 {$rawParent} 不存在，已放到顶层。",
                    'columns.'.$key,
                );

                continue;
            }

            if ($mapped === $key) {
                $this->warn('column.parent_self', "栏目「{$entry['name']}」把自己当成了父节点，已放到顶层。", 'columns.'.$key);

                continue;
            }

            $entries[$key]['parent_key'] = $mapped;
        }

        return $entries;
    }

    /**
     * 去掉模型自己加的类型前缀。
     *
     * 重分类时（模型给 frm_customer 但我们判定成 group）如果不剥掉旧前缀，
     * 会得到 grp_frm_customer 这种双重前缀的 key。
     */
    private function stripNodePrefix(string $rawKey): string
    {
        return (string) preg_replace('/^(grp|frm|group|form|flow_form|flow|col)_/i', '', $rawKey);
    }

    private function resolveNodeType(mixed $raw, bool $isParent): string
    {
        $value = strtolower(trim((string) $raw));
        $value = (string) preg_replace('/[^a-z0-9]+/', '_', $value);
        $value = trim($value, '_');

        if (in_array($value, self::NODE_TYPES, true)) {
            // 叶子类型却被别人当父节点用 —— 模型想表达的是分组，按分组处理
            return $isParent && $value !== self::NODE_GROUP ? self::NODE_GROUP : $value;
        }

        if (isset(self::NODE_ALIASES[$value])) {
            $mapped = self::NODE_ALIASES[$value];

            return $isParent && $mapped !== self::NODE_GROUP ? self::NODE_GROUP : $mapped;
        }

        return $isParent ? self::NODE_GROUP : self::NODE_FORM;
    }

    private function resolveName(mixed $raw, string $nodeType, string $key): string
    {
        $name = trim((string) $raw);

        if ($name === '') {
            $this->warn('column.name_empty', "栏目 {$key} 没有名称，已用缺省名，请确认前改掉。", 'columns.'.$key);

            return self::DEFAULT_NAMES[$nodeType];
        }

        return (string) mb_substr($name, 0, self::MAX_NAME);
    }

    // ---------- 第二趟：父子关系合法化 ----------

    /**
     * @param  array<string, array>  $entries
     * @return array<string, array>
     */
    private function resolveParents(array $entries): array
    {
        // 叶子当父节点：上提到最近的祖先分组
        foreach ($entries as $key => $entry) {
            $parent = $entry['parent_key'];
            $hops = 0;

            while ($parent !== null && ($entries[$parent]['node_type'] ?? null) !== self::NODE_GROUP) {
                if ($hops++ > count($entries)) {
                    $parent = null;

                    break;
                }

                $parent = $entries[$parent]['parent_key'] ?? null;
            }

            if ($parent !== $entry['parent_key']) {
                $this->warn(
                    'column.parent_not_group',
                    "栏目「{$entry['name']}」原本挂在一个表单节点下面，平台只允许挂在分组下，已上提一层。",
                    'columns.'.$key,
                );

                $entries[$key]['parent_key'] = $parent;
            }
        }

        // 成环：把环上的节点提到顶层，否则 DFS 会无限递归
        foreach ($entries as $key => $entry) {
            $seen = [$key => true];
            $cursor = $entries[$key]['parent_key'];

            while ($cursor !== null) {
                if (isset($seen[$cursor])) {
                    $this->warn(
                        'column.parent_cycle',
                        "栏目「{$entry['name']}」所在的父子关系成环，已放到顶层。",
                        'columns.'.$key,
                    );

                    $entries[$key]['parent_key'] = null;

                    break;
                }

                $seen[$cursor] = true;
                $cursor = $entries[$cursor]['parent_key'] ?? null;
            }
        }

        return $entries;
    }

    /**
     * 删掉没有任何表单后代的空分组 —— 用户在树上看到一堆点不开的空文件夹会以为生成失败了。
     *
     * @param  array<string, array>  $entries
     * @return array<string, array>
     */
    private function dropEmptyGroups(array $entries): array
    {
        do {
            $hasForm = [];

            foreach ($entries as $key => $entry) {
                if ($entry['node_type'] === self::NODE_GROUP) {
                    continue;
                }

                $cursor = $entry['parent_key'];

                while ($cursor !== null) {
                    $hasForm[$cursor] = true;
                    $cursor = $entries[$cursor]['parent_key'] ?? null;
                }
            }

            $removed = false;

            foreach ($entries as $key => $entry) {
                if ($entry['node_type'] === self::NODE_GROUP && ! isset($hasForm[$key])) {
                    $this->warn('column.empty_group', "分组「{$entry['name']}」下面没有任何表单，已移除。", 'columns.'.$key);
                    unset($entries[$key]);
                    $removed = true;
                }
            }
        } while ($removed);

        // 父节点被删掉的孩子提到顶层（只可能出现在被删分组的子分组上）
        foreach ($entries as $key => $entry) {
            if ($entry['parent_key'] !== null && ! isset($entries[$entry['parent_key']])) {
                $entries[$key]['parent_key'] = null;
            }
        }

        return $entries;
    }

    // ---------- 第三趟：输出 ----------

    /**
     * 深度优先展开，保证父节点排在子节点前面 —— 导入按顺序建节点时才拿得到 parent_id。
     *
     * @param  array<string, array>  $entries
     * @return array<int, array>
     */
    private function emitDepthFirst(array $entries): array
    {
        $children = [];

        foreach ($entries as $key => $entry) {
            $children[$entry['parent_key'] ?? ''][] = $key;
        }

        foreach ($children as $parent => $keys) {
            usort($children[$parent], fn (string $a, string $b): int => $entries[$a]['order'] <=> $entries[$b]['order']);
        }

        $ordered = [];

        $walk = function (string $parent, int $depth) use (&$walk, &$ordered, $entries, $children): void {
            foreach ($children[$parent] ?? [] as $key) {
                $entry = $entries[$key];
                unset($entry['raw_parent'], $entry['order']);
                $entry['depth'] = $depth;

                $ordered[] = $entry;
                $walk($key, $depth + 1);
            }
        };

        $walk('', 0);

        return $ordered;
    }

    // ---------- 校验 ----------

    /** @param array<int, array> $columns */
    private function checkNames(array $columns): void
    {
        $bySibling = [];

        foreach ($columns as $column) {
            $bySibling[$column['parent_key'] ?? ''][] = $column['name'];
        }

        foreach ($bySibling as $names) {
            $duplicates = array_keys(array_filter(array_count_values($names), fn (int $n): bool => $n > 1));

            foreach ($duplicates as $name) {
                $this->warn('column.duplicate_name', "同一层里有多个栏目都叫「{$name}」，建议改名区分。", 'columns');
            }
        }
    }

    /**
     * 用户勾了模块就该有对应的表单。少了要回灌让模型补，这是最容易发现也最影响交付的漏项。
     *
     * @param  array<int, array>  $columns
     * @param  array<int, string>  $selectedModuleKeys
     */
    private function checkModuleCoverage(array $columns, array $selectedModuleKeys, ?array $knownModuleKeys = null, array $moduleNames = []): void
    {
        $formColumns = array_filter($columns, fn (array $c): bool => $c['node_type'] !== self::NODE_GROUP);

        if ($formColumns === []) {
            $this->error(
                'outline.no_forms',
                '栏目树里没有任何 form 或 flow_form 节点，没有表单就没有系统。',
                'columns',
                '至少为每个业务模块生成一个 node_type=form 或 flow_form 的栏目。',
            );

            return;
        }

        if ($selectedModuleKeys === []) {
            return;
        }

        $covered = [];
        foreach ($formColumns as $column) {
            if (is_string($column['module']) && $column['module'] !== '') {
                $covered[$column['module']] = true;
            }
        }

        $missing = array_values(array_diff($selectedModuleKeys, array_keys($covered)));

        if ($missing !== []) {
            $this->error(
                'outline.module_not_covered',
                $moduleNames === []
                    ? '以下已勾选的模块没有对应的表单栏目：'.implode('、', $missing).'。'
                    : self::missingModulesText($missing, $moduleNames),
                'columns',
                '为每个缺失的模块补一个表单栏目，并在该栏目的 module 字段里填上模块 key。',
            );
        }

        // F4（HK4 N7）：「要求必须有表」的模块（$selectedModuleKeys）会去掉部分表留到以后的模块，
        // 但这些模块仍是勾选了的；是不是「未勾选」要按全部勾选的模块（$knownModuleKeys）判断，否则误报
        $unknown = array_values(array_diff(array_keys($covered), array_merge($selectedModuleKeys, $knownModuleKeys ?? [])));

        if ($unknown !== []) {
            $this->warn(
                'outline.unknown_module',
                '以下栏目引用了未勾选的模块，将按普通表单处理：'.implode('、', $unknown).'。',
                'columns',
            );
        }
    }

    /**
     * F5（HK5 H1）：给用户看的「模块没有表单」：只说中文名；没有中文名的只说个数，不露 key、不出现空列表。
     *
     * @param  array<int, string>  $missing
     * @param  array<string, string>  $moduleNames
     */
    private static function missingModulesText(array $missing, array $moduleNames): string
    {
        $named = [];
        $unnamed = 0;

        foreach ($missing as $key) {
            $name = trim((string) ($moduleNames[$key] ?? ''));
            if ($name !== '' && preg_match('/\p{Han}/u', $name) === 1) {
                $named[] = '「'.$name.'」';
            } else {
                $unnamed++;
            }
        }

        if ($named === []) {
            return sprintf('有 %d 个已勾选的业务模块在目录里一张表单都没有了。', $unnamed);
        }

        return '这些已勾选的业务模块在目录里一张表单都没有了：'.implode('、', $named).($unnamed > 0 ? sprintf('，另外还有 %d 个', $unnamed) : '').'。';
    }

    // ---------- notes ----------

    private function warn(string $code, string $message, ?string $path = null): void
    {
        $this->notes[] = [
            'level' => ValidationIssue::WARNING,
            'code' => $code,
            'message' => $message,
            'path' => $path,
            'hint' => null,
        ];
    }

    private function error(string $code, string $message, ?string $path, string $hint): void
    {
        $this->notes[] = [
            'level' => ValidationIssue::ERROR,
            'code' => $code,
            'message' => $message,
            'path' => $path,
            'hint' => $hint,
        ];
    }

    private function stringOrNull(mixed $value, int $max): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : (string) mb_substr($text, 0, $max);
    }
}
