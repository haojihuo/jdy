<?php

namespace Jdy2\TenantKit\Diff;

use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Support\Canonical;

/**
 * 两方差异（基线 base vs 沙箱 target），基于逻辑包。
 *
 * 一期有设计锁，生产在委托期间不会被并发修改，所以只需要两方差异（P5 §0-3）；
 * 出现「生产也改了」由 ConflictDetector 用指纹单独报，不在这里做三方合并。
 *
 * 输出：
 *   items   扁平清单：[{key, type, name, op, system, parent, changes?, fields?, ...}]
 *   tree    给审核页的树：系统 → 栏目（按父子）→ 表单（字段为子节点）/ 审批 / 打印 / 页面 / 发布配置
 *   summary 计数
 * 字段对齐用 code（P5 §3.4；code 是数据存储键，id 只是设计器标识），code 为空才退回 id。
 */
final class DiffBuilder
{
    /** 字段属性的中文名（审核页展示），其余属性显示原键名 */
    private const FIELD_LABELS = [
        'label' => '标题', 'type' => '类型', 'required' => '必填', 'visible' => '可见', 'readonly' => '只读',
        'description' => '描述', 'parentId' => '所属容器', 'order' => '顺序', 'layoutSpan' => '宽度', 'tabId' => '所在标签页',
    ];

    /** @return array{items: list<array<string, mixed>>, tree: list<array<string, mixed>>, summary: array<string, mixed>} */
    public function build(LogicalPackage $base, LogicalPackage $target, array $dataCounts = []): array
    {
        $items = [];
        $keys = array_unique(array_merge(array_keys($base->objects), array_keys($target->objects)));
        sort($keys, SORT_STRING);
        foreach ($keys as $key) {
            $b = $base->get($key);
            $t = $target->get($key);
            if ($b === null) {
                $items[$key] = $this->item($t, 'added');
            } elseif ($t === null) {
                $items[$key] = $this->item($b, 'removed');
            } elseif ($base->hashOf($key) !== $target->hashOf($key)) {
                $item = $this->item($t, 'modified');
                $item['changes'] = $this->changes($b, $t);
                if ($t['type'] === 'form') {
                    $item['fields'] = $this->fieldDiff($b, $t, $dataCounts[$key] ?? null);
                }
                $items[$key] = $item;
            }
        }
        // 新增表单的字段也列出来（审核人要看见新表单有哪些字段）
        foreach ($items as $key => $item) {
            if ($item['type'] === 'form' && $item['op'] === 'added') {
                $items[$key]['fields'] = $this->fieldDiff(null, $target->get($key), null);
            }
        }

        return [
            'items' => array_values($items),
            'tree' => $this->tree($base, $target, $items),
            'summary' => $this->summary($items),
        ];
    }

    /** @return array<string, mixed> */
    private function item(array $o, string $op): array
    {
        return [
            'key' => $o['key'],
            'type' => $o['type'],
            'name' => $o['name'],
            'op' => $op,
            'system' => $o['system'],
            'parent' => $o['parent'],
        ];
    }

