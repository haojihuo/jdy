<?php

namespace App\Domain\Generation\Artifacts;

use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;

/**
 * 把「数据流版式 + 这张表单真实的字段」展开成 datafactory-service 认的画布图。
 *
 * 和打印模板同一个思路，但理由更硬一点：数据工厂的一条流是 5~6 个节点、每个节点
 * 的 config 形状都不一样（输入要 dataset_code、分组要 groupFields/metrics、清洗要
 * selected_fields/formula_fields、筛选要 row_filter_conditions），而且发布前有一套
 * 相当严的图校验 —— 少一条出线、聚合指标漏了 alias_code、公式列引用了上游没有的
 * 列名，全都发布不了。让模型直接吐这张图，十次里有九次卡在发布那一步。
 *
 * 所以版式里写死节点链与公式，模型（或者说这一版里根本不用模型）只做一件事：
 * 把 slot 映射到系统里真实存在的字段。
 *
 * 契约要点（照 datafactory-service 的 FlowCanvasSaveService / FlowGraphPublishValidator）：
 *  - 节点用 client_id 互相引用，edges 是 {from_client_id, to_client_id}。
 *  - 输入节点的 dataset_code 在生成阶段还不知道 —— CUBE 数据源要等导入建完表单才注册，
 *    所以这里写占位 {{cube:栏目key}}，由 backend 的导入器在建流之前替换成真实 source_code。
 *  - 清洗节点（type=field）的输出列名就是下游能引用的列名；分组节点的输出列名是
 *    group.field_name 与 metric.alias_name。整条链的列名在这里逐段推，推不出来就不出图，
 *    免得导进去之后卡在发布。
 *  - sum / avg 这类指标的 field_type 必须是数值，否则发布校验直接拒。
 */
class DataFlowBuilder
{
    /** 输入节点数据源占位：{{cube:栏目key}}，导入时替换 */
    public const CUBE_PLACEHOLDER = '{{cube:%s}}';

    /** 画布节点间距（px），和前端默认布局一致 */
    private const NODE_GAP_X = 260;

    private const NODE_Y = 160;

    /** 发布校验认的聚合函数 */
    private const AGG_FUNCS = ['count', 'sum', 'avg', 'max', 'min', 'count_distinct', 'var_samp', 'stddev_samp', 'median'];

    /** 需要数值列的聚合函数 */
    private const NUMERIC_FUNCS = ['sum', 'avg', 'var_samp', 'stddev_samp', 'median'];

    private const NUMERIC_TYPES = ['int', 'integer', 'bigint', 'decimal', 'float', 'double', 'number', 'numeric'];

    /** 筛选节点认的运算符 */
    private const FILTER_OPS = ['=', '!=', '>', '>=', '<', '<=', 'LIKE', 'NOT LIKE', 'IS NULL', 'IS NOT NULL', 'IN', 'NOT IN'];

    /** 调度预设，和 datafactory-service 的 preset_key 对齐 */
    public const SCHEDULES = ['every_5m', 'every_10m', 'every_30m', 'hourly', 'daily_1', 'daily_2', 'weekly_mon_1'];

