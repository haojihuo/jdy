<?php

namespace App\Tools\Workflow;

use App\Tools\Capabilities\TencentOcr;
use App\Tools\Definition\ParamSpec;
use App\Tools\Definition\ToolLogic;

/**
 * 把前端存的 logic.workflow 校验并规整成 WorkflowSpec。错误不抛，收集到 $errors 里一次报全；
 * 每条错误都带节点名，前端据此把红点标到节点上。
 *
 * 顺序：节点标识 / 类型 → 连线 → 成环 → 走得到 / 走得出 → 按拓扑顺序逐个节点解析（这样引用上游变量时类型已知）。
 *
 * @internal 只由 WorkflowSpec::fromArray 使用
 */
final class WorkflowParser
{
    private const KEY = '/^[a-z][a-z0-9_]{0,31}$/';

    /** 变量处理不能产出的类型（图片 / 文件的内容只在开始节点上，转一道就取不到了） */
    private const NOT_ASSIGNABLE = ['image', 'images', 'file', 'files', 'json'];

    /** @var array<string, array<string, mixed>> */
    private array $raw = [];

    /** @var array<string, string> */
    private array $types = [];

    /** @var array<string, string> */
    private array $names = [];

    /** @var list<array{from: string, to: string, port: ?string}> */
    private array $edges = [];

    /** @var array<string, array<string, true>> 节点 id → 它的所有上游节点 */
    private array $ancestors = [];

    /** @var array<string, WorkflowNode> */
    private array $nodes = [];

    /**
     * @param  list<ParamSpec>  $inputs
     * @param  list<ParamSpec>  $outputs
     */
    public function __construct(private readonly array $inputs, private readonly array $outputs) {}

    /**
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $errors
     */
    public function parse(array $raw, array &$errors): ?WorkflowSpec
    {
        $rawNodes = array_values(array_filter((array) ($raw['nodes'] ?? []), 'is_array'));
        if ($rawNodes === []) {
            $errors[] = '工作流里还没有节点';

            return null;
        }
        if (count($rawNodes) > WorkflowSpec::MAX_NODES) {
            $errors[] = '工作流最多 '.WorkflowSpec::MAX_NODES.' 个节点';
        }

        foreach ($rawNodes as $i => $n) {
            $id = trim((string) ($n['id'] ?? ''));
            $type = trim((string) ($n['type'] ?? ''));
            $name = trim((string) ($n['name'] ?? '')) ?: (WorkflowNode::DEFAULT_NAMES[$type] ?? $id);
            if (preg_match(self::KEY, $id) !== 1) {
                $errors[] = '第 '.($i + 1)." 个节点的标识「{$id}」不合法（小写字母开头，仅含小写字母 / 数字 / 下划线）";

                continue;
            }
            if (isset($this->raw[$id])) {
                $errors[] = "节点标识「{$id}」重复";

                continue;
            }
            if (! in_array($type, WorkflowSpec::NODE_TYPES, true)) {
                $errors[] = "节点「{$name}」的类型「{$type}」不支持";

                continue;
            }
            $this->raw[$id] = $n;
            $this->types[$id] = $type;
            $this->names[$id] = mb_substr($name, 0, 40);
        }

        $starts = array_keys($this->types, 'start', true);
        $ends = array_keys($this->types, 'end', true);
        if (count($starts) !== 1) {
            $errors[] = '工作流必须有且只有一个「开始」节点';
        }
        if (count($ends) !== 1) {
            $errors[] = '工作流必须有且只有一个「结束」节点';
        }
        if (count($starts) !== 1 || count($ends) !== 1) {
            return null;
        }
        [$start, $end] = [$starts[0], $ends[0]];

        $this->parseEdges((array) ($raw['edges'] ?? []), $start, $end, $errors);

        $order = $this->topologicalOrder($errors);
        if ($order === null || ! $this->checkReachable($start, $end, $errors)) {
            return null;
        }

        foreach ($order as $id) {
            $this->ancestors[$id] ??= [];
        }
        foreach ($order as $id) {
            foreach ($this->edges as $e) {
                if ($e['from'] === $id) {
                    $this->ancestors[$e['to']] += $this->ancestors[$id] + [$id => true];
                }
            }
        }

        foreach ($order as $id) {
            $this->nodes[$id] = $this->parseNode($id, $errors);
        }

        $llm = count(array_keys($this->types, 'llm', true));
        if ($llm > WorkflowSpec::MAX_LLM) {
            $errors[] = '一条工作流里最多 '.WorkflowSpec::MAX_LLM." 个大模型节点（现在 {$llm} 个）";
        }

        $inRawOrder = [];
        foreach (array_keys($this->raw) as $id) {
            $inRawOrder[$id] = $this->nodes[$id];
        }

        return new WorkflowSpec($inRawOrder, $this->edges, $order);
    }

