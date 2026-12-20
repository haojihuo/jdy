<?php

namespace Tests\Support;

use App\Domain\CubeBuild\SystemReader;
use App\Domain\Generation\Contract\FieldDefaults;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use PHPUnit\Framework\Assert;

/**
 * 假的表单设计器和系统：照步骤做，做不到的直接让用例失败。
 * 规则抄自真设计器：标题不空不重不超 50 字、选项不重、子表里有些字段不让放、公式和来源字段必须真的存在。
 */
final class CubeDesigner extends SystemReader
{
    public const APP = 900;

    /** @var array<int, array<string, mixed>> 栏目编号 => {id,name,node_type,parent_id} */
    public array $columns = [];

    /** @var array<int, array{id: int, title: string, fields: list<array<string, mixed>>}> */
    public array $saved = [];

    /** @var array<int, array<string, mixed>> */
    public array $flows = [];

    public ?int $open = null;

    /** @var list<array<string, mixed>> 画布，子表的列跟在后面，parent 指向子表编号 */
    public array $canvas = [];

    public string $title = '';

    private int $next = 100;

    /** @var array<string, mixed> 正在画的审批流 */
    private array $flow = [];

    // ---------- 给后台读 ----------

    public function catalog(int $companyId, int $userId, int $app, bool $versions = false): array
    {
        $short = static fn (array $c): array => ['column_id' => $c['id'], 'name' => $c['name'], 'parent_id' => $c['parent_id']];

        return [
            'system' => ['id' => $app, 'name' => '测试系统'],
            'groups' => array_values(array_map($short, array_filter($this->columns, static fn (array $c): bool => $c['node_type'] === 'group'))),
            'forms' => array_values(array_map(fn (array $c): array => $short($c) + ['node_type' => $c['node_type']] + ($versions ? ['definition_id' => $this->saved[$c['id']]['id'] ?? null, 'fields' => $this->visible($c['id'])] : []),
                array_filter($this->columns, static fn (array $c): bool => $c['node_type'] !== 'group'))),
        ];
    }

    public function definition(int $companyId, int $userId, int $app, int $columnId): array
    {
        return ['id' => $this->saved[$columnId]['id'] ?? null, 'title' => $this->saved[$columnId]['title'] ?? null, 'fields' => $this->visible($columnId)];
    }

    public function flow(int $companyId, int $userId, int $app, int $columnId): array
    {
        return isset($this->flows[$columnId]) ? ['id' => 1, 'status' => 'draft', 'mark' => 'x', 'nodes' => []] : ['id' => null, 'status' => null, 'mark' => null, 'nodes' => []];
    }

    /** 后台读得到的只有这几项 @return list<array<string, mixed>> */
    private function visible(int $column): array
    {
        return array_map(static fn (array $f): array => ['id' => $f['id'], 'label' => $f['label'], 'type' => $f['type'], 'required' => $f['required'], 'parent' => $f['parent'], 'options' => $f['options'] ?? [], 'source_column_id' => $f['source']['column_id'] ?? null], $this->saved[$column]['fields'] ?? []);
    }

    /** 引擎报上来的画布现状 @return array<string, mixed> */
    public function current(): array
    {
        return ['title' => $this->title, 'fields' => array_map(static fn (array $f): array => array_intersect_key($f, array_flip(['id', 'label', 'type', 'required', 'visible', 'readonly', 'span', 'description', 'placeholder', 'formula', 'options', 'parent'])), $this->canvas)];
    }

    // ---------- 人来做 ----------

    public function human(string $name, string $type = 'form', array $fields = [], ?int $parent = null): int
    {
        $id = $this->next++;
        $this->columns[$id] = ['id' => $id, 'name' => $name, 'node_type' => $type, 'parent_id' => $parent];
        if ($fields !== []) {
            $this->saved[$id] = ['id' => $this->next++, 'title' => $name, 'fields' => array_map(fn (array $f): array => ['label' => $f[0], 'secret' => ['only' => 'human']] + $this->fresh($f[1]), $fields)];
        }

        return $id;
    }

