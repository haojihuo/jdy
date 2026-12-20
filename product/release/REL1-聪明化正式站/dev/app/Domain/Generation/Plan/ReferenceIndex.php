<?php

namespace App\Domain\Generation\Plan;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 引用索引（契约 43 · 3）：从一份蓝图里列出「谁用了谁」。纯函数，不连网。
 *
 * 一条边：user（用的一方）→ target（被用的一方）。字段一律用字段 id；报表、打印按 code 引用的先用 code_to_id 换成 id，
 * 选择数据的显示字段按标签引用的按对方单字段标签折叠匹配；换不出的进 unresolved（不丢）。
 *
 * 边的 id = e_ + sha1(kind|user.*|target.*) 前 6 位：同一条关系在改前、改后两份索引里 id 相同。
 * 报表在索引里当一张「单据」出现，key 为 df:<pattern_code>；看板用它的栏目 key。
 */
final class ReferenceIndex
{
    /** 跨单据、需要画线的 kind */
    public const CROSS_KINDS = ['select_data', 'carry', 'display', 'data_flow_source', 'data_flow_field', 'dashboard', 'doc_rule'];

    public const DF_PREFIX = 'df:';

    /** @return array{edges: list<array>, forms: array<string, array>, code_to_id: array<string, array<string, string>>, unresolved: list<array>} */
    public static function of(Blueprint $bp): array
    {
        $edges = [];
        $unresolved = [];
        $forms = [];
        $codeToId = [];
        $names = [];

        foreach ($bp->columns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $type = (string) ($column['node_type'] ?? '');
            if ($key === '' || $type === 'group') {
                continue;
            }
            $forms[$key] = ['name' => (string) ($column['name'] ?? $key), 'node_type' => $type];
            $names[$key] = (string) ($column['name'] ?? $key);
        }

        foreach ($bp->dataFlows() as $flow) {
            $code = (string) ($flow['pattern_code'] ?? '');
            if ($code !== '') {
                $forms[self::DF_PREFIX.$code] = ['name' => (string) ($flow['name'] ?? $code), 'node_type' => 'report'];
            }
        }

        // 各单据的字段索引
        $fieldsByForm = [];
        foreach ($bp->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $fields = $bp->fields($key);
            $fieldsByForm[$key] = $fields;
            foreach ($fields as $f) {
                $code = (string) ($f['code'] ?? '');
                if ($code !== '' && isset($f['id'])) {
                    $codeToId[$key][$code] = (string) $f['id'];
                }
            }
        }

        $add = static function (array $edge) use (&$edges): void {
            $edge['id'] = self::edgeId($edge);
            $edges[$edge['id']] = $edge;
        };

        // ---- 字段：选择数据 / 带入 / 显示 / 子表 / 公式 ----
        foreach ($fieldsByForm as $formKey => $fields) {
            $byId = [];
            foreach ($fields as $f) {
                $byId[(string) ($f['id'] ?? '')] = $f;
            }
            $refNames = self::formulaRefNames($fields);

            foreach ($fields as $f) {
                $fid = (string) ($f['id'] ?? '');
                if ($fid === '') {
                    continue;
                }
                $label = (string) ($f['label'] ?? '');
                $settings = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];

                $parent = $f['parentId'] ?? null;
                if (is_string($parent) && $parent !== '' && isset($byId[$parent])) {
                    $add(self::make('subform', $formKey, $fid, $formKey, $parent, null,
                        '「'.$label.'」是明细「'.(string) ($byId[$parent]['label'] ?? '').'」里的一列'));
                }

                if (($f['type'] ?? '') === 'select_data') {
                    $target = (string) ($settings['__targetFormKey'] ?? '');
                    if ($target === '') {
                        $unresolved[] = ['where' => 'field:'.$formKey.'.'.$fid, 'what' => '「'.$label.'」没有指定从哪张单里选'];
                    } else {
                        $tName = $names[$target] ?? $target;
                        $add(self::make('select_data', $formKey, $fid, $target, null, null,
                            ($names[$formKey] ?? $formKey).'的「'.$label.'」从'.$tName.'里选'));
                        $targetFields = $fieldsByForm[$target] ?? [];
                        $targetById = [];
                        foreach ($targetFields as $tf) {
                            $targetById[(string) ($tf['id'] ?? '')] = $tf;
                        }

                        foreach (is_array($settings['mappingRules'] ?? null) ? $settings['mappingRules'] : [] as $rule) {
                            if (! is_array($rule)) {
                                continue;
                            }
                            $src = (string) ($rule['sourceFieldId'] ?? '');
                            $dst = (string) ($rule['targetFieldId'] ?? '');
                            if ($src === '' || $dst === '') {
                                continue;
                            }
                            $dstLabel = (string) ($byId[$dst]['label'] ?? $rule['targetFieldLabel'] ?? '');
                            $srcLabel = (string) ($targetById[$src]['label'] ?? $rule['sourceDisplayPath'] ?? '');
                            $add(self::make('carry', $formKey, $dst, $target, $src, ['form' => $formKey, 'field' => $fid],
                                ($names[$formKey] ?? $formKey).'的「'.$dstLabel.'」从'.$tName.'的「'.$srcLabel.'」带过来'));
                        }

                        foreach (is_array($settings['selectedDisplayFields'] ?? null) ? $settings['selectedDisplayFields'] : [] as $wanted) {
                            $wanted = is_array($wanted) ? (string) ($wanted['label'] ?? $wanted['fieldLabel'] ?? '') : (string) $wanted;
                            $hit = self::byLabel($targetFields, $wanted);
                            if ($hit === null) {
                                $unresolved[] = ['where' => 'field:'.$formKey.'.'.$fid, 'what' => '选的时候显示的「'.$wanted.'」在'.$tName.'里找不到'];

                                continue;
                            }
                            $add(self::make('display', $formKey, $fid, $target, $hit, ['form' => $formKey, 'field' => $fid],
                                '在'.($names[$formKey] ?? $formKey).'选'.$tName.'时显示「'.$wanted.'」'));
                        }
                    }
                }

                if (($settings['defaultMode'] ?? null) === 'formula') {
                    $text = (string) ($settings['defaultFormulaText'] ?? '');
                    if (preg_match_all('/\[([^\[\]]+)\]/u', $text, $m) > 0) {
                        foreach (array_unique($m[1]) as $token) {
                            $ref = $refNames[$token] ?? null;
                            if ($ref === null) {
                                $unresolved[] = ['where' => 'field:'.$formKey.'.'.$fid, 'what' => '「'.$label.'」的公式用到的「'.$token.'」找不到'];

                                continue;
                            }
                            if ($ref !== $fid) {
                                $add(self::make('formula', $formKey, $fid, $formKey, $ref, null,
                                    '「'.$label.'」按「'.(string) ($byId[$ref]['label'] ?? $token).'」自动计算'));
                            }
                        }
                    }
                }
            }
        }