    // ---------- 图 ----------

    /** @param  list<string>  $errors */
    private function parseEdges(array $rawEdges, string $start, string $end, array &$errors): void
    {
        $seen = [];
        foreach ($rawEdges as $e) {
            if (! is_array($e)) {
                continue;
            }
            $from = trim((string) ($e['from'] ?? ''));
            $to = trim((string) ($e['to'] ?? ''));
            if (! isset($this->types[$from], $this->types[$to])) {
                $errors[] = '有连线连到了不存在的节点';

                continue;
            }
            if ($from === $to) {
                $errors[] = "节点「{$this->names[$from]}」不能连到自己";

                continue;
            }
            if ($to === $start) {
                $errors[] = '不能把线连回「开始」节点';

                continue;
            }
            if ($from === $end) {
                $errors[] = '「结束」节点后面不能再接节点';

                continue;
            }
            $port = null;
            if ($this->types[$from] === 'condition') {
                $port = trim((string) ($e['port'] ?? ''));
                if ($port === '') {
                    $errors[] = "节点「{$this->names[$from]}」：有一条线没有说明是哪个分支";

                    continue;
                }
            }
            $k = $from.'>'.$to.'>'.($port ?? '');
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $this->edges[] = ['from' => $from, 'to' => $to, 'port' => $port];
        }
    }

    /**
     * @param  list<string>  $errors
     * @return list<string>|null 成环时 null
     */
    private function topologicalOrder(array &$errors): ?array
    {
        $indeg = array_fill_keys(array_keys($this->types), 0);
        $out = [];
        foreach ($this->edges as $e) {
            $indeg[$e['to']]++;
            $out[$e['from']][] = $e['to'];
        }
        $queue = array_keys(array_filter($indeg, static fn (int $d): bool => $d === 0));
        $order = [];
        while ($queue !== []) {
            $id = array_shift($queue);
            $order[] = $id;
            foreach ($out[$id] ?? [] as $t) {
                if (--$indeg[$t] === 0) {
                    $queue[] = $t;
                }
            }
        }
        if (count($order) < count($this->types)) {
            $loop = array_map(fn (string $id): string => '「'.$this->names[$id].'」', array_keys(array_filter($indeg, static fn (int $d): bool => $d > 0)));
            $errors[] = '连线成了环，流程会转不出来：'.implode('、', array_slice($loop, 0, 6));

            return null;
        }

        return $order;
    }

    /** @param  list<string>  $errors */
    private function checkReachable(string $start, string $end, array &$errors): bool
    {
        $forward = $this->reach($start, 'from', 'to');
        $backward = $this->reach($end, 'to', 'from');
        $ok = true;
        foreach ($this->types as $id => $_) {
            if (! isset($forward[$id])) {
                $errors[] = "节点「{$this->names[$id]}」没有接到流程里（从「开始」走不到它）";
                $ok = false;
            } elseif (! isset($backward[$id])) {
                $errors[] = $id === $start ? '「开始」节点后面还没有连到「结束」' : "节点「{$this->names[$id]}」后面没有连到「结束」";
                $ok = false;
            }
        }

        return $ok;
    }