    public function drag(string $label, string $type, ?string $into = null): string
    {
        $f = ['label' => $label, 'parent' => $into === null ? null : $this->byLabel($into)['id'], 'secret' => ['only' => 'human']] + $this->fresh($type);
        $this->canvas[] = $f;

        return $f['id'];
    }

    public function edit(string $label, array $values): void
    {
        $this->canvas[$this->at($this->byLabel($label)['id'])] = $values + $this->byLabel($label);
    }

    public function erase(string $label): void
    {
        $id = $this->byLabel($label)['id'];
        $this->canvas = array_values(array_filter($this->canvas, static fn (array $f): bool => $f['id'] !== $id && $f['parent'] !== $id));
    }

    /** 在 AI 之外打开一张已有的表单改完再存 */
    public function outside(int $column, callable $change): void
    {
        [$canvas, $title, $open] = [$this->canvas, $this->title, $this->open];
        $this->canvas = $this->saved[$column]['fields'];
        $change($this);
        $this->saved[$column] = ['id' => $this->next++, 'title' => $this->columns[$column]['name'], 'fields' => $this->canvas];
        [$this->canvas, $this->title, $this->open] = [$canvas, $title, $open];
    }

    public function byLabel(string $label, ?string $parent = null): array
    {
        foreach ($this->canvas as $f) {
            if ($f['label'] === $label && ($parent === null || $f['parent'] === $parent)) {
                return $f;
            }
        }
        Assert::fail("画布上没有「{$label}」");
    }

    public function column(string $name): int
    {
        foreach ([...array_filter($this->columns, static fn (array $c): bool => $c['node_type'] !== 'group'), ...$this->columns] as $c) {
            if ($c['name'] === $name) {
                return $c['id'];
            }
        }
        Assert::fail("系统里没有「{$name}」");
    }

    /** @return list<string> 保存下来的字段标题 */
    public function labels(string $form): array
    {
        return array_column($this->saved[$this->column($form)]['fields'], 'label');
    }

    public function savedField(string $form, string $label): array
    {
        foreach ($this->saved[$this->column($form)]['fields'] as $f) {
            if ($f['label'] === $label) {
                return $f;
            }
        }
        Assert::fail("「{$form}」里没有「{$label}」");
    }

    // ---------- 照步骤做 ----------

    /**
     * @param  array<string, string|null>  $ids  代号 => 真实编号
     * @return array{refs?: array<string, string>, evidence?: array<string, mixed>}
     */
    public function play(array $step, array $ids): array
    {
        $p = (array) $step['params'];
        $action = $step['action'];
        if (str_starts_with($action, 'tree.') && $action !== 'tree.openForm') {
            return $this->tree($action, $p);
        }
        if ($action === 'tree.openForm') {
            Assert::assertArrayHasKey($p['column_id'], $this->columns, '要打开的表单不存在');
            $this->open = $p['column_id'];
            $this->canvas = $this->saved[$this->open]['fields'] ?? [];
            $this->title = $this->columns[$this->open]['name'];

            return [];
        }
        if (str_starts_with($action, 'approval.')) {
            return $this->approval($action, $p);
        }
        Assert::assertNotNull($this->open, "设计器没打开就做 {$action}");
        if ($action === 'form.rename') {
            $this->title = $this->columns[$this->open]['name'] = $p['name'];

            return ['evidence' => ['column_id' => $this->open]];
        }
        if ($action === 'form.save') {
            return $this->save();
        }

        return $this->fieldAction($action, $p, $ids);
    }

    private function tree(string $action, array $p): array
    {
        $id = $this->next++;
        if ($action === 'tree.addGroup') {
            Assert::assertNotContains($p['name'], array_column(array_filter($this->columns, static fn (array $c): bool => $c['node_type'] === 'group'), 'name'), '重复建了分组');
            $this->columns[$id] = ['id' => $id, 'name' => $p['name'], 'node_type' => 'group', 'parent_id' => null];
        } else {
            $this->columns[$id] = ['id' => $id, 'name' => '未命名表单', 'node_type' => $p['flow'] ? 'flow_form' : 'form', 'parent_id' => null, 'group' => $p['group'] ?? null];
            [$this->open, $this->canvas, $this->title] = [$id, [], '未命名表单'];
        }

        return ['evidence' => ['column_id' => $id]];
    }

