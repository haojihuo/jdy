<?php

namespace App\Domain\CubeBuild\Plan;

use App\Domain\CubeBuild\ActionCatalog;

/**
 * 审批流图 → 步骤。
 *
 * 最要紧的是条件覆盖所有情况：最后永远有一条「其他情况」，数据没填也有路走。
 * 鼠标做不到的（套着的条件、太多分支、条件字段没了）一律改成按最严的那条路依次审批 ——
 * 宁可多审，不能漏审，并把改动告诉用户。
 */
final class ApprovalSteps
{
    private const OPS = ['eq' => '等于', 'ne' => '不等于', 'gt' => '大于', 'gte' => '不小于', 'lt' => '小于', 'lte' => '不大于', 'between' => '介于', 'in' => '属于', 'notIn' => '不属于',
        'contains' => '包含', 'notContains' => '不包含', 'containsAny' => '包含任意', 'containsAll' => '全部包含', 'empty' => '没填', 'notEmpty' => '填了'];

    private const FALLBACK = '其他情况';

    private array $steps = [];

    private int $nodes = 0;

    private int $conditions = 0;

    private int $branches = 0;

    private Notes $notes;

    /** @var array<string, array<string, mixed>> */
    private array $fields = [];

    /** @var array<string, string> */
    private array $codes = [];

    private string $form = '';

    private string $where = '';

    /**
     * @param  array<string, mixed>  $flow  图纸里的 {nodes}
     * @param  array<string, array<string, mixed>>  $fields  表单现在的字段：代号 => {label, type, parent}
     * @param  array<string, string>  $codes  图纸里的字段编号 => 代号
     * @return array{steps: list<array<string, mixed>>, nodes: int, depth: int, note: string}|null null = 没有能搭的节点
     */
    public function build(int $system, string $form, string $name, array $flow, array $fields, array $codes, RuleBasis $rules, Notes $notes): ?array
    {
        $this->steps = [];
        $this->nodes = $this->conditions = $this->branches = 0;
        $this->notes = $notes;
        $this->fields = $fields;
        $this->codes = $codes;
        $this->form = $form;
        $this->where = Text::short($name).'的审批流';

        $chain = $this->chain(self::nodesOf($flow), 0);
        $depth = self::depth($chain);
        if ($depth === 0) {
            $notes->add("{$this->where}还没有审批人，先不搭。");

            return null;
        }

        $this->step('approval.open', ['system_app_id' => $system, 'column_id' => ['$ref' => 'column:'.$form], 'column_name' => $name], '打开'.Text::short($name).'的审批流');
        $rule = $rules->forFlow(array_column($fields, 'label'), $depth);
        $after = null;
        $note = [];

        foreach ($chain as $node) {
            if ($node['type'] === 'approval') {
                $after = $this->approval($node, null, $after, $rule);
                $rule = null;

                continue;
            }
            $after = $this->condition($node, $after);
            $note[] = '按'.$node['by'].'分 '.count($node['branches']).' 条路';
        }

        if (self::unattended($chain)) {
            $notes->add("{$this->where}里有一条路没人审批，单子会直接通过，请确认是不是您要的。");
        }

        $this->step('approval.save_draft', [], '保存审批流草稿，启用由您来点', '启用以后就真的会走审批，要您确认');
        $this->step('approval.verify', [], '再核对一遍，看保存的和计划的一样不一样');

        return ['steps' => $this->steps, 'nodes' => $this->nodes, 'depth' => $depth, 'note' => $note !== [] ? implode('，', $note) : "依次 {$depth} 级审批"];
    }