    /**
     * @param  array<string, mixed>  $definition  知识包里的一条 data_flow 版式
     * @param  array<string, mixed>  $params  模型填的参数，目前只有 slotFieldKeys（槽位改指别的字段）
     * @param  array<int, array>  $fields  数据源表单的扁平字段数组（蓝图形态）
     * @param  string  $columnKey  数据源表单在蓝图里的栏目 key
     * @return array{data: array{nodes: list<array>, edges: list<array>}, slots: array<string, array>, notes: list<array>}
     */
    public function build(array $definition, array $params, array $fields, string $columnKey, string $formName): array
    {
        $notes = [];

        // 对话里改过、或按要求新搭的报表：完整版式存在 params.definition（ReportSpec），照它展开，
        // 不让知识包里的原版式把用户加的分组、度量盖回去
        if (is_array($params['definition'] ?? null) && is_array($params['definition']['steps'] ?? null) && $params['definition']['steps'] !== []) {
            $definition = $params['definition'] + ['name' => $definition['name'] ?? null];
        } elseif (($definition['custom'] ?? false) === true) {
            $notes[] = $this->note('data_flow.custom_without_definition', '自定义报表「'.(string) ($definition['code'] ?? '').'」缺少版式内容（params.definition），改它请用 set_report。');

            return ['data' => ['nodes' => [], 'edges' => []], 'slots' => [], 'notes' => $notes];
        }

        $flowName = (string) ($definition['name'] ?? $definition['code'] ?? '数据流');

        $slots = $this->resolveSlots($definition, $params, $fields, $flowName, $formName, $notes);

        if ($slots === null) {
            return ['data' => ['nodes' => [], 'edges' => []], 'slots' => [], 'notes' => $notes];
        }

        // 通用版式（RankingDataFlows）的列名跟着真实字段走：{{label:category}} → 「门店名称」
        $definition = self::bindLabels($definition, $slots);

        if (! isset($definition['output']['dataset_name']) && trim((string) ($params['title'] ?? '')) !== '') {
            $definition['output']['dataset_name'] = mb_substr(trim((string) $params['title']), 0, 128);
        }

        $nodes = [];
        $edges = [];
        $seq = 0;

        $selectCodes = array_values(array_unique(array_column($slots, 'code')));

        $inputId = 'n1_input';
        $nodes[] = $this->node($inputId, 'input', (string) ($definition['source']['name'] ?? '输入'), $seq++, [
            'dataset_code' => sprintf(self::CUBE_PLACEHOLDER, $columnKey),
            'select_field_codes' => $selectCodes,
        ]);

        // 输入节点出来的列就是字段 code —— CUBE 数据源按 code 注册列
        $columns = $selectCodes;
        $previousId = $inputId;

        foreach ($definition['steps'] ?? [] as $step) {
            if (! is_array($step)) {
                continue;
            }

            $type = (string) ($step['type'] ?? '');
            $built = match ($type) {
                'clean' => $this->cleanNode($step, $slots, $columns, $flowName, $notes),
                'derive' => $this->deriveNode($step, $slots, $columns, $flowName, $notes),
                'row_filter' => $this->rowFilterNode($step, $columns, $flowName, $notes),
                'aggregate' => $this->aggregateNode($step, $columns, $flowName, $notes),
                default => null,
            };

            if ($built === null) {
                return ['data' => ['nodes' => [], 'edges' => []], 'slots' => [], 'notes' => $notes];
            }

            $clientId = 'n'.($seq + 1).'_'.$built['node_type'];
            $nodes[] = $this->node($clientId, $built['node_type'], $built['name'], $seq++, $built['config']);
            $edges[] = ['from_client_id' => $previousId, 'to_client_id' => $clientId];

            $columns = $built['columns'];
            $previousId = $clientId;
        }

        $outputId = 'n'.($seq + 1).'_output';
        $nodes[] = $this->node($outputId, 'output', (string) ($definition['output']['name'] ?? '输出'), $seq, [
            'output_dataset_name' => (string) ($definition['output']['dataset_name'] ?? $flowName),
            'output_visible_fields' => $columns,
        ]);
        $edges[] = ['from_client_id' => $previousId, 'to_client_id' => $outputId];

        return [
            'data' => ['nodes' => $nodes, 'edges' => $edges],
            'slots' => $slots,
            'notes' => $notes,
        ];
    }

    /**
     * 把版式里的 {{label:槽位}} 换成这个槽位对上的字段名（去掉空白和标点）。
     *
     * @param  array<string, array{code: string, label: string, type: string}>  $slots
     */
    private static function bindLabels(array $definition, array $slots): array
    {
        $names = [];

        foreach ($slots as $slot => $spec) {
            $name = trim((string) preg_replace('/[\s\p{P}\p{S}]+/u', '', (string) ($spec['label'] ?? '')));
            $names['{{label:'.$slot.'}}'] = $name === '' ? (string) $slot : mb_substr($name, 0, 20);
        }

        $walk = static function (mixed $value) use (&$walk, $names): mixed {
            if (is_string($value)) {
                return str_contains($value, '{{label:') ? strtr($value, $names) : $value;
            }

            return is_array($value) ? array_map($walk, $value) : $value;
        };

        foreach (['steps', 'output'] as $key) {
            if (isset($definition[$key]) && is_array($definition[$key])) {
                $definition[$key] = $walk($definition[$key]);
            }
        }

        return $definition;
    }