    private function fieldAction(string $action, array $p, array $ids): array
    {
        if ($action === 'field.add') {
            $into = isset($p['into']) ? $this->canvas[$this->at($ids[$p['into']] ?? '')] : null;
            Assert::assertTrue($into === null || ($into['type'] === 'subform' && ! in_array($p['type'], ['query', 'rich_text', 'divider', 'tabs', 'subform', 'serial_number'], true)), '子表里放不了 '.$p['type']);
            Assert::assertFalse($p['type'] === 'serial_number' && in_array('serial_number', array_column($this->canvas, 'type'), true), '一张表单只能有一个流水号');
            $f = ['parent' => $into['id'] ?? null] + $this->fresh($p['type']);
            $at = isset($p['before']) ? $this->at($ids[$p['before']] ?? '') : count($this->canvas);
            array_splice($this->canvas, $at, 0, [$f]);

            return ['refs' => [$p['field'] => $f['id']]];
        }

        $i = $this->at($ids[$p['field']] ?? '');
        $f = &$this->canvas[$i];
        Assert::assertArrayNotHasKey('secret', $f, '动了人加的字段「'.$f['label'].'」');
        switch ($action) {
            case 'field.setLabel': $f['label'] = $p['value'];
                break;
            case 'field.setPlaceholder': $f['placeholder'] = $p['value'];
                break;
            case 'field.setDescription': $f['description'] = $p['value'];
                break;
            case 'field.setSwitch': $f[['必填' => 'required', '可见' => 'visible', '只读' => 'readonly'][$p['name']]] = $p['on'];
                break;
            case 'field.setSpan':
                Assert::assertNull($f['parent'], '子表里的字段没有宽度');
                $f['span'] = $p['value'];
                break;
            case 'field.setOptions': $f['options'] = $p['options'];
                break;
            case 'field.setDefaultOption':
                Assert::assertContains($p['value'], $f['options']);
                $f['default'] = $p['value'];
                break;
            case 'field.setFormula':
                preg_match_all('/\[([^\]]+)\]/u', $p['formula'], $m);
                foreach ($m[1] as $title) {
                    Assert::assertContains($title, $this->paths(), "公式引用了不存在的「{$title}」");
                }
                $f['formula'] = $p['formula'];
                break;
            case 'field.setSource':
                $from = $this->saved[$p['column_id']] ?? null;
                Assert::assertNotNull($from, '来源表单还没保存');
                Assert::assertSame($this->columns[$p['column_id']]['name'], $p['form_name']);
                foreach ($p['display'] as $title) {
                    Assert::assertContains($title, array_column($from['fields'], 'label'), "来源表单里没有「{$title}」");
                }
                $f['source'] = ['column_id' => $p['column_id'], 'display' => $p['display']];
                break;
            case 'field.setFillRules':
                foreach ($p['rules'] as $r) {
                    Assert::assertContains($r['from'], array_column($this->saved[$f['source']['column_id']]['fields'], 'label'));
                    $this->at($ids[$r['to']] ?? '');
                }
                $f['fill'] = $p['rules'];
                break;
            default: Assert::fail("没想到会有 {$action}");
        }

        return [];
    }

    private function save(): array
    {
        $taken = [];
        foreach ($this->canvas as $f) {
            Assert::assertNotSame('', trim($f['label']));
            Assert::assertLessThanOrEqual(50, mb_strlen($f['label']));
            if ($f['type'] !== 'divider') {
                Assert::assertArrayNotHasKey($f['parent'].'|'.$f['label'], $taken, "「{$this->title}」里标题重复：{$f['label']}");
                $taken[$f['parent'].'|'.$f['label']] = true;
            }
            if (isset($f['options'])) {
                Assert::assertNotSame([], $f['options']);
                Assert::assertSame(array_unique($f['options']), $f['options']);
            }
            Assert::assertFalse($f['type'] === 'select_data' && $f['source'] === null && ! isset($f['secret']), "「{$f['label']}」没有选来源");
        }
        Assert::assertNotSame([], $this->canvas, '存了一张空表单');
        $this->saved[$this->open] = ['id' => $this->next++, 'title' => $this->title, 'fields' => $this->canvas];
        $out = ['evidence' => ['column_id' => $this->open, 'definition_id' => $this->saved[$this->open]['id']]];
        [$this->open, $this->canvas] = [null, []];

        return $out;
    }

