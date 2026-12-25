<?php

namespace App\Domain\Generation\Import;

use App\Publish\Sync\SyncSteps;

/**
 * 「继续发布」时到底该往平台上写哪一版，以及写完之后平台真正是什么样子。
 *
 * 导入器按地址簿跳过已经建好的对象，所以续传拿最新蓝图去导，已建好的那几张表单仍是旧内容；
 * 可收尾时又把最新蓝图记成「已落库」，之后同步一比没有差异 —— 建了一半之后对已建表单的修改就此丢掉，
 * 也没有任何提示（E3 隐患 1）。
 *
 * 这里把两版拼成一份「平台真实样子」：
 *   - 已经建好的对象：用当初建它的那一版（base）；
 *   - 还没建的：用最新那一版，客户刚让 AI 修好的就在这次补上；最新一版里已经删掉的不再建；
 *   - 建了草稿但没启用 / 没发布成功的：内容改过就用最新的，并标 stale，让导入器先存新内容再启用；
 *   - 还没建的挂件（打印、审批、报表、页面、生成规则）用到了「已建好但后来又改过」的表单：这次先不建，
 *     留给同步。否则会拿新审批去配旧表单（审批人那一项还不存在），中间有一段时间没人能批。
 *
 * 用它续传、也把它记成「已落库」，剩下的差异自然显示成「有改动没同步」。
 *
 * 只看结构，不看业务；不碰数据库。
 */
final class AsBuilt
{
    /** 列表型挂件：蓝图键 => [地址簿键, 对象在地址簿里的名字取自哪一项] */
    private const LISTS = [
        'print_templates' => ['prints', 'name'],
        'approval_flows' => ['flows', '__columnKey'],
        'data_flows' => ['data_flows', 'pattern_code'],
        'dashboards' => ['pages', '__columnKey'],
        'aggregate_pages' => ['pages', '__columnKey'],
        'doc_rules' => ['doc_rules', 'key'],
    ];

    /**
     * @param  array<string, mixed>  $base  已建对象当初用的那一版
     * @param  array<string, mixed>  $latest  最新蓝图
     * @param  array<string, mixed>  $idMap  地址簿
     * @return array{blueprint: array<string, mixed>, same: bool, stale: array<string, list<string>>}
     *                                                                                                same：拼出来和最新蓝图一样（改动都落在还没建的对象上），直接用最新那一版就行
     */
    public static function compose(array $base, array $latest, array $idMap): array
    {
        $out = $latest;
        $stale = [];

        if (self::idOf($idMap['app'] ?? null) > 0 && isset($base['app'])) {
            $out['app'] = $base['app'];
        }

        // ---- 栏目：已建的照旧（后来删掉的也留着，同步时才会真的去删） ----
        $builtColumns = self::builtKeys($idMap, 'columns');
        $baseColumns = self::keyed($base['columns'] ?? null, 'key');
        $columns = [];

        foreach (self::keyed($latest['columns'] ?? null, 'key') as $key => $column) {
            $columns[$key] = isset($builtColumns[$key], $baseColumns[$key]) ? $baseColumns[$key] : $column;
        }
        foreach ($baseColumns as $key => $column) {
            if (isset($builtColumns[$key]) && ! isset($columns[$key])) {
                $columns[$key] = $column;
            }
        }
        // 新栏目挂在旧分组下没问题；已建栏目的旧上级一定也已建好（父在子前），不会断
        $out['columns'] = array_values($columns);

        // ---- 表单 ----
        $builtForms = self::builtKeys($idMap, 'definitions');
        $baseForms = is_array($base['forms'] ?? null) ? $base['forms'] : [];
        $forms = is_array($latest['forms'] ?? null) ? $latest['forms'] : [];
        $changed = [];

        foreach ($baseForms as $key => $form) {
            $key = (string) $key;
            if (! isset($builtForms[$key]) || ! is_array($form)) {
                continue;
            }
            if (! is_array($forms[$key] ?? null) || ! SyncSteps::sameSchema($forms[$key], $form)) {
                $changed[] = $key;
            }
            $forms[$key] = $form;
        }
        $out['forms'] = $forms;

        // ---- 挂件 ----
        $dropped = [];
        foreach (self::LISTS as $listKey => [$mapKey, $nameKey]) {
            $before = self::keyed($base[$listKey] ?? null, $nameKey);
            $now = self::keyed($latest[$listKey] ?? null, $nameKey);
            $map = is_array($idMap[$mapKey] ?? null) ? $idMap[$mapKey] : [];
            $items = [];

            foreach ($now + $before as $key => $ignored) {
                $key = (string) $key;
                $state = self::state($map[$key] ?? null);

                if ($state === 'done') {
                    // 地址簿里有、base 里没有的（几趟之间换过名字）按最新的算
                    $items[] = $before[$key] ?? $now[$key];

                    continue;
                }
                if (! isset($now[$key])) {
                    continue;
                }
                if (self::mentions($now[$key], $changed)
                    || ($listKey === 'aggregate_pages' && isset($dropped[(string) ($now[$key]['pattern_code'] ?? '')]))) {
                    if ($listKey === 'data_flows') {
                        $dropped[$key] = true;
                    }

                    continue;
                }
                $items[] = $now[$key];
                if ($state === 'draft' && json_encode($now[$key]) !== json_encode($before[$key] ?? null)) {
                    $stale[$mapKey][] = $key;
                }
            }

            if ($items !== [] || array_key_exists($listKey, $latest)) {
                $out[$listKey] = $items;
            }
        }

        return ['blueprint' => $out, 'same' => self::sameStructure($out, $latest), 'stale' => $stale];
    }