    /**
     * 展开后的自检。
     *
     * 跑的是 datafactory-service 发布校验的子集：能在这里发现的问题，就不要留到
     * 用户点「同步到系统」、导入跑了一半才报「发布失败」。
     */
    public static function validate(array $data, string $flowName): ValidationResult
    {
        $result = new ValidationResult;
        $nodes = is_array($data['nodes'] ?? null) ? $data['nodes'] : [];
        $edges = is_array($data['edges'] ?? null) ? $data['edges'] : [];

        if ($nodes === []) {
            return $result->add(ValidationIssue::error(
                'data_flow.empty',
                "数据流「{$flowName}」没有展开出任何节点。",
                null,
                '检查版式里的 source.slots 是不是都能在这张表单里找到对应字段。',
            ));
        }

        $byId = [];
        foreach ($nodes as $node) {
            $id = (string) ($node['client_id'] ?? '');

            if ($id === '' || isset($byId[$id])) {
                $result->add(ValidationIssue::error(
                    'data_flow.node_id',
                    "数据流「{$flowName}」有节点缺少 client_id 或 client_id 重复。",
                ));

                continue;
            }

            $byId[$id] = $node;
        }

        $inputs = array_filter($nodes, static fn (array $n): bool => ($n['type'] ?? '') === 'input');
        $outputs = array_filter($nodes, static fn (array $n): bool => ($n['type'] ?? '') === 'output');

        if (count($inputs) !== 1) {
            $result->add(ValidationIssue::error('data_flow.input_count', "数据流「{$flowName}」必须有且只有 1 个输入节点。"));
        }

        if (count($outputs) !== 1) {
            $result->add(ValidationIssue::error('data_flow.output_count', "数据流「{$flowName}」必须有且只有 1 个输出节点。"));
        }

        $inDeg = array_fill_keys(array_keys($byId), 0);
        $outDeg = $inDeg;

        foreach ($edges as $edge) {
            $from = (string) ($edge['from_client_id'] ?? '');
            $to = (string) ($edge['to_client_id'] ?? '');

            if (! isset($byId[$from], $byId[$to]) || $from === $to) {
                $result->add(ValidationIssue::error('data_flow.edge_invalid', "数据流「{$flowName}」有连线指向了不存在的节点。"));

                continue;
            }

            $outDeg[$from]++;
            $inDeg[$to]++;
        }

        foreach ($byId as $id => $node) {
            $type = (string) ($node['type'] ?? '');

            if ($type !== 'input' && $inDeg[$id] < 1) {
                $result->add(ValidationIssue::error('data_flow.no_inbound', "数据流「{$flowName}」的节点「{$node['name']}」没有入线。"));
            }

            if ($type !== 'output' && $outDeg[$id] < 1) {
                $result->add(ValidationIssue::error('data_flow.no_outbound', "数据流「{$flowName}」的节点「{$node['name']}」没有出线。"));
            }
        }

        foreach ($nodes as $node) {
            $result->merge(self::validateNode($node, $flowName));
        }

        return $result;
    }

    /** 整条链的最终输出列，前端列表要显示「这张表有哪些列」 */
    public static function outputColumns(array $data): array
    {
        $nodes = is_array($data['nodes'] ?? null) ? $data['nodes'] : [];

        foreach (array_reverse($nodes) as $node) {
            if (($node['type'] ?? '') === 'output') {
                $visible = $node['config']['output_visible_fields'] ?? [];

                return is_array($visible) ? array_values(array_map('strval', $visible)) : [];
            }
        }

        return [];
    }

    // ---------- slot 映射 ----------

    /**
     * 版式里的每个 slot 对应这张表单的哪个字段。
     *
     * 有一个必填 slot 对不上就返回 null：一条少了「到期日」的到期预警不是「差一列」，
     * 而是根本不成立，出一张永远预警不出东西的表比不出这张表更糟。
     *
     * @return array<string, array{code: string, label: string, type: string}>|null
     */
    private function resolveSlots(array $definition, array $params, array $fields, string $flowName, string $formName, array &$notes): ?array
    {
        $overrides = is_array($params['slotFieldKeys'] ?? null) ? $params['slotFieldKeys'] : [];
        [$byCode, $byId, $byLabel] = self::fieldIndexes($fields);

        $resolved = [];
        $missing = 0;

        foreach ((array) ($definition['source']['slots'] ?? []) as $slot => $spec) {
            if (! is_array($spec)) {
                continue;
            }

            $label = (string) ($spec['label'] ?? $slot);
            // 模型改过的槽位排最前：它看得到这套系统真实的字段清单，比版式里的猜测准。
            // 给模型看的字段清单是「fld_N 名称(类型)」，它照着填 fld_N（会话 120）：编号、code、名字都认
            $override = is_scalar($overrides[$slot] ?? null) ? trim((string) $overrides[$slot]) : '';
            $field = $override === '' ? null : self::lookupField($override, $byCode, $byId, $byLabel);

            $candidates = array_merge(
                [(string) ($spec['code'] ?? ''), $label],
                array_values(array_filter((array) ($spec['aliases'] ?? []), 'is_string')),
            );

            foreach ($field === null ? $candidates : [] as $key) {
                if ($key === '') {
                    continue;
                }

                $field = $byCode[$key] ?? $byLabel[$key] ?? null;

                if ($field !== null) {
                    break;
                }
            }

            if ($field === null) {
                // 缺的每一项都报出来（以前只报第一项，修正轮改了一项又卡下一项）
                $missing++;
                $notes[] = $this->note(
                    'data_flow.slot_unmapped',
                    "数据流「{$flowName}」需要表单「{$formName}」里的「{$label}」，这张表单没有这个字段"
                    .($override !== '' ? "（指定的「{$override}」也不是这张表单里的项）" : '').'，整条流跳过。',
                );

                continue;
            }

            $resolved[(string) $slot] = [
                'code' => (string) $field['code'],
                'label' => (string) ($field['label'] ?? $label),
                'type' => (string) ($spec['type'] ?? 'string'),
            ];
        }

        if ($missing > 0) {
            return null;
        }

        return $resolved;
    }