    /** @return array<string, true> */
    private function reach(string $root, string $a, string $b): array
    {
        $seen = [$root => true];
        $stack = [$root];
        while ($stack !== []) {
            $id = array_pop($stack);
            foreach ($this->edges as $e) {
                if ($e[$a] === $id && ! isset($seen[$e[$b]])) {
                    $seen[$e[$b]] = true;
                    $stack[] = $e[$b];
                }
            }
        }

        return $seen;
    }

    // ---------- 节点 ----------

    /** @param  list<string>  $errors */
    private function parseNode(string $id, array &$errors): WorkflowNode
    {
        $n = $this->raw[$id];
        $type = $this->types[$id];
        $name = $this->names[$id];
        $pos = is_array($n['pos'] ?? null) && count($n['pos']) >= 2
            ? [round((float) array_values($n['pos'])[0]), round((float) array_values($n['pos'])[1])]
            : [0, 0];
        $where = "节点「{$name}」";
        $cfg = is_array($n['config'] ?? null) ? $n['config'] : [];

        return match ($type) {
            'start' => new WorkflowNode($id, $type, $name, $pos, $this->inputs),
            'llm' => $this->parseLlm($id, $name, $pos, $n, $cfg, $where, $errors),
            'ocr' => $this->parseOcr($id, $name, $pos, $cfg, $where, $errors),
            'knowledge' => $this->parseKnowledge($id, $name, $pos, $cfg, $where, $errors),
            'condition' => $this->parseCondition($id, $name, $pos, $n, $where, $errors),
            'transform' => $this->parseTransform($id, $name, $pos, $n, $where, $errors),
            default => $this->parseEnd($id, $name, $pos, $n, $errors),
        };
    }

    /** @param  list<string>  $errors */
    private function parseLlm(string $id, string $name, array $pos, array $n, array $cfg, string $where, array &$errors): WorkflowNode
    {
        $inputs = [];
        $keys = [];
        foreach (array_values((array) ($n['inputs'] ?? [])) as $i => $in) {
            if (! is_array($in)) {
                continue;
            }
            $key = trim((string) ($in['key'] ?? ''));
            $from = trim((string) ($in['from'] ?? ''));
            if (preg_match(self::KEY, $key) !== 1) {
                $errors[] = "{$where}：第 ".($i + 1)." 个输入变量的标识「{$key}」不合法";

                continue;
            }
            if (isset($keys[$key])) {
                $errors[] = "{$where}：输入变量「{$key}」重复";

                continue;
            }
            $keys[$key] = true;
            $spec = $this->refSpec($from, $id, [], "{$where}的输入「{$key}」", $errors);
            if ($spec === null) {
                continue;
            }
            $inputs[] = ['key' => $key, 'from' => $from, 'label' => mb_substr(trim((string) ($in['label'] ?? '')) ?: $spec->label, 0, 40)];
        }
        if ($inputs === []) {
            $errors[] = "{$where}：至少要选一个输入变量";
        }
        if (count($inputs) > 20) {
            $errors[] = "{$where}：输入变量最多 20 个";
        }

        $vars = [];
        $seen = [];
        foreach (array_values((array) ($n['outputs'] ?? [])) as $i => $p) {
            if (! is_array($p)) {
                continue;
            }
            $spec = ParamSpec::fromArray($p, "{$where}的输出 ".($i + 1), $errors, true);
            if ($spec === null) {
                continue;
            }
            if (isset($seen[$spec->key])) {
                $errors[] = "{$where}：输出项标识「{$spec->key}」重复";

                continue;
            }
            $seen[$spec->key] = true;
            $vars[] = $spec;
        }
        if ($vars === []) {
            $errors[] = "{$where}：至少要有一个输出项";
        }
        if (count($vars) > 30) {
            $errors[] = "{$where}：输出项最多 30 个";
        }

        $logicErrors = [];
        $logic = ToolLogic::fromArray(['mode' => 'prompt'] + array_diff_key($cfg, ['mode' => 1, 'workflow' => 1]), $logicErrors);
        foreach ($logicErrors as $m) {
            $errors[] = "{$where}：{$m}";
        }
        preg_match_all('/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/', $logic->template, $m);
        foreach (array_unique($m[1] ?? []) as $ref) {
            if (! isset($keys[$ref])) {
                $errors[] = "{$where}：任务说明里引用了没有选进来的变量 {{{$ref}}}";
            }
        }

        $knowledgeFrom = [];
        foreach ((array) ($cfg['knowledge_from'] ?? []) as $kid) {
            $kid = is_string($kid) ? trim($kid) : '';
            if (($this->types[$kid] ?? '') !== 'knowledge' || ! isset($this->ancestors[$id][$kid])) {
                $errors[] = "{$where}：参考资料只能取自它上游的「知识检索」节点";

                continue;
            }
            if (! in_array($kid, $knowledgeFrom, true)) {
                $knowledgeFrom[] = $kid;
            }
        }

        return new WorkflowNode($id, 'llm', $name, $pos, $vars, $inputs, $logic, ['knowledge_from' => $knowledgeFrom]);
    }