    /** @return array<string, true> 条件里用到的字段代号 */
    public static function conditionFields(array $flow, array $codes): array
    {
        $out = [];
        $walk = static function (array $nodes) use (&$walk, &$out, $codes): void {
            foreach ($nodes as $node) {
                foreach ((array) ($node['branches'] ?? []) as $branch) {
                    foreach ((array) ($branch['condition']['rules'] ?? []) as $rule) {
                        if (isset($codes[(string) ($rule['fieldId'] ?? '')])) {
                            $out[$codes[(string) $rule['fieldId']]] = true;
                        }
                    }
                    $walk(self::nodesOf(['nodes' => $branch['children'] ?? []]));
                }
            }
        };
        $walk(self::nodesOf($flow));

        return $out;
    }

    // ---------- 先把图改成鼠标搭得了的样子 ----------

    /** @return list<array<string, mixed>> 主线：审批节点，或一层条件 */
    private function chain(array $nodes, int $level): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (($node['type'] ?? '') === 'approval') {
                $out[] = $node;
            } elseif (($node['type'] ?? '') === 'condition') {
                $condition = $level === 0 ? $this->simplify($node) : null;
                if ($level > 0) {
                    $this->notes->add("{$this->where}里条件套着条件，鼠标只能搭一层，里面那层改成按最严的一条依次审批。");
                }
                array_push($out, ...($condition !== null ? [$condition] : $this->strictest($node)));
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null null = 搭不了条件，改成依次审批 */
    private function simplify(array $node): ?array
    {
        $branches = array_values(array_filter((array) ($node['branches'] ?? []), 'is_array'));
        $at = array_keys($branches);
        usort($at, static fn (int $a, int $b): int => [(int) ($branches[$a]['priority'] ?? 0), $a] <=> [(int) ($branches[$b]['priority'] ?? 0), $b]);

        $normal = [];
        $fallback = null;
        $by = null;

        foreach ($at as $i) {
            $branch = $branches[$i];
            if ($branch['isDefault'] ?? false) {
                $fallback ??= $branch;

                continue;
            }
            $raw = array_values(array_filter((array) ($branch['condition']['rules'] ?? []), 'is_array'));
            if ($raw === []) {
                $this->notes->add("{$this->where}的分支".Text::short((string) ($branch['name'] ?? '')).'没有写条件，永远走不到，没有搭。');

                continue;
            }
            $rules = array_map(fn (array $r): ?array => $this->rule($r), $raw);
            if (in_array(null, $rules, true) || count($rules) > 10) {
                $this->notes->add("{$this->where}的分支".Text::short((string) ($branch['name'] ?? '')).'用到的字段或比较方式鼠标设不了，这一处改成按最严的一条依次审批，请您核对。');

                return null;
            }
            $by ??= Text::short($this->fields[$rules[0]['code']]['label']);
            $normal[] = ['name' => self::name($branch['name'] ?? '', '条件'.(count($normal) + 1)), 'logic' => ($branch['condition']['logic'] ?? 'all') === 'any' ? 'any' : 'all', 'rules' => $rules, 'children' => $this->chain(self::nodesOf(['nodes' => $branch['children'] ?? []]), 1)];
        }

        if ($normal === []) {
            return null;
        }
        if (count($normal) > 5) {
            $this->notes->add("{$this->where}有一处分了 ".(count($normal) + 1).' 条路，鼠标最多搭 6 条，改成按最严的一条依次审批。');

            return null;
        }
        if ($fallback === null) {
            $this->notes->add("{$this->where}的条件没有照顾到所有情况，我补了一条「其他情况」，按最严的那条路审批，请您核对。");
        }

        return ['type' => 'condition', 'name' => $node['name'] ?? '', 'by' => $by, 'branches' => [...$normal, [
            // 设计器自带、改不掉的那一条就叫「其他情况」，用它，不另起名字
            'name' => self::FALLBACK, 'fallback' => true,
            'children' => $fallback !== null ? $this->chain(self::nodesOf(['nodes' => $fallback['children'] ?? []]), 1) : $this->strictest($node),
        ]]];
    }

    /** 审批级数最多的那条路，里面再有条件也取最多的 */
    private function strictest(array $node): array
    {
        $best = [];
        foreach ((array) ($node['branches'] ?? []) as $branch) {
            $path = [];
            foreach (self::nodesOf(['nodes' => $branch['children'] ?? []]) as $child) {
                array_push($path, ...(($child['type'] ?? '') === 'condition' ? $this->strictest($child) : [$child]));
            }
            if (count($path) > count($best)) {
                $best = $path;
            }
        }

        return $best;
    }

    /** @return array<string, mixed>|null */
    private function rule(array $rule): ?array
    {
        $code = $this->codes[(string) ($rule['fieldId'] ?? '')] ?? null;
        $field = $code === null ? null : ($this->fields[$code] ?? null);
        $op = (string) ($rule['operator'] ?? '');
        $value = self::value($rule['value'] ?? '');
        $value2 = self::value($rule['value2'] ?? '');

        if ($field === null || ($field['parent'] ?? null) !== null || ! in_array($op, ActionCatalog::CONDITION_OPS[$field['type']] ?? [], true)) {
            return null;
        }
        $out = ['code' => $code, 'field_id' => ['$ref' => 'field:'.$this->form.'.'.$code], 'op' => $op];
        if (in_array($op, ['empty', 'notEmpty'], true)) {
            return $out;
        }
        if ($value === '' || mb_strlen($value) > 200 || ($op === 'between' && ($value2 === '' || mb_strlen($value2) > 200))) {
            return null;
        }

        return $out + ['value' => $value] + ($op === 'between' ? ['value2' => $value2] : []);
    }

    // ---------- 写步骤 ----------

    private function condition(array $node, ?string $after): string
    {
        $key = 'c'.(++$this->conditions);
        $specs = [];
        $keys = [];
        foreach ($node['branches'] as $i => $branch) {
            $keys[$i] = 'b'.(++$this->branches);
            $specs[] = ['key' => $keys[$i], 'name' => $branch['name']] + (($branch['fallback'] ?? false) ? ['fallback' => true] : []);
        }
        $this->step('approval.add_condition', ['key' => $key] + ($after !== null ? ['after' => $after] : []) + ['branches' => $specs], '加一个条件分支，按'.$node['by'].'分开走');

        foreach ($node['branches'] as $i => $branch) {
            if ($branch['fallback'] ?? false) {
                $this->step('approval.set_branch', ['branch' => $keys[$i], 'fallback' => true], '剩下的都走'.Text::short($branch['name']), '照顾到所有情况，没填也不会卡住');

                continue;
            }
            $rules = array_map(static fn (array $r): array => array_diff_key($r, ['code' => 1]), $branch['rules']);
            $this->step('approval.set_branch', ['branch' => $keys[$i], 'logic' => $branch['logic'], 'rules' => $rules], '条件：'.implode($branch['logic'] === 'any' ? ' 或 ' : ' 且 ', array_map($this->say(...), array_slice($branch['rules'], 0, 2))).(count($branch['rules']) > 2 ? ' 等' : ''));
        }
        foreach ($node['branches'] as $i => $branch) {
            $last = null;
            foreach ($branch['children'] as $child) {
                $last = $this->approval($child, $keys[$i], $last, null);
            }
        }

        return $key;
    }

    private function approval(array $node, ?string $in, ?string $after, ?array $rule): string
    {
        $key = 'n'.(++$this->nodes);
        $name = self::name($node['name'] ?? '', '审批');
        $this->step('approval.add_node', ['key' => $key, 'name' => $name] + ($in !== null ? ['in' => $in] : []) + ($after !== null ? ['after' => $after] : []), '放一个审批节点，叫'.Text::short($name), null, $rule);

        $approver = is_array($node['approver'] ?? null) ? $node['approver'] : [];
        $strategy = in_array($approver['strategy'] ?? '', ['all', 'any', 'order'], true) ? $approver['strategy'] : 'all';
        [$params, $say, $why] = $this->approver($approver, $name);
        $this->step('approval.set_approver', ['node' => $key] + $params + ($params['source'] === 'initiator' ? [] : ['strategy' => $strategy]), $say, $why);

        return $key;
    }

    /** @return array{0: array<string, mixed>, 1: string, 2: ?string} */
    private function approver(array $a, string $node): array
    {
        $level = max(1, min(10, (int) ($a['deptLeaderLevel'] ?? 1)));
        $leader = static fn (int $l): array => [['source' => 'deptLeader', 'level' => $l], $l === 1 ? '审批人选发起人的部门负责人' : "审批人选往上第 {$l} 级部门负责人", '不猜具体人名，人员变动也不用改流程'];

        if (($a['mode'] ?? '') === 'deptLeader') {
            return $leader($level);
        }
        if (($a['mode'] ?? '') === 'initiator') {
            return [['source' => 'initiator'], '审批人选发起人自己', null];
        }
        if (($a['mode'] ?? '') === 'memberField') {
            $code = $this->codes[(string) ($a['memberFieldId'] ?? '')] ?? '';
            $field = $this->fields[$code] ?? null;
            if ($field !== null && $field['parent'] === null && in_array($field['type'], ActionCatalog::MEMBER_TYPES, true)) {
                return [['source' => 'memberField', 'field_id' => ['$ref' => 'field:'.$this->form.'.'.$code]], '审批人用表单里的'.Text::short($field['label']), '填单时选了谁，就由谁审批'];
            }
        }
        if (($a['mode'] ?? '') === 'member') {
            $members = [];
            foreach ((array) ($a['members'] ?? []) as $m) {
                $id = is_array($m) ? ($m['iam_user_id'] ?? $m['id'] ?? null) : null;
                $label = is_array($m) ? Text::cut(Text::clean($m['name'] ?? ''), 100) : '';
                if (is_numeric($id) && (int) $id > 0 && $label !== '') {
                    $members[(int) $id] = ['id' => (int) $id, 'name' => $label];
                }
            }
            if ($members !== []) {
                return [['source' => 'member', 'members' => array_slice(array_values($members), 0, 50)], '审批人选'.Text::listing(array_column($members, 'name')), null];
            }
        }
        $this->notes->add("{$this->where}的节点".Text::short($node).'没有说清由谁审批，先用发起人的部门负责人，请您核对。');

        return $leader(1);
    }

    private function say(array $r): string
    {
        return Text::cut($this->fields[$r['code']]['label'], 12).self::OPS[$r['op']].Text::cut($r['value'] ?? '', 12).(isset($r['value2']) ? ' 到 '.Text::cut($r['value2'], 12) : '');
    }

    // ---------- 小工具 ----------

    /** @return list<array<string, mixed>> */
    private static function nodesOf(array $flow): array
    {
        return array_values(array_filter((array) ($flow['nodes'] ?? []), 'is_array'));
    }

    private static function name(mixed $name, string $empty): string
    {
        return Text::cut(Text::clean($name) ?: $empty, 50);
    }

    private static function value(mixed $v): string
    {
        return Text::clean(is_array($v) ? implode(',', array_filter($v, 'is_scalar')) : $v);
    }

    private static function depth(array $chain): int
    {
        $n = 0;
        foreach ($chain as $node) {
            $n += $node['type'] === 'condition' ? max(array_map(static fn (array $b): int => count($b['children']), $node['branches'])) : 1;
        }

        return $n;
    }

    private static function unattended(array $chain): bool
    {
        foreach ($chain as $node) {
            if ($node['type'] === 'approval' || min(array_map(static fn (array $b): int => count($b['children']), $node['branches'])) > 0) {
                return false;
            }
        }

        return true;
    }

    private function step(string $action, array $params, string $say, ?string $why = null, ?array $rule = null): void
    {
        $this->steps[] = array_filter(['action' => $action, 'params' => $params, 'say' => $say, 'why' => $why, 'rule' => $rule], static fn ($v): bool => $v !== null);
    }
}
