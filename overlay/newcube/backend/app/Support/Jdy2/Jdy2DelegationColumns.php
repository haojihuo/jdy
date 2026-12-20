<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 委托第二批 W2（overlay 新增文件）：委托范围里「栏目」这一层的工具。
 *
 *  1. 栏目树 / 栏目列表按委托范围在网关裁剪（F §5 第 9 条）：第一批只靠 company-service 按 X-Delegate-Id 裁，
 *     company-service 的裁剪一旦失效（overlay 没叠上、影子成员登记的范围与 partner 不一致）就会把整棵树给出去。
 *     现在网关按 partner 的委托上下文再裁一遍：只留范围内栏目及其祖先分组；认不出的节点一律去掉（宁缺不漏）。
 *  2. 栏目类型（F §5 第 12 条）：流程表单（flow_form）以 submit_mode=submit 保存会在 forms-service 里直接启动审批，
 *     委托人不能这么做。类型向 company-service 的委托内部口 visible-tree 查（按影子成员登记裁过的树，带 node_type），缓存 60 秒。
 */
final class Jdy2DelegationColumns
{
    /** @return list<int> 范围内某系统下的栏目 id（任一操作） */
    public static function scopeColumnIds(array $ctx, int $systemId): array
    {
        $ids = [];
        foreach ((array) ($ctx['scopes']['data']['systems'] ?? []) as $s) {
            if (! is_array($s) || (int) ($s['system_id'] ?? 0) !== $systemId) {
                continue;
            }
            foreach ((array) ($s['columns'] ?? []) as $c) {
                if (is_array($c) && (int) ($c['column_id'] ?? 0) > 0 && array_intersect(['view', 'create', 'update', 'delete'], array_map('strval', (array) ($c['ops'] ?? []))) !== []) {
                    $ids[] = (int) $c['column_id'];
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * 裁剪栏目树或扁平栏目列表。响应可能是裸数组，也可能包在 data / tree / items 里。
     *
     * @param  list<int>  $keepIds
     */
    public static function trim(mixed $data, array $keepIds): mixed
    {
        $keep = array_fill_keys($keepIds, true);
        if (is_array($data) && array_is_list($data)) {
            return self::trimList($data, $keep);
        }
        if (! is_array($data)) {
            return $data;
        }
        foreach (['data', 'tree', 'items', 'list', 'columns'] as $k) {
            if (! is_array($data[$k] ?? null)) {
                continue;
            }
            $data[$k] = array_is_list($data[$k]) ? self::trimList($data[$k], $keep) : self::trim($data[$k], $keepIds);
        }

        return $data;
    }

    /**
     * @param  list<mixed>  $rows
     * @param  array<int, true>  $keep
     * @return list<array<string, mixed>>
     */
    private static function trimList(array $rows, array $keep): array
    {
        $nested = false;
        foreach ($rows as $r) {
            if (is_array($r) && array_key_exists('children', $r)) {
                $nested = true;
                break;
            }
        }

        return $nested ? self::trimTree($rows, $keep, 0) : self::trimFlat($rows, $keep);
    }

    /**
     * 树：叶子（非分组）在范围内才留；分组只在还有留下的子孙时留。
     *
     * @param  array<int, true>  $keep
     * @return list<array<string, mixed>>
     */
    private static function trimTree(array $nodes, array $keep, int $depth): array
    {
        if ($depth > 20) {
            return [];
        }
        $out = [];
        foreach ($nodes as $n) {
            if (! is_array($n) || (int) ($n['id'] ?? 0) <= 0) {
                continue;
            }
            $kids = is_array($n['children'] ?? null) ? self::trimTree($n['children'], $keep, $depth + 1) : [];
            if (self::isGroup($n)) {
                if ($kids !== []) {
                    $n['children'] = $kids;
                    $out[] = $n;
                }

                continue;
            }
            if (isset($keep[(int) $n['id']])) {
                if (array_key_exists('children', $n)) {
                    $n['children'] = $kids;
                }
                $out[] = $n;
            }
        }

        return $out;
    }

    /**
     * 扁平：范围内的栏目 + 它们沿 parent_id 往上的分组。
     *
     * @param  array<int, true>  $keep
     * @return list<array<string, mixed>>
     */
    private static function trimFlat(array $rows, array $keep): array
    {
        $byId = [];
        foreach ($rows as $r) {
            if (is_array($r) && (int) ($r['id'] ?? 0) > 0) {
                $byId[(int) $r['id']] = $r;
            }
        }
        $stay = [];
        foreach ($byId as $id => $r) {
            if (self::isGroup($r) || ! isset($keep[$id])) {
                continue;
            }
            $stay[$id] = true;
            $pid = (int) ($r['parent_id'] ?? 0);
            $guard = 0;
            while ($pid > 0 && isset($byId[$pid]) && ! isset($stay[$pid]) && $guard++ < 50) {
                if (! self::isGroup($byId[$pid])) {
                    break;
                }
                $stay[$pid] = true;
                $pid = (int) ($byId[$pid]['parent_id'] ?? 0);
            }
        }
        $out = [];
        foreach ($rows as $r) {
            if (is_array($r) && isset($stay[(int) ($r['id'] ?? 0)])) {
                $out[] = $r;
            }
        }

        return $out;
    }

    private static function isGroup(array $node): bool
    {
        return (string) ($node['node_type'] ?? $node['nodeType'] ?? '') === 'group';
    }

    /**
     * 栏目类型（form / flow_form / …）。问 company-service 的委托内部口（按影子成员登记裁过的树）。
     *
     * @return string|null null = 问不到（调用方 fail-closed）；'' = 树里没有这个栏目
     */
    public static function nodeType(Request $request, int $companyId, int $userId, int $delegationId, int $systemId, int $columnId): ?string
    {
        $key = 'jdy2:dlg:coltype:'.$delegationId.':'.$companyId.':'.$systemId.':'.$columnId;
        try {
            $cached = Cache::get($key);
            if (is_string($cached)) {
                return $cached;
            }
        } catch (Throwable) {
        }
        try {
            $r = Http::timeout(10)->acceptJson()
                ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/internal/jdy2/delegate/visible-tree', [
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'delegation_id' => $delegationId,
                    'system_id' => $systemId,
                ]);
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.column_type_unreachable', ['error' => $e->getMessage()]);

            return null;
        }
        $tree = $r->json('data.tree');
        if (! $r->successful() || ! is_array($tree)) {
            Log::warning('jdy2.delegation.column_type_bad_response', ['status' => $r->status(), 'system_id' => $systemId]);

            return null;
        }
        $type = self::findType($tree, $columnId, 0) ?? '';
        try {
            Cache::put($key, $type, 60);
        } catch (Throwable) {
        }

        return $type;
    }

    private static function findType(array $nodes, int $columnId, int $depth): ?string
    {
        if ($depth > 20) {
            return null;
        }
        foreach ($nodes as $n) {
            if (! is_array($n)) {
                continue;
            }
            if ((int) ($n['id'] ?? 0) === $columnId) {
                return (string) ($n['node_type'] ?? '');
            }
            if (is_array($n['children'] ?? null) && ($t = self::findType($n['children'], $columnId, $depth + 1)) !== null) {
                return $t;
            }
        }

        return null;
    }
}