    /** @param  list<string>  $errors */
    private function parseOcr(string $id, string $name, array $pos, array $cfg, string $where, array &$errors): WorkflowNode
    {
        $template = trim((string) ($cfg['ocr_template'] ?? ''));
        $image = trim((string) ($cfg['image'] ?? ''));
        $vars = [];
        if ($template === 'id_card' || ! isset(TencentOcr::TEMPLATES[$template])) {
            $errors[] = $template === '' ? "{$where}：还没有选证照类型" : "{$where}：证照类型「{$template}」不支持";
        } else {
            foreach (TencentOcr::TEMPLATES[$template]['outputs'] as $key => [$label, $type]) {
                $item = [];
                if ($template === 'vat_invoice' && $key === 'items') {
                    foreach (TencentOcr::VAT_ITEM_COLUMNS as $ck => [$cl, $ct]) {
                        $item[] = new ParamSpec($ck, $cl, $ct);
                    }
                }
                $vars[] = new ParamSpec($key, $label, $type, item: $item);
            }
        }
        if ($image === '') {
            $errors[] = "{$where}：还没有选要识别哪张图片";
        } else {
            $spec = $this->refSpec($image, $id, [], "{$where}的图片", $errors);
            if ($spec !== null && ! $spec->isImage()) {
                $errors[] = "{$where}：要识别的必须是图片类的输入";
            }
        }

        return new WorkflowNode($id, 'ocr', $name, $pos, $vars, config: ['ocr_template' => $template, 'image' => $image]);
    }

    /** @param  list<string>  $errors */
    private function parseKnowledge(string $id, string $name, array $pos, array $cfg, string $where, array &$errors): WorkflowNode
    {
        $ids = [];
        foreach ((array) ($cfg['knowledge_refs'] ?? []) as $ref) {
            $v = is_array($ref) ? (int) ($ref['id'] ?? $ref['expert_id'] ?? 0) : (int) $ref;
            if ($v > 0 && ! in_array($v, $ids, true)) {
                $ids[] = $v;
            }
        }
        if ($ids === []) {
            $errors[] = "{$where}：至少选一个专家库";
        }
        if (count($ids) > 5) {
            $errors[] = "{$where}：最多选 5 个专家库";
        }

        return new WorkflowNode($id, 'knowledge', $name, $pos, [
            new ParamSpec('text', '资料内容', 'long_text'),
            new ParamSpec('count', '资料篇数', 'number'),
        ], config: ['knowledge_refs' => $ids]);
    }

