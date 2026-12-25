<?php

namespace Jdy2\TenantKit\Inventory;

use Jdy2\TenantKit\Portable\PortablePackage;

/**
 * 结构清单 inventory.json（M3 §3.1 第 6 步）：每张表单的字段（label、type、code、是否必填、选项数）、审批节点、打印模板名、
 * 数据流输入输出、AI 小工具说明、消息、单据转换。详情页结构可视化、搜索字段词表、「装到我这儿行不行」字段匹配、
 * G8 结构指纹都读这一份，**不再解析正文**。
 */
final class InventoryBuilder
{
    /** @return array<string, mixed> */
    public function build(PortablePackage $pkg): array
    {
        $forms = [];
        foreach ($pkg->ofType('form') as $k => $f) {
            $col = $pkg->get((string) $f['parent']);
            $slug = substr($k, 5);
            $fields = [];
            foreach ((array) ($f['data']['fieldSchema'] ?? []) as $x) {
                if (! is_array($x)) {
                    continue;
                }
                $opts = [];
                foreach ((array) ($x['specialSettings']['options'] ?? []) as $o) {
                    $opts[] = is_array($o) ? (string) ($o['label'] ?? $o['value'] ?? '') : (string) $o;
                }
                $fields[] = [
                    'label' => (string) ($x['label'] ?? ''),
                    'type' => (string) ($x['type'] ?? ''),
                    'code' => (string) ($x['code'] ?? ''),
                    'required' => (bool) ($x['required'] ?? false),
                    'visible' => ($x['visible'] ?? true) !== false,
                    'options' => count($opts),
                    'option_labels' => $opts,
                ];
            }
            $flow = $pkg->get('flow:'.$slug);
            $nodes = [];
            foreach ((array) ($flow['data']['flow']['nodes'] ?? []) as $n) {
                if (is_array($n)) {
                    $nodes[] = ['id' => (string) ($n['id'] ?? ''), 'name' => (string) ($n['name'] ?? ''), 'type' => (string) ($n['type'] ?? '')];
                }
            }
            $prints = [];
            foreach ($pkg->ofType('print') as $pk => $p) {
                if ($p['parent'] === $f['parent']) {
                    $prints[] = ['key' => $pk, 'name' => (string) $p['name']];
                }
            }
            $forms[] = [
                'key' => $k,
                'column' => $f['parent'],
                'name' => (string) $f['name'],
                'node_type' => (string) ($col['data']['node_type'] ?? 'form'),
                'field_count' => count($fields),
                'fields' => $fields,
                'flow' => $flow !== null ? ['nodes' => $nodes] : null,
                'prints' => $prints,
            ];
        }
        $pages = [];
        foreach ($pkg->ofType('page') as $k => $p) {
            $uses = array_values(array_filter(PortablePackage::refsIn($p['data']), static fn (string $r) => str_starts_with($r, 'df:')));
            $pages[] = ['key' => $k, 'name' => (string) $p['name'], 'kind' => (string) ($p['data']['kind'] ?? ''), 'widgets' => count((array) ($p['data']['schema']['widgets'] ?? [])), 'uses' => $uses];
        }
        $dataflows = [];
        foreach ($pkg->ofType('dataflow') as $k => $d) {
            $inputs = [];
            $outputs = [];
            foreach ((array) ($d['data']['nodes'] ?? []) as $n) {
                if (($n['type'] ?? '') === 'input') {
                    $inputs = array_merge($inputs, array_values(array_filter(PortablePackage::refsIn($n['config'] ?? []), static fn ($r) => str_starts_with($r, 'col:') || str_starts_with($r, 'ds:'))));
                }
                if (($n['type'] ?? '') === 'output') {
                    $outputs = array_values(array_map('strval', (array) ($n['config']['output_visible_fields'] ?? [])));
                }
            }
            $dataflows[] = ['key' => $k, 'name' => (string) $d['name'], 'inputs' => array_values(array_unique($inputs)), 'outputs' => $outputs, 'schedule' => $d['data']['schedule'] ?? null];
        }
        $simple = static function (string $type, array $fields) use ($pkg): array {
            $out = [];
            foreach ($pkg->ofType($type) as $k => $o) {
                $row = ['key' => $k, 'name' => (string) $o['name']];
                foreach ($fields as $f) {
                    $row[$f] = $o['data'][$f] ?? null;
                }
                $out[] = $row;
            }

            return $out;
        };
        $vocab = [];
        foreach ($forms as $f) {
            foreach ($f['fields'] as $x) {
                if ($x['label'] !== '') {
                    $vocab[$x['label']] = true;
                }
            }
        }

        return [
            'kind' => $pkg->kind(),
            'counts' => $this->counts($pkg),
            'forms' => $forms,
            'pages' => $pages,
            'dataflows' => $dataflows,
            'ai_tools' => $simple('ai_tool', ['description', 'reads', 'writes']),
            'messages' => $simple('message', ['types', 'level']),
            'docgen' => $simple('docgen', ['split_mode']),
            'qrcodes' => $simple('qrcode', ['purpose', 'generation_mode']),
            'demo' => array_map(static fn (array $d) => ['key' => $d['key'], 'records' => count((array) ($d['data']['records'] ?? []))], array_values($pkg->ofType('demo'))),
            'roles' => array_map(static fn (array $r) => ['key' => $r['key'], 'name' => $r['name'], 'used_by' => $r['used_by'] ?? []], (array) ($pkg->manifest['roles'] ?? [])),
            'requires_fields' => $pkg->manifest['requires']['fields'] ?? [],
            'field_vocab' => array_keys($vocab),
            'option_refs' => $this->optionRefs($pkg),
        ];
    }