    /**
     * 主表字段按 code、编号（fld_N）、名字建索引。子表字段进不了数据工厂的主列，直接排除。
     *
     * @return array{0: array<string, array>, 1: array<string, array>, 2: array<string, array>}
     */
    private static function fieldIndexes(array $fields): array
    {
        $byCode = [];
        $byId = [];
        $byLabel = [];

        foreach ($fields as $field) {
            if (! is_array($field) || ($field['parentId'] ?? null) !== null) {
                continue;
            }

            $byCode[(string) ($field['code'] ?? '')] = $field;
            $byId[(string) ($field['id'] ?? '')] = $field;
            $byLabel[(string) ($field['label'] ?? '')] = $field;
        }

        unset($byCode[''], $byId[''], $byLabel['']);

        return [$byCode, $byId, $byLabel];
    }

    /**
     * 模型给的一个槽位引用对到字段：code → 编号 → 名字；也认照抄清单的「fld_3 证书编号(单行文本)」「fld_3（code=cert_no）」。
     */
    private static function lookupField(string $ref, array $byCode, array $byId, array $byLabel): ?array
    {
        $ref = \App\Support\Text::trim($ref, " \t「」\"'");

        if ($ref === '') {
            return null;
        }

        $field = $byCode[$ref] ?? $byId[$ref] ?? $byLabel[$ref] ?? null;

        if ($field === null && preg_match('/^(fld_\d+)\b/', $ref, $m) === 1) {
            $field = $byId[$m[1]] ?? null;
        }

        if ($field === null && preg_match('/code\s*[=:：]\s*([A-Za-z0-9_]+)/u', $ref, $m) === 1) {
            $field = $byCode[$m[1]] ?? null;
        }

        return $field;
    }

    /**
     * 版式的槽位在一张表单上能对上几项，给「版式默认的表单在这套系统里叫别的名字」时挑数据源用，
     * 也给补丁器把「名字差一点」的槽位补上映射（只补本来对不上的，不动对得上的）。
     *
     * exact：按模型给的映射 / code / 名字 / 别名一字不差对上的；
     * fuzzy：名字互相包含、类型说得通的（「有效期至」↔「证书有效期至」、「持证人」↔「持证人员姓名」）。
     *
     * @param  array<string, mixed>  $definition  版式（已经按 params.definition 换过的）
     * @param  array<int, array>  $fields
     * @param  array<string, mixed>  $overrides  params.slotFieldKeys
     * @return array{total: int, exact: array<string, string>, fuzzy: array<string, string>, missing: array<string, string>}
     *                                            exact / fuzzy：槽位 => 字段 code；missing：槽位 => 槽位中文名
     */
    public static function matchSlots(array $definition, array $fields, array $overrides = []): array
    {
        [$byCode, $byId, $byLabel] = self::fieldIndexes($fields);
        $exact = [];
        $fuzzy = [];
        $missing = [];
        $pending = [];
        $slots = is_array($definition['source']['slots'] ?? null) ? $definition['source']['slots'] : [];

        foreach ($slots as $slot => $spec) {
            if (! is_array($spec)) {
                continue;
            }

            $slot = (string) $slot;
            $override = is_scalar($overrides[$slot] ?? null) ? trim((string) $overrides[$slot]) : '';
            $field = $override === '' ? null : self::lookupField($override, $byCode, $byId, $byLabel);

            foreach ($field === null ? array_merge([(string) ($spec['code'] ?? ''), (string) ($spec['label'] ?? $slot)], array_values(array_filter((array) ($spec['aliases'] ?? []), 'is_string'))) : [] as $key) {
                if ($key !== '' && ($field = $byCode[$key] ?? $byLabel[$key] ?? null) !== null) {
                    break;
                }
            }

            if ($field !== null) {
                $exact[$slot] = (string) $field['code'];
            } else {
                $pending[$slot] = $spec;
            }
        }

        $used = array_flip(array_values($exact));

        foreach ($pending as $slot => $spec) {
            $terms = array_values(array_unique(array_filter(
                array_map(static fn ($t): string => trim((string) $t), [(string) ($spec['label'] ?? ''), ...array_filter((array) ($spec['aliases'] ?? []), 'is_string')]),
                static fn (string $t): bool => mb_strlen($t) >= 2,
            )));
            $best = null;
            $bestScore = 0.0;

            foreach ($byCode as $code => $field) {
                if (isset($used[$code]) || ! self::slotTypeFits((string) ($spec['type'] ?? 'string'), (string) ($field['type'] ?? ''))) {
                    continue;
                }

                $label = (string) ($field['label'] ?? '');
                $score = 0.0;

                foreach ($terms as $term) {
                    if (mb_strlen($label) >= 2 && str_contains($label, $term)) {
                        $score = max($score, 2 + mb_strlen($term) / 10 - (mb_strlen($label) - mb_strlen($term)) / 100);
                    } elseif (mb_strlen($label) >= 2 && str_contains($term, $label)) {
                        $score = max($score, 1.5 + mb_strlen($label) / 10);
                    }
                }

                // 关联别的单据的项（select_data）存的不是文字，同样沾边时让给普通文字项
                if ($score > 0 && ($field['type'] ?? '') === 'select_data') {
                    $score -= 0.05;
                }

                if ($score > $bestScore) {
                    [$best, $bestScore] = [(string) $code, $score];
                }
            }

            if ($best !== null) {
                $fuzzy[$slot] = $best;
                $used[$best] = true;
            } else {
                $missing[$slot] = (string) ($spec['label'] ?? $slot);
            }
        }

        return ['total' => count($exact) + count($pending), 'exact' => $exact, 'fuzzy' => $fuzzy, 'missing' => $missing];
    }