        // ---- 审批流 ----
        foreach ($bp->approvalFlows() as $flow) {
            $formKey = (string) ($flow['__columnKey'] ?? '');
            if ($formKey === '') {
                continue;
            }
            $nodes = is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : [];
            self::walkApproval($nodes, $formKey, $names, $fieldsByForm[$formKey] ?? [], $add);
        }

        // ---- 报表（数据工厂） ----
        foreach ($bp->dataFlows() as $flow) {
            $code = (string) ($flow['pattern_code'] ?? '');
            if ($code === '') {
                continue;
            }
            $dfKey = self::DF_PREFIX.$code;
            $dfName = (string) ($flow['name'] ?? $code);
            $sources = [];
            $source = (string) ($flow['__columnKey'] ?? '');
            if ($source !== '') {
                $sources[$source] = true;
            }
            $nodes = is_array($flow['data']['nodes'] ?? null) ? $flow['data']['nodes'] : [];
            foreach ($nodes as $node) {
                $ds = (string) ($node['config']['dataset_code'] ?? '');
                if (preg_match('/^\{\{cube:([^}]+)\}\}$/', $ds, $m) === 1) {
                    $sources[$m[1]] = true;
                }
            }
            foreach (array_keys($sources) as $src) {
                $add(self::make('data_flow_source', $dfKey, null, (string) $src, null, null,
                    '「'.$dfName.'」按'.($names[$src] ?? $src).'统计', ['data_flow' => $code]));
            }
            $main = $source !== '' ? $source : (string) (array_key_first($sources) ?? '');
            $codes = $codeToId[$main] ?? [];
            $seen = [];
            foreach ($nodes as $node) {
                $config = is_array($node['config'] ?? null) ? $node['config'] : [];
                if (($node['type'] ?? '') === 'input') {
                    foreach (is_array($config['select_field_codes'] ?? null) ? $config['select_field_codes'] : [] as $c) {
                        $c = (string) $c;
                        if (! isset($codes[$c])) {
                            $unresolved[] = ['where' => 'data_flow:'.$code, 'what' => '字段 code '.$c.' 在'.($names[$main] ?? $main).'里找不到'];

                            continue;
                        }
                        $seen[$codes[$c]] = true;
                    }
                }
                // 后续节点按 code 引用的列：只认得上是字段 code 的（其余是中间列名）
                array_walk_recursive($config, static function ($v, $k) use ($codes, &$seen): void {
                    if (in_array($k, ['field_code', 'source_column'], true) && is_string($v) && isset($codes[$v])) {
                        $seen[$codes[$v]] = true;
                    }
                });
            }
            foreach (array_keys($seen) as $fid) {
                $add(self::make('data_flow_field', $dfKey, null, $main, (string) $fid, null,
                    '「'.$dfName.'」用到'.($names[$main] ?? $main).'的一项', ['data_flow' => $code]));
            }
        }