    /** @return array<string, int> */
    private function counts(PortablePackage $pkg): array
    {
        $c = [];
        foreach ($pkg->objects as $o) {
            $c[$o['type']] = ($c[$o['type']] ?? 0) + 1;
        }
        ksort($c);

        return $c;
    }

    /**
     * 可本地化选项（M3 §4.4）：字段选项值在审批条件、数据流公式 / 过滤里被直接引用的位置，安装向导改选项时一起替换。
     *
     * @return list<array{form: string, code: string, option: string, refs: list<string>}>
     */
    private function optionRefs(PortablePackage $pkg): array
    {
        $out = [];
        foreach ((array) ($pkg->manifest['localizable'] ?? []) as $l) {
            $form = $pkg->get((string) $l['form']);
            if ($form === null) {
                continue;
            }
            foreach ((array) ($form['data']['fieldSchema'] ?? []) as $f) {
                if (($f['code'] ?? null) !== $l['code']) {
                    continue;
                }
                foreach ((array) ($f['specialSettings']['options'] ?? []) as $o) {
                    $label = is_array($o) ? (string) ($o['label'] ?? '') : (string) $o;
                    if ($label === '') {
                        continue;
                    }
                    $refs = [];
                    foreach ($pkg->objects as $k => $obj) {
                        if ($k !== $l['form'] && in_array($obj['type'], ['approval', 'dataflow', 'message', 'docgen', 'page'], true) && self::mentions($obj['data'], $label)) {
                            $refs[] = $k;
                        }
                    }
                    $out[] = ['form' => (string) $l['form'], 'code' => (string) $l['code'], 'option' => $label, 'refs' => $refs];
                }
            }
        }

        return $out;
    }

    private static function mentions(mixed $v, string $needle): bool
    {
        if (is_string($v)) {
            return $v === $needle || str_contains($v, "'".$needle."'") || str_contains($v, '"'.$needle.'"');
        }
        if (is_array($v)) {
            foreach ($v as $x) {
                if (self::mentions($x, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** manifest.inventory 摘要 @param array<string, mixed> $inv */
    public static function summary(array $inv): array
    {
        return [
            'counts' => $inv['counts'] ?? [],
            'forms' => array_map(static fn (array $f) => ['key' => $f['key'], 'name' => $f['name'], 'fields' => $f['field_count']], (array) ($inv['forms'] ?? [])),
        ];
    }
}