    private function approval(string $action, array $p): array
    {
        switch ($action) {
            case 'approval.open':
                Assert::assertSame('flow_form', $this->columns[$p['column_id']]['node_type']);
                Assert::assertArrayHasKey($p['column_id'], $this->saved);
                $this->flow = ['column' => $p['column_id'], 'nodes' => [], 'branches' => []];
                break;
            case 'approval.add_node':
                $this->flow['nodes'][$p['key']] = ['name' => $p['name'], 'in' => $p['in'] ?? null];
                break;
            case 'approval.set_approver':
                if (isset($p['field_id'])) {
                    Assert::assertContains($p['field_id'], array_column($this->saved[$this->flow['column']]['fields'], 'id'));
                }
                $this->flow['nodes'][$p['node']]['approver'] = $p;
                break;
            case 'approval.add_condition':
                Assert::assertTrue(end($p['branches'])['fallback'] ?? false, '最后一条不是「其他情况」');
                foreach ($p['branches'] as $b) {
                    $this->flow['branches'][$b['key']] = ['name' => $b['name'], 'of' => $p['key']];
                }
                break;
            case 'approval.set_branch':
                foreach ($p['rules'] ?? [] as $r) {
                    Assert::assertContains($r['field_id'], array_column($this->saved[$this->flow['column']]['fields'], 'id'));
                }
                $this->flow['branches'][$p['branch']] += $p;
                break;
            case 'approval.save_draft':
                // 和审批服务的启用检查一样严：不合格的存得下、启用不了
                Assert::assertNotSame([], $this->flow['nodes'], '空流程启用不了');
                foreach ($this->flow['nodes'] as $n) {
                    Assert::assertArrayHasKey('approver', $n);
                    $by = $n['approver'];
                    Assert::assertTrue(match ($by['source']) {
                        'member' => ($by['members'] ?? []) !== [], 'memberField' => ($by['field_id'] ?? '') !== '', 'deptLeader' => ($by['level'] ?? 1) > 0, 'initiator' => true, default => false,
                    }, '「'.$n['name'].'」没有说清谁来审批');
                }
                foreach ($this->flow['branches'] as $b) {
                    $last = $b['fallback'] ?? false;
                    Assert::assertSame($last, $b['name'] === '其他情况');
                    Assert::assertSame($last, ($b['rules'] ?? []) === [], '「'.$b['name'].'」的条件不对');
                }
                $this->flows[$this->flow['column']] = $this->flow;

                return ['evidence' => ['flow_id' => $this->next++, 'flow_updated_at' => 'now']];
        }

        return [];
    }

    // ---------- 小工具 ----------

    private function fresh(string $type): array
    {
        $d = FieldDefaults::for($type);

        return [
            'id' => 'fd'.($this->next++), 'label' => FieldTypeVocabulary::label($type), 'type' => $type, 'parent' => null, 'required' => false, 'visible' => true, 'readonly' => false,
            'span' => FieldTypeVocabulary::defaultSpan($type), 'description' => '', 'placeholder' => $d['placeholder'] ?? null, 'formula' => '', 'default' => null, 'source' => null, 'fill' => [],
        ] + (isset($d['options']) ? ['options' => array_column($d['options'], 'label')] : []);
    }

    private function at(string $id): int
    {
        foreach ($this->canvas as $i => $f) {
            if ($f['id'] === $id) {
                return $i;
            }
        }
        Assert::fail("画布上没有编号「{$id}」");
    }

    /** @return list<string> */
    private function paths(): array
    {
        $labels = array_column($this->canvas, 'label', 'id');

        return array_map(static fn (array $f): string => $f['parent'] === null ? $f['label'] : $labels[$f['parent']].'-'.$f['label'], $this->canvas);
    }
}