        // ---- 打印模板（按 code 绑定） ----
        foreach ($bp->printTemplates() as $tpl) {
            $formKey = (string) ($tpl['__columnKey'] ?? '');
            $name = (string) ($tpl['name'] ?? '打印模板');
            if ($formKey === '') {
                continue;
            }
            $codes = $codeToId[$formKey] ?? [];
            $bindings = [];
            self::collectBindings(is_array($tpl['data'] ?? null) ? $tpl['data'] : [], $bindings);
            foreach ($bindings as $b) {
                $c = (string) ($b['fieldCode'] ?? '');
                if ($c === '') {
                    continue;
                }
                if (! isset($codes[$c])) {
                    $unresolved[] = ['where' => 'print:'.$formKey.':'.$name, 'what' => '打印样式「'.$name.'」里的「'.(string) ($b['fieldLabel'] ?? $c).'」在'.($names[$formKey] ?? '单据').'里找不到'];

                    continue;
                }
                $add(self::make('print_field', $formKey, null, $formKey, $codes[$c], null,
                    '打印样式「'.$name.'」用到「'.(string) ($b['fieldLabel'] ?? '').'」', ['print' => $name]));
            }
        }

        // ---- 看板 ----
        foreach ($bp->dashboards() as $dash) {
            $dashKey = (string) ($dash['__columnKey'] ?? '');
            if ($dashKey === '') {
                continue;
            }
            $widgets = is_array($dash['widgets'] ?? null) ? $dash['widgets'] : [];
            foreach ($widgets as $w) {
                if (! is_array($w)) {
                    continue;
                }
                $flowCode = (string) ($w['pattern_code'] ?? $w['data_flow'] ?? '');
                if ($flowCode !== '') {
                    $add(self::make('dashboard', $dashKey, null, self::DF_PREFIX.$flowCode, null, null, '看板用到报表「'.$flowCode.'」'));

                    continue;
                }
                $col = (string) ($w['column_key'] ?? '');
                if ($col === '') {
                    continue;
                }
                $mc = (string) ($w['metric']['code'] ?? '');
                $fid = $mc !== '' ? ($codeToId[$col][$mc] ?? null) : null;
                if ($mc !== '' && $fid === null) {
                    $unresolved[] = ['where' => 'dashboard:'.$dashKey, 'what' => '看板指标用到的 code '.$mc.' 在'.($names[$col] ?? $col).'里找不到'];
                }
                $add(self::make('dashboard', $dashKey, null, $col, $fid, null, '看板用到'.($names[$col] ?? $col).'的数据'));
            }
        }