    /** @param  list<string>  $errors */
    private function parseCondition(string $id, string $name, array $pos, array $n, string $where, array &$errors): WorkflowNode
    {
        $branches = [];
        $ids = [WorkflowSpec::ELSE_PORT => true];
        foreach (array_values((array) ($n['branches'] ?? [])) as $i => $b) {
            if (! is_array($b)) {
                continue;
            }
            $bid = trim((string) ($b['id'] ?? ''));
            if (preg_match(self::KEY, $bid) !== 1 || isset($ids[$bid])) {
                $errors[] = "{$where}：第 ".($i + 1).' 个分支的标识不合法或重复';

                continue;
            }
            $ids[$bid] = true;
            $bname = mb_substr(trim((string) ($b['name'] ?? '')) ?: '分支 '.($i + 1), 0, 40);
            $branches[] = ['id' => $bid, 'name' => $bname] + $this->parseGroup($b, $id, [], "{$where}的「{$bname}」", $errors);
        }
        if ($branches === []) {
            $errors[] = "{$where}：至少要有一个分支";
        }
        if (count($branches) > WorkflowSpec::MAX_BRANCHES) {
            $errors[] = "{$where}：分支最多 ".WorkflowSpec::MAX_BRANCHES.' 个';
        }

        $wired = [];
        foreach ($this->edges as $e) {
            if ($e['from'] === $id) {
                $wired[(string) $e['port']] = true;
            }
        }
        foreach ($branches as $b) {
            if (! isset($wired[$b['id']])) {
                $errors[] = "{$where}：分支「{$b['name']}」后面没有连线";
            }
        }
        if (! isset($wired[WorkflowSpec::ELSE_PORT])) {
            $errors[] = "{$where}：「否则」后面没有连线";
        }
        foreach (array_keys($wired) as $port) {
            if (! isset($ids[$port])) {
                $errors[] = "{$where}：有一条线连在了已经删掉的分支上";
            }
        }

        return new WorkflowNode($id, 'condition', $name, $pos, branches: $branches);
    }

    /**
     * 一组条件（全部满足 / 满足任一）。
     *
     * @param  array<string, ParamSpec>  $local
     * @param  list<string>  $errors
     * @return array{match: string, conditions: list<array{left: array, op: string, right: ?array}>}
     */
    private function parseGroup(array $raw, string $nodeId, array $local, string $where, array &$errors): array
    {
        $conditions = [];
        foreach (array_values((array) ($raw['conditions'] ?? [])) as $j => $c) {
            if (! is_array($c)) {
                continue;
            }
            $op = (string) ($c['op'] ?? '');
            $at = "{$where}第 ".($j + 1).' 个条件';
            if (! isset(Operand::COMPARE_OPS[$op])) {
                $errors[] = "{$at}的比较方式不支持";

                continue;
            }
            $unary = in_array($op, Operand::UNARY_OPS, true);
            $left = $this->operand($c['left'] ?? null, $nodeId, $local, "{$at}的左边", $errors);
            $right = $unary ? null : $this->operand($c['right'] ?? null, $nodeId, $local, "{$at}的右边", $errors);
            if ($left === null || (! $unary && $right === null)) {
                continue;
            }
            $conditions[] = ['left' => $left, 'op' => $op, 'right' => $right];
        }
        if ($conditions === []) {
            $errors[] = "{$where}：至少要有一个条件";
        }

        return ['match' => ($raw['match'] ?? 'all') === 'any' ? 'any' : 'all', 'conditions' => $conditions];
    }