    /**
     * 地址簿里把 stale 的草稿标出来，导入器看到就先存新内容。
     *
     * @param  array<string, mixed>  $idMap
     * @param  array<string, list<string>>  $stale
     * @return array<string, mixed>
     */
    public static function markStale(array $idMap, array $stale): array
    {
        foreach ($stale as $mapKey => $keys) {
            foreach ($keys as $key) {
                if (is_array($idMap[$mapKey][$key] ?? null)) {
                    $idMap[$mapKey][$key]['stale'] = true;
                }
            }
        }

        return $idMap;
    }

    /** 两版在「会落到平台上的东西」上是不是一样（自检结果、说明文字这些不算） */
    public static function sameStructure(array $a, array $b): bool
    {
        if ((string) ($a['app']['name'] ?? '') !== (string) ($b['app']['name'] ?? '')) {
            return false;
        }
        $columnsA = SyncSteps::columnsByKey($a);
        $columnsB = SyncSteps::columnsByKey($b);
        ksort($columnsA);
        ksort($columnsB);
        if ($columnsA !== $columnsB) {
            return false;
        }

        $formsA = is_array($a['forms'] ?? null) ? $a['forms'] : [];
        $formsB = is_array($b['forms'] ?? null) ? $b['forms'] : [];
        if (array_diff_key($formsA, $formsB) !== [] || array_diff_key($formsB, $formsA) !== []) {
            return false;
        }
        foreach ($formsA as $key => $form) {
            if (is_array($form) && ! SyncSteps::sameSchema($form, $formsB[$key])) {
                return false;
            }
        }

        foreach (self::LISTS as $listKey => [, $nameKey]) {
            $itemsA = self::keyed($a[$listKey] ?? null, $nameKey);
            $itemsB = self::keyed($b[$listKey] ?? null, $nameKey);
            ksort($itemsA);
            ksort($itemsB);
            if (json_encode($itemsA) !== json_encode($itemsB)) {
                return false;
            }
        }

        return true;
    }

    /** 这个对象里有没有提到这几张表单（按稳定 key 找，前后不能还连着字母数字，免得 a 认成 ab） */
    public static function mentions(array $item, array $formKeys): bool
    {
        if ($formKeys === []) {
            return false;
        }
        $keys = implode('|', array_map(static fn (string $k): string => preg_quote($k, '/'), $formKeys));

        return preg_match('/(?<![A-Za-z0-9_])(?:'.$keys.')(?![A-Za-z0-9_])/', (string) json_encode($item, JSON_UNESCAPED_UNICODE)) === 1;
    }

    /** @return 'none'|'draft'|'done' */
    private static function state(mixed $entry): string
    {
        if (self::idOf($entry) <= 0) {
            return 'none';
        }
        if (is_array($entry) && (($entry['enabled'] ?? true) === false || ($entry['published'] ?? true) === false)) {
            return 'draft';
        }

        return 'done';
    }

    private static function idOf(mixed $entry): int
    {
        return (int) (is_array($entry) ? ($entry['id'] ?? 0) : $entry);
    }

    /** @return array<string, true> */
    private static function builtKeys(array $idMap, string $kind): array
    {
        $out = [];
        foreach (is_array($idMap[$kind] ?? null) ? $idMap[$kind] : [] as $key => $id) {
            if (self::idOf($id) > 0) {
                $out[(string) $key] = true;
            }
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private static function keyed(mixed $items, string $nameKey): array
    {
        $out = [];
        foreach (is_array($items) ? $items : [] as $item) {
            $key = is_array($item) ? (string) ($item[$nameKey] ?? '') : '';
            if ($key !== '') {
                $out[$key] = $item;
            }
        }

        return $out;
    }
}