    /** 对象级属性变更（表单只列表单级属性，字段走 fieldDiff） @return list<array<string, mixed>> */
    private function changes(array $b, array $t): array
    {
        $out = [];
        if ($b['parent'] !== $t['parent']) {
            $out[] = ['path' => 'parent', 'label' => '位置', 'before' => $b['parent'], 'after' => $t['parent']];
        }
        $bd = $b['data'];
        $td = $t['data'];
        if ($t['type'] === 'form') {
            unset($bd['fieldSchema'], $td['fieldSchema']);
        }
        if ($t['type'] === 'approval') {
            return array_merge($out, $this->nodeDiff($bd['flow'] ?? [], $td['flow'] ?? []));
        }
        if ($t['type'] === 'print') {
            foreach (['name' => '名称', 'is_default' => '默认模板'] as $k => $label) {
                if (($bd[$k] ?? null) !== ($td[$k] ?? null)) {
                    $out[] = ['path' => $k, 'label' => $label, 'before' => $bd[$k] ?? null, 'after' => $td[$k] ?? null];
                }
            }
            foreach (array_unique(array_merge(array_keys((array) ($bd['body'] ?? [])), array_keys((array) ($td['body'] ?? [])))) as $k) {
                if (Canonical::json($bd['body'][$k] ?? null) !== Canonical::json($td['body'][$k] ?? null)) {
                    $out[] = ['path' => 'body.'.$k, 'label' => $this->printLabel((string) $k), 'before' => $this->brief($bd['body'][$k] ?? null), 'after' => $this->brief($td['body'][$k] ?? null)];
                }
            }

            return $out;
        }
        foreach ($this->flatDiff($bd, $td) as $c) {
            $out[] = $c;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function flatDiff(array $b, array $t, string $prefix = ''): array
    {
        $out = [];
        foreach (array_unique(array_merge(array_keys($b), array_keys($t))) as $k) {
            $bv = $b[$k] ?? null;
            $tv = $t[$k] ?? null;
            if (Canonical::json($bv) === Canonical::json($tv)) {
                continue;
            }
            $path = $prefix === '' ? (string) $k : $prefix.'.'.$k;
            if (is_array($bv) && is_array($tv) && ! array_is_list($bv) && ! array_is_list($tv) && substr_count($path, '.') < 2) {
                $out = array_merge($out, $this->flatDiff($bv, $tv, $path));
            } else {
                $out[] = ['path' => $path, 'label' => self::FIELD_LABELS[$k] ?? (string) $k, 'before' => $bv, 'after' => $tv];
            }
        }

        return $out;
    }

    /**
     * 字段级差异。
     *
     * @return list<array<string, mixed>>
     */
    public function fieldDiff(?array $b, ?array $t, ?int $dataCount): array
    {
        $bf = $this->fieldsByCode($b['data']['fieldSchema'] ?? []);
        $tf = $this->fieldsByCode($t['data']['fieldSchema'] ?? []);
        $col = (string) preg_replace('/^form:/', '', (string) ($t['key'] ?? $b['key'] ?? ''));
        $out = [];
        foreach (array_unique(array_merge(array_keys($bf), array_keys($tf))) as $code) {
            $x = $bf[$code] ?? null;
            $y = $tf[$code] ?? null;
            $key = 'field:'.$col.'/'.$code;
            if ($x === null) {
                $out[] = ['key' => $key, 'type' => 'field', 'name' => (string) ($y['label'] ?? $code), 'op' => 'added', 'code' => $code, 'field_id' => $y['id'] ?? null, 'field_type' => $y['type'] ?? null];
            } elseif ($y === null) {
                $out[] = ['key' => $key, 'type' => 'field', 'name' => (string) ($x['label'] ?? $code), 'op' => 'removed', 'code' => $code, 'field_id' => $x['id'] ?? null, 'field_type' => $x['type'] ?? null, 'data_count' => $dataCount, 'removal_default' => 'hide'];
            } elseif (Canonical::json($x) !== Canonical::json($y)) {
                $tc = null;
                if (($x['type'] ?? '') !== ($y['type'] ?? '')) {
                    $tc = ['from' => (string) ($x['type'] ?? ''), 'to' => (string) ($y['type'] ?? ''), 'compatible' => FieldTypes::compatible((string) ($x['type'] ?? ''), (string) ($y['type'] ?? ''))];
                }
                $out[] = ['key' => $key, 'type' => 'field', 'name' => (string) ($y['label'] ?? $code), 'op' => 'modified', 'code' => $code, 'field_id' => $y['id'] ?? null, 'field_type' => $y['type'] ?? null, 'changes' => $this->flatDiff($x, $y), 'type_change' => $tc];
            }
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    public function fieldsByCode(mixed $fields): array
    {
        $out = [];
        foreach (is_array($fields) ? $fields : [] as $f) {
            if (! is_array($f)) {
                continue;
            }
            $code = (string) ($f['code'] ?? '');
            $code = $code !== '' ? $code : '#'.($f['id'] ?? count($out));
            $out[$code] = $f;
        }

        return $out;
    }

    /** 审批流：按节点 id 列新增 / 删除 / 修改的节点，settings 单列 @return list<array<string, mixed>> */
    private function nodeDiff(array $b, array $t): array
    {
        $out = [];
        $bn = [];
        $tn = [];
        foreach ((array) ($b['nodes'] ?? []) as $n) {
            $bn[(string) ($n['id'] ?? '')] = $n;
        }
        foreach ((array) ($t['nodes'] ?? []) as $n) {
            $tn[(string) ($n['id'] ?? '')] = $n;
        }
        foreach (array_unique(array_merge(array_keys($bn), array_keys($tn))) as $id) {
            $x = $bn[$id] ?? null;
            $y = $tn[$id] ?? null;
            if (Canonical::json($x) === Canonical::json($y)) {
                continue;
            }
            $label = '节点「'.(string) ($y['name'] ?? $x['name'] ?? $id).'」';
            $out[] = ['path' => 'nodes.'.$id, 'label' => $label.($x === null ? '（新增）' : ($y === null ? '（删除）' : '')), 'before' => $x, 'after' => $y];
        }
        if (array_keys($bn) !== array_keys($tn) && array_diff(array_keys($bn), array_keys($tn)) === [] && array_diff(array_keys($tn), array_keys($bn)) === []) {
            $out[] = ['path' => 'nodes.order', 'label' => '节点顺序', 'before' => array_keys($bn), 'after' => array_keys($tn)];
        }
        $bs = $b;
        $ts = $t;
        unset($bs['nodes'], $ts['nodes']);
        foreach ($this->flatDiff($bs, $ts) as $c) {
            $out[] = $c;
        }

        return $out;
    }

    private function printLabel(string $k): string
    {
        return ['cells' => '单元格', 'paper' => '纸张', 'merges' => '合并单元格', 'colWidths' => '列宽', 'rowHeights' => '行高', 'printOptions' => '打印选项', 'subformRegions' => '子表区域'][$k] ?? $k;
    }

    /** 打印模板的大块内容只给摘要（审核页另有前后预览） */
    private function brief(mixed $v): mixed
    {
        if (is_array($v)) {
            $json = Canonical::json($v);
            if (strlen($json) > 300) {
                return ['摘要' => (array_is_list($v) ? count($v).' 项' : count($v).' 个键'), 'hash' => substr(hash('sha256', $json), 0, 12)];
            }
        }

        return $v;
    }

    /**
     * @param  array<string, array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function tree(LogicalPackage $base, LogicalPackage $target, array $items): array
    {
        // 并集里所有对象，按 parent 挂；未变的父节点保留（op=unchanged）以便挂子节点，没有变化的叶子不进树
        $all = $base->objects;
        foreach ($target->objects as $k => $o) {
            $all[$k] = $o;
        }
        $nodes = [];
        foreach ($all as $k => $o) {
            $item = $items[$k] ?? null;
            $nodes[$k] = [
                'key' => $k,
                'type' => $o['type'],
                'name' => $o['name'],
                'op' => $item['op'] ?? 'unchanged',
                'is_new' => ! $base->has($k),
                'children' => [],
            ];
            if ($item !== null && isset($item['changes'])) {
                $nodes[$k]['changes'] = $item['changes'];
            }
            foreach ($item['fields'] ?? [] as $f) {
                $nodes[$k]['children'][] = array_filter([
                    'key' => $f['key'], 'type' => 'field', 'name' => $f['name'], 'op' => $f['op'],
                    'changes' => $f['changes'] ?? null, 'data_count' => $f['data_count'] ?? null,
                    'removal_default' => $f['removal_default'] ?? null, 'type_change' => $f['type_change'] ?? null,
                    'is_new' => $f['op'] === 'added', 'children' => [],
                ], static fn ($v) => $v !== null);
            }
        }
        $roots = [];
        // 先挂深层：按键排序后逐个挂到 parent 上（引用传递）
        $parentOf = [];
        foreach ($all as $k => $o) {
            $parentOf[$k] = $o['parent'];
        }
        $attach = function (string $k) use (&$nodes, &$attach, $parentOf): void {
            foreach ($nodes as $ck => $_) {
                if (($parentOf[$ck] ?? null) === $k && $ck !== $k) {
                    $attach($ck);
                    $nodes[$k]['children'][] = $nodes[$ck];
                }
            }
        };
        foreach ($all as $k => $o) {
            if ($o['parent'] === null || ! isset($all[$o['parent']])) {
                $attach($k);
                $roots[] = $nodes[$k];
            }
        }

        return array_values(array_filter(array_map([$this, 'prune'], $roots)));
    }

    /** 剪掉没有任何变化的子树 */
    private function prune(array $node): ?array
    {
        $kids = [];
        foreach ($node['children'] as $c) {
            $p = $this->prune($c);
            if ($p !== null) {
                $kids[] = $p;
            }
        }
        $node['children'] = $kids;
        if ($node['op'] === 'unchanged' && $kids === []) {
            return null;
        }

        return $node;
    }

    /** @param array<string, array<string, mixed>> $items */
    private function summary(array $items): array
    {
        $s = ['added' => 0, 'modified' => 0, 'removed' => 0, 'by_type' => []];
        foreach ($items as $i) {
            $s[$i['op']]++;
            $s['by_type'][$i['type']][$i['op']] = ($s['by_type'][$i['type']][$i['op']] ?? 0) + 1;
            foreach ($i['fields'] ?? [] as $f) {
                $s['by_type']['field'][$f['op']] = ($s['by_type']['field'][$f['op']] ?? 0) + 1;
            }
        }
        foreach ($s['by_type'] as $t => $c) {
            $s['by_type'][$t] = $c + ['added' => 0, 'modified' => 0, 'removed' => 0];
        }

        return $s;
    }
}
