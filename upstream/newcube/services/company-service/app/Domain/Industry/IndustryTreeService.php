<?php

namespace App\Domain\Industry;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 行业字典树（newcube_company.industry）。
 *
 * 表本身按「物理插入顺序」编码层级：同一 (orderby,id) 为一个大类；
 * 每个 subid 组的首行是该组名称，其余行是下级明细。据此还原三级级联：
 *   一级 = 每个 (orderby,id) 组的首行标题（大类/门类名）
 *   二级 = 该 id 下各 subid 组的首行标题（中类名）
 *   三级 = subid 组内所有标题（含组头，作为可选叶子）
 * 完整路径 = 一级 / 二级 / 三级，与线上老系统一致。
 */
class IndustryTreeService
{
    private const CACHE_KEY = 'industry_tree_v3';

    /**
     * @return array{
     *   options: list<array<string, mixed>>,
     *   leaves: list<array{full_path: string, title: string, l1: string, l2: string}>
     * }
     */
    private function loadIndex(): array
    {
        return Cache::remember(self::CACHE_KEY, 3600, function () {
            // 依赖物理插入顺序，不能加 orderBy。
            $rows = DB::table('industry')
                ->where('isdel', '0')
                ->get(['orderby', 'id', 'subid', 'title']);

            /**
             * @var array<string, array{
             *   orderby: string, id: string, seq: int,
             *   subids: array<string, list<string>>
             * }> $idGroups
             */
            $idGroups = [];
            $seq = 0;

            foreach ($rows as $row) {
                $orderby = trim((string) $row->orderby);
                $title = trim((string) $row->title);
                if ($orderby === '' || $title === '') {
                    continue;
                }
                $id = trim((string) ($row->id ?? ''));
                $subid = trim((string) ($row->subid ?? ''));
                $key = $orderby.'|'.$id;

                if (! isset($idGroups[$key])) {
                    $idGroups[$key] = [
                        'orderby' => $orderby,
                        'id' => $id,
                        'seq' => $seq++,
                        'subids' => [],
                    ];
                }
                if (! isset($idGroups[$key]['subids'][$subid])) {
                    $idGroups[$key]['subids'][$subid] = [];
                }
                if (! in_array($title, $idGroups[$key]['subids'][$subid], true)) {
                    $idGroups[$key]['subids'][$subid][] = $title;
                }
            }

            // 一级顺序：门类(orderby) 升序 + 大类(id) 数值升序，贴合老系统平铺顺序。
            $ordered = array_values($idGroups);
            usort($ordered, static function (array $a, array $b): int {
                if ($a['orderby'] !== $b['orderby']) {
                    return strcmp($a['orderby'], $b['orderby']);
                }

                return (int) $a['id'] <=> (int) $b['id'];
            });

            $options = [];
            $leaves = [];

            foreach ($ordered as $group) {
                $subGroups = $group['subids'];
                if ($subGroups === []) {
                    continue;
                }

                $firstTitles = reset($subGroups);
                $l1Label = $firstTitles[0] ?? '';
                if ($l1Label === '') {
                    continue;
                }

                $l1Value = $group['orderby'].'|'.$group['id'];
                $l2Nodes = [];

                foreach ($subGroups as $subid => $titles) {
                    // 纯大类组头（如 渔业 单独一行）不作为二级。
                    if (count($titles) === 1 && $titles[0] === $l1Label) {
                        continue;
                    }

                    $l2Label = $titles[0];
                    $l2Value = $l1Value.'|'.$subid;
                    $l3Nodes = [];

                    foreach ($titles as $title) {
                        $fullPath = $l1Label.' / '.$l2Label.' / '.$title;
                        $l3Nodes[] = [
                            'value' => $fullPath,
                            'label' => $title,
                        ];
                        $leaves[] = [
                            'full_path' => $fullPath,
                            'title' => $title,
                            'l1' => $l1Label,
                            'l2' => $l2Label,
                        ];
                    }

                    $l2Nodes[] = [
                        'value' => $l2Value,
                        'label' => $l2Label,
                        'children' => $l3Nodes,
                    ];
                }

                if ($l2Nodes === []) {
                    continue;
                }

                $options[] = [
                    'value' => $l1Value,
                    'label' => $l1Label,
                    'children' => $l2Nodes,
                ];
            }

            return [
                'options' => $options,
                'leaves' => $leaves,
            ];
        });
    }

    public function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function cascaderOptions(): array
    {
        return $this->loadIndex()['options'];
    }

    /**
     * @return list<array{value: string, label: string, full_path: string}>
     */
    public function search(string $keyword, int $limit = 30): array
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return [];
        }

        $limit = max(1, min(50, $limit));
        $items = [];

        foreach ($this->loadIndex()['leaves'] as $leaf) {
            if (! $this->matchesKeyword($keyword, $leaf['title'], $leaf['full_path'])) {
                continue;
            }
            $items[] = [
                'value' => $leaf['full_path'],
                'label' => $leaf['full_path'],
                'full_path' => $leaf['full_path'],
            ];
            if (count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }

    private function matchesKeyword(string $keyword, string $title, string $fullPath): bool
    {
        if (function_exists('mb_stripos')) {
            return mb_stripos($title, $keyword) !== false || mb_stripos($fullPath, $keyword) !== false;
        }

        return stripos($title, $keyword) !== false || stripos($fullPath, $keyword) !== false;
    }
}