    /** 名字沾边的字段能不能顶这个槽位：日期槽位只要日期项，数值槽位只要数字项，其余不要附件、图片、明细这类 */
    private static function slotTypeFits(string $slotType, string $fieldType): bool
    {
        $slotType = strtolower($slotType);

        if (in_array($fieldType, ['subform', 'attachment', 'image_upload', 'signature', 'divider', 'description'], true)) {
            return false;
        }

        if (in_array($slotType, ['date', 'datetime', 'date_time'], true)) {
            return in_array($fieldType, ['date_time', 'date'], true);
        }

        if (in_array($slotType, self::NUMERIC_TYPES, true)) {
            return $fieldType === 'number';
        }

        return true;
    }

    // ---------- 节点 ----------

    /**
     * 列设置节点：把源字段裁剪、改名成业务列名，再挂上公式列。
     *
     * 每条流的第一段都是它，哪怕不需要公式 —— 下游的筛选与分组要引用列名，
     * 而输入节点出来的列名是字段 code。在这里一次性把列名钉死，后面每一段
     * 引用什么、推出什么就都是确定的。
     *
     * @return array{node_type: string, name: string, config: array, columns: list<string>}|null
     */
    private function cleanNode(array $step, array $slots, array $columns, string $flowName, array &$notes): ?array
    {
        $selected = [];
        $out = [];

        foreach ((array) ($step['keep'] ?? []) as $keep) {
            if (! is_array($keep)) {
                continue;
            }

            $slot = (string) ($keep['slot'] ?? '');

            if (! isset($slots[$slot])) {
                $notes[] = $this->note('data_flow.keep_unmapped', "数据流「{$flowName}」的列设置引用了未定义的 slot「{$slot}」。");

                return null;
            }

            $code = $slots[$slot]['code'];
            $name = (string) ($keep['as'] ?? $slots[$slot]['label']);

            if (in_array($name, $out, true)) {
                $notes[] = $this->note('data_flow.column_duplicate', "数据流「{$flowName}」的列设置里有两列都叫「{$name}」。");

                return null;
            }

            $selected[] = [
                'field_code' => $code,
                'name' => $name,
                'type' => (string) ($keep['type'] ?? $slots[$slot]['type']),
                'enabled' => true,
                'source_column' => $code,
            ];
            $out[] = $name;
        }

        $formulas = $this->formulas($step, $slots, $out, $flowName, $notes);

        if ($formulas === null) {
            return null;
        }

        if ($selected === [] && $formulas === []) {
            $notes[] = $this->note('data_flow.clean_empty', "数据流「{$flowName}」的列设置一列都没留下。");

            return null;
        }

        return [
            'node_type' => 'field',
            'name' => (string) ($step['name'] ?? '列设置'),
            'config' => ['selected_fields' => $selected, 'formula_fields' => $formulas],
            'columns' => $out,
        ];
    }

    /**
     * 指标计算节点：分组之后再算比率。
     *
     * 和列设置是同一种节点，区别只在它把上游的列原样带下来（比率要和分子分母
     * 摆在一张表里才有意义），所以 keep 是隐式的。
     *
     * @return array{node_type: string, name: string, config: array, columns: list<string>}|null
     */
    private function deriveNode(array $step, array $slots, array $columns, string $flowName, array &$notes): ?array
    {
        if ($columns === []) {
            $notes[] = $this->note('data_flow.derive_no_upstream', "数据流「{$flowName}」的指标计算节点上游一列都没有。");

            return null;
        }

        $selected = [];

        foreach ($columns as $column) {
            $selected[] = [
                'field_code' => $column,
                'name' => $column,
                'type' => 'string',
                'enabled' => true,
                'source_column' => $column,
            ];
        }

        $out = $columns;
        $formulas = $this->formulas($step, $slots, $out, $flowName, $notes);

        if ($formulas === null || $formulas === []) {
            $notes[] = $this->note('data_flow.derive_empty', "数据流「{$flowName}」的指标计算节点没有可算的公式。");

            return null;
        }

        return [
            'node_type' => 'field',
            'name' => (string) ($step['name'] ?? '指标计算'),
            'config' => ['selected_fields' => $selected, 'formula_fields' => $formulas],
            'columns' => $out,
        ];
    }