        // ---- R2 单据生成规则：生成出来的那张（user）用了来源单据（target）的哪几项 ----
        $docRulesUnready = [];
        foreach (\App\Domain\Generation\DocRules\DocRules::all($bp) as $rule) {
            $source = (string) ($rule['source'] ?? '');
            $target = (string) ($rule['target'] ?? '');
            if (! isset($forms[$source], $forms[$target]) || $source === $target) {
                continue;
            }
            // 还没配上的不画成连上了：原型里另画一条「还没配上」（PlanPreview）
            if (is_array($rule['missing'] ?? null) && $rule['missing'] !== []) {
                $norm = \App\Domain\Generation\DocRules\DocRules::normalize($bp, $rule);
                $docRulesUnready[] = ['source' => $source, 'target' => $target, 'text' => \App\Domain\Generation\DocRules\DocRules::missingText($bp, $norm)];

                continue;
            }
            foreach (self::docRuleEdges($source, $target, $rule, $names[$source] ?? $source, $names[$target] ?? $target) as $edge) {
                $add($edge);
            }
        }

        return [
            'edges' => array_values($edges),
            'forms' => $forms,
            'code_to_id' => $codeToId,
            'unresolved' => array_values(array_unique($unresolved, SORT_REGULAR)),
            'doc_rules_unready' => $docRulesUnready,
        ];
    }

    /**
     * 把平台读回的边并进来（source = platform）。同 id 的以蓝图为准。
     *
     * @param  list<array>  $platformEdges
     */
    public static function merge(array $index, array $platformEdges): array
    {
        $byId = [];
        foreach ($index['edges'] ?? [] as $e) {
            $byId[$e['id']] = $e;
        }
        foreach ($platformEdges as $e) {
            if (! is_array($e) || ! isset($e['kind'], $e['user'], $e['target'])) {
                continue;
            }
            $e['source'] = 'platform';
            $e['id'] = $e['id'] ?? self::edgeId($e);
            $byId[$e['id']] ??= $e;
        }
        $index['edges'] = array_values($byId);

        return $index;
    }

    /** 谁用了它（target 是它的边）。$fieldId = null 表示整张单 @return list<array> */
    public static function usersOf(array $index, string $formKey, ?string $fieldId): array
    {
        return array_values(array_filter($index['edges'] ?? [], static fn (array $e): bool => ($e['target']['form'] ?? null) === $formKey
            && ($fieldId === null || ($e['target']['field'] ?? null) === $fieldId)));
    }

    /** 它用了谁（user 是它的边） @return list<array> */
    public static function targetsOf(array $index, string $formKey, ?string $fieldId): array
    {
        return array_values(array_filter($index['edges'] ?? [], static fn (array $e): bool => ($e['user']['form'] ?? null) === $formKey
            && ($fieldId === null || ($e['user']['field'] ?? null) === $fieldId)));
    }

    public static function edgeId(array $edge): string
    {
        $u = $edge['user'] ?? [];
        $t = $edge['target'] ?? [];
        $raw = implode('|', [
            (string) ($edge['kind'] ?? ''),
            (string) ($u['form'] ?? ''), (string) ($u['field'] ?? ''), (string) ($u['node'] ?? ''), (string) ($u['data_flow'] ?? ''), (string) ($u['print'] ?? ''),
            (string) ($t['form'] ?? ''), (string) ($t['field'] ?? ''),
        ]);

        return 'e_'.substr(sha1($raw), 0, 6);
    }

    /**
     * 一条单据生成规则的边（蓝图里的、平台上读回的同一套）：整条规则一条，再加每处用到的来源项一条
     * （带过去的项、整张明细的列、生成条件、按行生成的明细、回写的项）。来源项删了 → 这条规则「会失效」。
     *
     * @param  array<string, mixed>  $rule  {mappings, subforms, conditions, writebacks, split, row_subform}（蓝图形状；平台的 config 先换成这个形状）
     * @return list<array>
     */
    public static function docRuleEdges(string $source, string $target, array $rule, string $sourceName, string $targetName): array
    {
        $label = $sourceName.'自动生成'.$targetName;
        $out = [self::make('doc_rule', $target, null, $source, null, null, $label)];

        foreach (is_array($rule['mappings'] ?? null) ? $rule['mappings'] : [] as $m) {
            $from = is_array($m) && in_array($m['source']['kind'] ?? '', ['root', 'row'], true) ? (string) ($m['source']['field'] ?? '') : '';
            if ($from !== '' && (string) ($m['target'] ?? '') !== '') {
                $out[] = self::make('doc_rule', $target, (string) $m['target'], $source, $from, null, $label.'时带过去');
            }
        }
        foreach (is_array($rule['subforms'] ?? null) ? $rule['subforms'] : [] as $sub) {
            foreach (is_array($sub['columns'] ?? null) ? $sub['columns'] : [] as $c) {
                if ((string) ($c['target'] ?? '') !== '' && (string) ($c['source'] ?? '') !== '') {
                    $out[] = self::make('doc_rule', $target, (string) $c['target'], $source, (string) $c['source'], null, $label.'时明细带过去');
                }
            }
        }
        foreach (is_array($rule['conditions'] ?? null) ? $rule['conditions'] : [] as $c) {
            if (is_array($c) && (string) ($c['field'] ?? '') !== '') {
                $out[] = self::make('doc_rule', $target, null, $source, (string) $c['field'], null, $label.'的生成条件');
            }
        }
        if (($rule['split'] ?? '') === 'row' && (string) ($rule['row_subform'] ?? '') !== '') {
            $out[] = self::make('doc_rule', $target, null, $source, (string) $rule['row_subform'], null, $label.'（明细每行一张）');
        }
        foreach (is_array($rule['writebacks'] ?? null) ? $rule['writebacks'] : [] as $w) {
            foreach (is_array($w['sets'] ?? null) ? $w['sets'] : [] as $set) {
                if ((string) ($set['field'] ?? '') !== '') {
                    $out[] = self::make('doc_rule', $target, null, $source, (string) $set['field'], null, $label.'后回写');
                }
            }
        }

        return $out;
    }

    // ---------- 内部 ----------

    private static function make(string $kind, string $userForm, ?string $userField, string $targetForm, ?string $targetField, ?array $via, string $label, array $extra = []): array
    {
        return [
            'kind' => $kind,
            'cross_form' => $userForm !== $targetForm,
            'user' => ['form' => $userForm, 'field' => $userField, 'node' => $extra['node'] ?? null, 'data_flow' => $extra['data_flow'] ?? null, 'print' => $extra['print'] ?? null],
            'target' => ['form' => $targetForm, 'field' => $targetField],
            'via' => $via,
            'source' => 'blueprint',
            'label' => $label,
        ];
    }

    /** @param list<array> $nodes */
    private static function walkApproval(array $nodes, string $formKey, array $names, array $fields, callable $add): void
    {
        $labels = [];
        foreach ($fields as $f) {
            $labels[(string) ($f['id'] ?? '')] = (string) ($f['label'] ?? '');
        }
        $walk = function (array $nodes) use (&$walk, $formKey, $labels, $add): void {
            foreach ($nodes as $node) {
                if (! is_array($node)) {
                    continue;
                }
                $nid = (string) ($node['id'] ?? '');
                $nname = (string) ($node['name'] ?? '审批');
                foreach (is_array($node['fields'] ?? null) ? $node['fields'] : [] as $perm) {
                    $fid = (string) ($perm['fieldId'] ?? '');
                    if ($fid !== '') {
                        $add(self::make('approval_field_perm', $formKey, null, $formKey, $fid, null,
                            '审批「'.$nname.'」这一步对「'.($labels[$fid] ?? '').'」的设置', ['node' => $nid]));
                    }
                }
                $member = (string) ($node['approver']['memberFieldId'] ?? '');
                if ($member !== '') {
                    $add(self::make('approval_member', $formKey, null, $formKey, $member, null,
                        '审批「'.$nname.'」的审批人取自「'.($labels[$member] ?? '').'」', ['node' => $nid]));
                }
                foreach (is_array($node['branches'] ?? null) ? $node['branches'] : [] as $branch) {
                    $bid = (string) ($branch['id'] ?? $nid);
                    foreach (is_array($branch['condition']['rules'] ?? null) ? $branch['condition']['rules'] : [] as $rule) {
                        $fid = (string) ($rule['fieldId'] ?? '');
                        if ($fid !== '') {
                            $add(self::make('approval_condition', $formKey, null, $formKey, $fid, null,
                                '审批分支「'.(string) ($branch['name'] ?? '').'」按「'.($labels[$fid] ?? '').'」判断', ['node' => $bid]));
                        }
                    }
                    $walk(is_array($branch['children'] ?? null) ? $branch['children'] : []);
                }
                if (is_array($node['children'] ?? null)) {
                    $walk($node['children']);
                }
            }
        };
        $walk($nodes);
    }

    /** 公式里的写法（[标签] / [子表-列]）→ 字段 id，和 FormulaNormalizer 一致 @return array<string, string> */
    private static function formulaRefNames(array $fields): array
    {
        $labelById = [];
        foreach ($fields as $f) {
            $labelById[(string) ($f['id'] ?? '')] = (string) ($f['label'] ?? '');
        }
        $out = [];
        foreach ($fields as $f) {
            $id = (string) ($f['id'] ?? '');
            $label = (string) ($f['label'] ?? '');
            $parent = $f['parentId'] ?? null;
            $ref = is_string($parent) && $parent !== '' && ($labelById[$parent] ?? '') !== '' ? $labelById[$parent].'-'.$label : $label;
            if ($id !== '' && $ref !== '') {
                $out[$ref] ??= $id;
            }
            $code = (string) ($f['code'] ?? '');
            if ($id !== '' && $code !== '') {
                $out[$code] ??= $id;
            }
        }

        return $out;
    }

    private static function byLabel(array $fields, string $label): ?string
    {
        $want = self::fold($label);
        if ($want === '') {
            return null;
        }
        foreach ($fields as $f) {
            if (($f['parentId'] ?? null) === null && self::fold((string) ($f['label'] ?? '')) === $want) {
                return (string) ($f['id'] ?? '');
            }
        }

        return null;
    }

    public static function fold(string $s): string
    {
        return mb_strtolower(preg_replace('/[\s\p{P}]+/u', '', $s) ?? $s);
    }

    /** @param list<array> $out */
    private static function collectBindings(array $data, array &$out): void
    {
        foreach ($data as $k => $v) {
            if (! is_array($v)) {
                continue;
            }
            if (isset($v['fieldCode']) && is_string($v['fieldCode'])) {
                $out[] = $v;
            }
            self::collectBindings($v, $out);
        }
    }
}