    /** @param  list<string>  $errors */
    private function parseTransform(string $id, string $name, array $pos, array $n, string $where, array &$errors): WorkflowNode
    {
        $assigns = [];
        $vars = [];
        /** @var array<string, ParamSpec> $local 本节点里已经算出来的变量，后面的可以引用前面的 */
        $local = [];

        foreach (array_values((array) ($n['assigns'] ?? [])) as $i => $a) {
            if (! is_array($a)) {
                continue;
            }
            $key = trim((string) ($a['key'] ?? ''));
            $op = (string) ($a['op'] ?? '');
            if (preg_match(self::KEY, $key) !== 1) {
                $errors[] = "{$where}：第 ".($i + 1)." 个变量的标识「{$key}」不合法";

                continue;
            }
            if (isset($local[$key])) {
                $errors[] = "{$where}：变量标识「{$key}」重复";

                continue;
            }
            $label = mb_substr(trim((string) ($a['label'] ?? '')) ?: $key, 0, 40);
            $at = "{$where}的「{$label}」";
            if (! isset(Operand::ASSIGN_OPS[$op])) {
                $errors[] = "{$at}：算法「{$op}」不支持";

                continue;
            }
            $declared = in_array($a['type'] ?? null, Operand::ASSIGN_TYPES, true) ? (string) $a['type'] : null;
            $item = ['key' => $key, 'label' => $label, 'type' => $declared, 'op' => $op];
            $before = count($errors);
            /** @var ParamSpec|null $source 取值 / 取第一个有值的：结果沿用来源变量的类型、选项、明细列 */
            $source = null;
            $inferred = 'text';

            switch ($op) {
                case 'value':
                    $item['value'] = $this->operand($a['value'] ?? null, $id, $local, "{$at}的来源", $errors);
                    [$source, $inferred] = $this->typeOf($item['value'], $id, $local);
                    break;
                case 'text':
                    $item['template'] = trim((string) ($a['template'] ?? ''));
                    if ($item['template'] === '') {
                        $errors[] = "{$at}：还没有写拼接的内容";
                    }
                    preg_match_all('/\{\{\s*([a-z][a-z0-9_]*\.[a-z][a-z0-9_]*)\s*\}\}/', $item['template'], $m);
                    foreach (array_unique($m[1] ?? []) as $ref) {
                        $this->refSpec($ref, $id, $local, "{$at}里的 {{{$ref}}}", $errors);
                    }
                    break;
                case 'math':
                    $item['left'] = $this->operand($a['left'] ?? null, $id, $local, "{$at}的第一个数", $errors);
                    $item['right'] = $this->operand($a['right'] ?? null, $id, $local, "{$at}的第二个数", $errors);
                    $item['operator'] = (string) ($a['operator'] ?? '+');
                    if (! in_array($item['operator'], ['+', '-', '*', '/'], true)) {
                        $errors[] = "{$at}：只支持加减乘除";
                    }
                    $item['digits'] = isset($a['digits']) && is_numeric($a['digits']) ? max(0, min(6, (int) $a['digits'])) : null;
                    $inferred = 'number';
                    break;
                case 'date_add':
                    $item['date'] = $this->operand($a['date'] ?? null, $id, $local, "{$at}的日期", $errors);
                    $item['days'] = $this->operand($a['days'] ?? null, $id, $local, "{$at}的天数", $errors);
                    $inferred = 'date';
                    break;
                case 'date_diff':
                    $item['from'] = $this->operand($a['from'] ?? null, $id, $local, "{$at}的开始日期", $errors);
                    $item['to'] = $this->operand($a['to'] ?? null, $id, $local, "{$at}的结束日期", $errors);
                    $inferred = 'number';
                    break;
                case 'count':
                    $item['list'] = $this->operand($a['list'] ?? null, $id, $local, "{$at}的列表", $errors);
                    $inferred = 'number';
                    break;
                case 'pick':
                    $item['list'] = $this->operand($a['list'] ?? null, $id, $local, "{$at}的列表", $errors);
                    $item['index'] = (int) ($a['index'] ?? 1) ?: 1;
                    $field = trim((string) ($a['field'] ?? ''));
                    $item['field'] = $field !== '' && preg_match(self::KEY, $field) === 1 ? $field : null;
                    break;
                case 'coalesce':
                    $item['values'] = [];
                    foreach (array_values((array) ($a['values'] ?? [])) as $j => $v) {
                        $o = $this->operand($v, $id, $local, "{$at}的第 ".($j + 1).' 个来源', $errors);
                        if ($o !== null) {
                            $item['values'][] = $o;
                        }
                    }
                    if ($item['values'] === []) {
                        $errors[] = "{$at}：至少要有一个来源";
                    } elseif (count($item['values']) > WorkflowSpec::MAX_SOURCES) {
                        $errors[] = "{$at}：来源最多 ".WorkflowSpec::MAX_SOURCES.' 个';
                    } else {
                        [$source, $inferred] = $this->typeOf($item['values'][0], $id, $local);
                    }
                    break;
                case 'case':
                    $item['cases'] = [];
                    foreach (array_values((array) ($a['cases'] ?? [])) as $j => $c) {
                        if (! is_array($c)) {
                            continue;
                        }
                        $cw = "{$at}的第 ".($j + 1).' 种情况';
                        $group = $this->parseGroup($c, $id, $local, $cw, $errors);
                        $then = $this->operand($c['then'] ?? null, $id, $local, "{$cw}的结果", $errors);
                        if ($then !== null) {
                            $item['cases'][] = $group + ['then' => $then];
                        }
                    }
                    if ($item['cases'] === []) {
                        $errors[] = "{$at}：至少要有一种情况";
                    } elseif (count($item['cases']) > WorkflowSpec::MAX_BRANCHES) {
                        $errors[] = "{$at}：情况最多 ".WorkflowSpec::MAX_BRANCHES.' 种';
                    } else {
                        [, $inferred] = $this->typeOf($item['cases'][0]['then'], $id, $local);
                    }
                    $item['else'] = array_key_exists('else', $a) && $a['else'] !== null && $a['else'] !== ''
                        ? $this->operand($a['else'], $id, $local, "{$at}「其它情况」的结果", $errors)
                        : null;
                    break;
            }
            if (count($errors) > $before) {
                continue;
            }

            if ($declared === null && $source !== null) {
                $spec = new ParamSpec($key, $label, $source->type, enum: $source->enum, item: $source->item);
            } else {
                $spec = new ParamSpec($key, $label, $declared ?? $inferred);
            }
            if (in_array($spec->type, self::NOT_ASSIGNABLE, true)) {
                $errors[] = "{$at}：变量处理不能转图片、文件或整张表单，请在需要的节点里直接选「开始」的输入";

                continue;
            }
            $local[$key] = $spec;
            $vars[] = $spec;
            $assigns[] = $item;
        }

        if ($assigns === [] && ! $this->hasErrorFor($errors, $where)) {
            $errors[] = "{$where}：至少要有一个变量";
        }
        if (count($assigns) > WorkflowSpec::MAX_ASSIGNS) {
            $errors[] = "{$where}：变量最多 ".WorkflowSpec::MAX_ASSIGNS.' 个';
        }

        return new WorkflowNode($id, 'transform', $name, $pos, $vars, assigns: $assigns);
    }