    /**
     * 公式列。
     *
     * 表达式里的 {{slot}} 换成字段 code —— 清洗节点求值时上游原始行还在上下文里，
     * 按 code 引用比按刚改完的列名引用稳：列名改了公式就哑了，code 不会。
     * 分组之后没有原始行，那时只能按列名引用，所以 derive 里的公式直接写列名。
     *
     * @param  list<string>  $out  已产出的列名，公式列会追加进去
     * @return list<array>|null
     */
    private function formulas(array $step, array $slots, array &$out, string $flowName, array &$notes): ?array
    {
        $formulas = [];

        foreach ((array) ($step['formulas'] ?? []) as $formula) {
            if (! is_array($formula)) {
                continue;
            }

            $name = trim((string) ($formula['name'] ?? ''));
            $expression = trim((string) ($formula['expression'] ?? ''));

            if ($name === '' || $expression === '') {
                $notes[] = $this->note('data_flow.formula_incomplete', "数据流「{$flowName}」有一列公式缺名称或表达式。");

                return null;
            }

            if (in_array($name, $out, true)) {
                $notes[] = $this->note('data_flow.column_duplicate', "数据流「{$flowName}」的公式列「{$name}」和已有的列重名。");

                return null;
            }

            $resolved = $this->resolvePlaceholders($expression, $slots, $flowName, $notes);

            if ($resolved === null) {
                return null;
            }

            $formulas[] = [
                'name' => $name,
                'type' => (string) ($formula['type'] ?? 'string'),
                // DATEDIFF / TODAY 平台求值器不认（整段按 0 算），换成能算的写法，见 PlatformFormula
                'expression' => self::quoteBareNumericBranches(PlatformFormula::rewrite($resolved)),
            ];
            $out[] = $name;
        }

        return $formulas;
    }

    /**
     * 把 IF/IFS 分支位上的裸数字（IF(x,1,0)）改成带引号的 '1'/'0'。
     *
     * 数据工厂的 CleanFormulaEvaluator::evalGeneric 对裸数字分支会走到一条正则写坏的分支
     * （字符类里的 "/" 没转义），HTTP 环境下 warning 变成 ErrorException，
     * 导致发布校验「输出字段无法从上游推导」、运行直接失败。清洗节点最终会按列类型 cast，
     * 所以 '1' 和 1 的结果一致。条件位不动，嵌套函数递归处理。
     */
    public static function quoteBareNumericBranches(string $expression): string
    {
        $expr = trim($expression);
        if ($expr === '' || ! preg_match('/^([A-Za-z_]+)\s*\(/', $expr, $m)) {
            return $expr;
        }
        if (! str_ends_with($expr, ')')) {
            return $expr;
        }
        $fn = strtoupper($m[1]);
        $open = strpos($expr, '(');
        $inner = substr($expr, $open + 1, -1);
        if (! self::isBalanced($inner)) {
            return $expr;
        }
        $parts = self::splitTopLevelComma($inner);
        $isValueSlot = static function (int $i) use ($fn, $parts): bool {
            if ($fn === 'IF') {
                return $i === 1 || $i === 2;
            }
            if ($fn === 'IFS') {
                return $i % 2 === 1;
            }

            return false;
        };
        foreach ($parts as $i => $part) {
            $t = trim($part);
            if ($isValueSlot($i) && preg_match('/^-?\d+(\.\d+)?$/', $t)) {
                $parts[$i] = "'{$t}'";
            } else {
                $parts[$i] = self::quoteBareNumericBranches($t);
            }
        }

        return substr($expr, 0, $open + 1).implode(',', $parts).')';
    }

    private static function isBalanced(string $s): bool
    {
        $depth = 0;
        $quote = null;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($quote !== null) {
                if ($c === $quote) {
                    $quote = null;
                }

                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
                if ($depth < 0) {
                    return false;
                }
            }
        }

        return $depth === 0 && $quote === null;
    }

    /** @return list<string> */
    private static function splitTopLevelComma(string $s): array
    {
        $parts = [];
        $buf = '';
        $depth = 0;
        $quote = null;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($quote !== null) {
                $buf .= $c;
                if ($c === $quote) {
                    $quote = null;
                }

                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
                $buf .= $c;
            } elseif ($c === '(') {
                $depth++;
                $buf .= $c;
            } elseif ($c === ')') {
                $depth--;
                $buf .= $c;
            } elseif ($c === ',' && $depth === 0) {
                $parts[] = $buf;
                $buf = '';
            } else {
                $buf .= $c;
            }
        }
        $parts[] = $buf;

        return $parts;
    }

    private function resolvePlaceholders(string $expression, array $slots, string $flowName, array &$notes): ?string
    {
        $missing = null;

        $resolved = preg_replace_callback(
            '/\{\{\s*([a-z0-9_]+)\s*\}\}/i',
            static function (array $m) use ($slots, &$missing): string {
                $slot = $m[1];

                if (! isset($slots[$slot])) {
                    $missing = $slot;

                    return $m[0];
                }

                return $slots[$slot]['code'];
            },
            $expression,
        );

        if ($missing !== null) {
            $notes[] = $this->note('data_flow.formula_slot_unmapped', "数据流「{$flowName}」的公式引用了未定义的 slot「{$missing}」。");

            return null;
        }

        return (string) $resolved;
    }

    /**
     * @return array{node_type: string, name: string, config: array, columns: list<string>}|null
     */
    private function rowFilterNode(array $step, array $columns, string $flowName, array &$notes): ?array
    {
        $conditions = [];

        foreach ((array) ($step['conditions'] ?? []) as $condition) {
            if (! is_array($condition)) {
                continue;
            }

            $column = (string) ($condition['column'] ?? '');
            $operator = trim((string) ($condition['operator'] ?? ''));

            // LIKE / IN / IS NULL 这些词形运算符大小写都认，符号形的原样留着
            if (preg_match('/[a-z]/i', $operator) === 1) {
                $operator = strtoupper($operator);
            }

            if (! in_array($column, $columns, true)) {
                $notes[] = $this->note('data_flow.filter_column_missing', "数据流「{$flowName}」的筛选条件引用了上游没有的列「{$column}」。");

                return null;
            }

            if (! in_array($operator, self::FILTER_OPS, true)) {
                $notes[] = $this->note('data_flow.filter_operator', "数据流「{$flowName}」的筛选条件用了不支持的运算符「{$operator}」。");

                return null;
            }

            $conditions[] = [
                'fieldCode' => $column,
                'fieldName' => $column,
                'operator' => $operator,
                'value' => (string) ($condition['value'] ?? ''),
            ];
        }

        if ($conditions === []) {
            $notes[] = $this->note('data_flow.filter_empty', "数据流「{$flowName}」的筛选节点一条条件都没有。");

            return null;
        }

        return [
            'node_type' => 'row_filter',
            'name' => (string) ($step['name'] ?? '筛选'),
            'config' => [
                'row_filter_logic' => strtoupper((string) ($step['logic'] ?? 'AND')) === 'OR' ? 'OR' : 'AND',
                'row_filter_conditions' => $conditions,
            ],
            // 筛选只过滤行，列结构不变
            'columns' => $columns,
        ];
    }

    /**
     * @return array{node_type: string, name: string, config: array, columns: list<string>}|null
     */
    private function aggregateNode(array $step, array $columns, string $flowName, array &$notes): ?array
    {
        $groups = [];
        $out = [];

        foreach ((array) ($step['group'] ?? []) as $index => $group) {
            if (! is_array($group)) {
                continue;
            }

            $column = (string) ($group['column'] ?? '');

            if (! in_array($column, $columns, true)) {
                $notes[] = $this->note('data_flow.group_column_missing', "数据流「{$flowName}」按上游没有的列「{$column}」分组。");

                return null;
            }

            $groups[] = [
                'fieldCode' => $column,
                'fieldName' => $column,
                'fieldType' => (string) ($group['type'] ?? 'string'),
                'sortOrder' => $index,
            ];
            $out[] = $column;
        }

        $metrics = [];
        $aliases = [];

        foreach ((array) ($step['metrics'] ?? []) as $index => $metric) {
            if (! is_array($metric)) {
                continue;
            }

            $column = (string) ($metric['column'] ?? '');
            $func = strtolower(trim((string) ($metric['func'] ?? 'count')));
            $alias = (string) ($metric['as'] ?? '');
            $type = strtolower((string) ($metric['type'] ?? 'string'));

            if (! in_array($column, $columns, true)) {
                $notes[] = $this->note('data_flow.metric_column_missing', "数据流「{$flowName}」对上游没有的列「{$column}」做聚合。");

                return null;
            }

            if (! in_array($func, self::AGG_FUNCS, true)) {
                $notes[] = $this->note('data_flow.metric_func', "数据流「{$flowName}」用了不支持的聚合函数「{$func}」。");

                return null;
            }

            if (in_array($func, self::NUMERIC_FUNCS, true) && ! in_array($type, self::NUMERIC_TYPES, true)) {
                $notes[] = $this->note('data_flow.metric_not_numeric', "数据流「{$flowName}」对非数值列「{$column}」用了 {$func}。");

                return null;
            }

            if ($alias === '' || in_array($alias, $out, true)) {
                $notes[] = $this->note('data_flow.metric_alias', "数据流「{$flowName}」的聚合指标缺别名或别名和已有列重名。");

                return null;
            }

            $aliasCode = 'm_'.$index;
            $aliases[$aliasCode] = true;

            $metrics[] = [
                'fieldCode' => $column,
                'fieldName' => $column,
                'fieldType' => $type,
                'aggregateFunc' => $func,
                'aliasCode' => $aliasCode,
                'aliasName' => $alias,
                'sortOrder' => $index,
            ];
            $out[] = $alias;
        }

        if ($groups === [] && $metrics === []) {
            $notes[] = $this->note('data_flow.aggregate_empty', "数据流「{$flowName}」的分组节点既没有分组字段也没有指标。");

            return null;
        }

        return [
            'node_type' => 'aggregate',
            'name' => (string) ($step['name'] ?? '分组'),
            'config' => ['groupFields' => $groups, 'metrics' => $metrics],
            'columns' => $out,
        ];
    }

    private function node(string $clientId, string $type, string $name, int $index, array $config): array
    {
        return [
            'client_id' => $clientId,
            'type' => $type,
            'name' => $name,
            'pos_x' => 80 + $index * self::NODE_GAP_X,
            'pos_y' => self::NODE_Y,
            'config' => $config,
        ];
    }

    private function note(string $code, string $message): array
    {
        return ['level' => ValidationIssue::WARNING, 'code' => $code, 'message' => $message];
    }

    // ---------- 逐节点自检 ----------

    private static function validateNode(array $node, string $flowName): ValidationResult
    {
        $result = new ValidationResult;
        $type = (string) ($node['type'] ?? '');
        $name = (string) ($node['name'] ?? $type);
        $config = is_array($node['config'] ?? null) ? $node['config'] : [];

        if ($type === 'input' && trim((string) ($config['dataset_code'] ?? '')) === '') {
            $result->add(ValidationIssue::error('data_flow.input_no_source', "数据流「{$flowName}」的输入节点没有数据源。"));
        }

        if ($type === 'output' && trim((string) ($config['output_dataset_name'] ?? '')) === '') {
            $result->add(ValidationIssue::error('data_flow.output_no_dataset', "数据流「{$flowName}」的输出节点没有数据集名称。"));
        }

        if ($type === 'field' || $type === 'filter') {
            $selected = is_array($config['selected_fields'] ?? null) ? $config['selected_fields'] : [];
            $formulas = is_array($config['formula_fields'] ?? null) ? $config['formula_fields'] : [];

            if ($selected === [] && $formulas === []) {
                $result->add(ValidationIssue::error('data_flow.clean_empty', "数据流「{$flowName}」的节点「{$name}」一列都没选。"));
            }

            $seen = [];

            foreach ([...$selected, ...$formulas] as $column) {
                $columnName = trim((string) ($column['name'] ?? ''));

                if ($columnName === '') {
                    $result->add(ValidationIssue::error('data_flow.column_unnamed', "数据流「{$flowName}」的节点「{$name}」有列没有名称。"));

                    continue;
                }

                if (isset($seen[$columnName])) {
                    $result->add(ValidationIssue::error('data_flow.column_duplicate', "数据流「{$flowName}」的节点「{$name}」里「{$columnName}」重复。"));
                }

                $seen[$columnName] = true;
            }
        }

        if ($type === 'row_filter') {
            $conditions = is_array($config['row_filter_conditions'] ?? null) ? $config['row_filter_conditions'] : [];

            if ($conditions === []) {
                $result->add(ValidationIssue::error('data_flow.filter_empty', "数据流「{$flowName}」的筛选节点「{$name}」没有条件。"));
            }

            foreach ($conditions as $condition) {
                $operator = (string) ($condition['operator'] ?? '');

                if (! in_array($operator, self::FILTER_OPS, true)) {
                    $result->add(ValidationIssue::error('data_flow.filter_operator', "数据流「{$flowName}」的筛选节点「{$name}」用了不支持的运算符「{$operator}」。"));
                }
            }
        }

        if ($type === 'aggregate') {
            $groups = is_array($config['groupFields'] ?? null) ? $config['groupFields'] : [];
            $metrics = is_array($config['metrics'] ?? null) ? $config['metrics'] : [];

            if ($groups === [] && $metrics === []) {
                $result->add(ValidationIssue::error('data_flow.aggregate_empty', "数据流「{$flowName}」的分组节点「{$name}」没有分组字段也没有指标。"));
            }

            $aliases = [];

            foreach ($metrics as $metric) {
                $func = strtolower((string) ($metric['aggregateFunc'] ?? ''));
                $aliasCode = (string) ($metric['aliasCode'] ?? '');
                $aliasName = (string) ($metric['aliasName'] ?? '');
                $fieldType = strtolower((string) ($metric['fieldType'] ?? 'string'));

                if (! in_array($func, self::AGG_FUNCS, true)) {
                    $result->add(ValidationIssue::error('data_flow.metric_func', "数据流「{$flowName}」的指标用了不支持的聚合函数「{$func}」。"));
                }

                if ($aliasCode === '' || $aliasName === '' || isset($aliases[$aliasCode])) {
                    $result->add(ValidationIssue::error('data_flow.metric_alias', "数据流「{$flowName}」的指标别名缺失或重复。"));
                }

                if (in_array($func, self::NUMERIC_FUNCS, true) && ! in_array($fieldType, self::NUMERIC_TYPES, true)) {
                    $result->add(ValidationIssue::error('data_flow.metric_not_numeric', "数据流「{$flowName}」对非数值列「{$aliasName}」用了 {$func}。"));
                }

                $aliases[$aliasCode] = true;
            }
        }

        return $result;
    }
}