    /** @param  list<string>  $errors */
    private function parseEnd(string $id, string $name, array $pos, array $n, array &$errors): WorkflowNode
    {
        $raw = is_array($n['outputs'] ?? null) ? $n['outputs'] : [];
        $mapping = [];
        foreach ($this->outputs as $o) {
            $list = $raw[$o->key] ?? [];
            // 允许只写一个来源（字符串或 {const} / {today} / {ref}）
            if (! is_array($list) || isset($list['ref']) || array_key_exists('const', $list) || array_key_exists('today', $list)) {
                $list = [$list];
            }
            $sources = [];
            foreach (array_values($list) as $s) {
                $op = $this->operand($s, $id, [], "结束节点：输出「{$o->label}」的来源", $errors);
                if ($op === null) {
                    continue;
                }
                if ($o->type === 'table' && $op['kind'] === 'ref' && $this->specOf($op['ref'], $id, [])?->type !== 'table') {
                    $errors[] = "结束节点：输出「{$o->label}」是明细表，来源也必须是明细表";

                    continue;
                }
                $sources[] = $op;
            }
            if ($sources === [] && ! $this->hasErrorFor($errors, "结束节点：输出「{$o->label}」")) {
                $errors[] = "结束节点：输出「{$o->label}」还没有指定来源";
            }
            if (count($sources) > WorkflowSpec::MAX_SOURCES) {
                $errors[] = "结束节点：输出「{$o->label}」的来源最多 ".WorkflowSpec::MAX_SOURCES.' 个';
            }
            $mapping[$o->key] = $sources;
        }

        return new WorkflowNode($id, 'end', $name, $pos, mapping: $mapping);
    }

    // ---------- 引用 ----------

    /**
     * @param  array<string, ParamSpec>  $local
     * @param  list<string>  $errors
     * @return array{kind: string, ref?: string, value?: mixed, days?: int}|null
     */
    private function operand(mixed $raw, string $nodeId, array $local, string $where, array &$errors): ?array
    {
        $op = Operand::parse($raw);
        if ($op === null) {
            $errors[] = "{$where}还没有填";

            return null;
        }
        if ($op['kind'] === 'ref' && $this->refSpec($op['ref'], $nodeId, $local, $where, $errors) === null) {
            return null;
        }

        return $op;
    }

    /**
     * @param  array<string, ParamSpec>  $local
     * @param  list<string>  $errors
     */
    private function refSpec(string $ref, string $nodeId, array $local, string $where, array &$errors): ?ParamSpec
    {
        $parts = Operand::splitRef($ref);
        if ($parts === null) {
            $errors[] = $ref === '' ? "{$where}还没有选" : "{$where}写法不对（{$ref}）";

            return null;
        }
        [$from, $key] = $parts;
        if ($from === $nodeId) {
            if (isset($local[$key])) {
                return $local[$key];
            }
            $errors[] = "{$where}引用了本节点里还没算出来的变量「{$key}」（只能引用排在它前面的）";

            return null;
        }
        if (! isset($this->types[$from])) {
            $errors[] = "{$where}引用的节点已经不存在（{$ref}）";

            return null;
        }
        if (! isset($this->ancestors[$nodeId][$from])) {
            $errors[] = "{$where}引用了「{$this->names[$from]}」的变量，但它不在这个节点的上游";

            return null;
        }
        $spec = isset($this->nodes[$from]) ? $this->nodes[$from]->var($key) : null;
        if ($spec === null) {
            $errors[] = "{$where}引用的变量「{$this->names[$from]} · {$key}」不存在";
        }

        return $spec;
    }

    /** @param  array<string, ParamSpec>  $local */
    private function specOf(string $ref, string $nodeId, array $local): ?ParamSpec
    {
        $parts = Operand::splitRef($ref);
        if ($parts === null) {
            return null;
        }

        return $parts[0] === $nodeId ? ($local[$parts[1]] ?? null) : ($this->nodes[$parts[0]] ?? null)?->var($parts[1]);
    }

    /**
     * 一个来源的类型：变量 → 它的定义；固定值 → 按值猜；今天 ± N → 日期。
     *
     * @param  array<string, ParamSpec>  $local
     * @return array{0: ?ParamSpec, 1: string}
     */
    private function typeOf(?array $op, string $nodeId, array $local): array
    {
        if ($op === null) {
            return [null, 'text'];
        }
        if ($op['kind'] === 'ref') {
            $spec = $this->specOf($op['ref'], $nodeId, $local);

            return [$spec, $spec->type ?? 'text'];
        }
        if ($op['kind'] === 'today') {
            return [null, 'date'];
        }
        $v = $op['value'] ?? null;

        return [null, is_bool($v) ? 'boolean' : (is_int($v) || is_float($v) ? 'number' : 'text')];
    }

    /** @param  list<string>  $errors */
    private function hasErrorFor(array $errors, string $prefix): bool
    {
        foreach ($errors as $e) {
            if (str_starts_with($e, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
