<?php

namespace App\Market\Support;

use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\Report;
use Jdy2\TenantKit\Store\Db;

/**
 * 部门占位（总控第 2 波补充：MK 上架时清空部门并报 DEPARTMENT_CLEARED → 改为「部门占位 → 安装向导绑定本企业部门」）。
 * kit 的 Portable 层不改（契约 §5.3 白名单归 MK），MI 在 app/Market 里做：
 *
 * 导出（package_export）：
 *   1. Portabilizer 按 publish 模式导出（部门清空，report 里每处一条 DEPARTMENT_CLEARED {ref=对象业务键, path=JSON 路径}）；
 *   2. 同一逻辑包再按 mirror 模式导出一次（mirror 不清部门、业务键一致、JSON 结构一致），按 (对象, 路径) 取回原部门 id；
 *   3. 每个源部门发一个占位 dept:d1、dept:d2…（名字默认「部门 1」，可由打包向导传 dept_names 改成「安全管理部」这类岗位说明）；
 *      写进 manifest.departments = [{key, name, hint, used_by:[{object, path}]}] 与 manifest.department_slots = [{object, path, keys, as}]，
 *      manifest 在签名范围内，不进 contentHash（与 roles.used_by 同理，回环比对不受影响）。
 *   **源部门名不进包**（G2 会把它当泄漏）：只记在平台侧 pkg_builds.departments_json，供伙伴下一版沿用同一占位。
 * 安装（install / bundle_install / smoke_install）：
 *   向导（precheck 返回 wizard.departments）让企业把每个占位绑到本企业部门（可多选、可不绑）；
 *   install 前 apply() 把绑定的部门 id 按原形状（int / 数字串 / {id,name} / 单值）写回包内对象的原路径，再交给 PackageInstaller；
 *   没绑的占位照旧留空，列进「接下来要做的事」（todo）。绑定的部门 id 先按目标企业 org_dept 校验，不是本企业的一律丢弃。
 *
 * MK 若以后在 Portable 层原生支持（$dept 占位，同 $role），本类可退役：需要 MK 加的行写在 MI 交接单 §4。
 */
final class DeptPlaceholders
{
    /**
     * @param  array<int, array{name: string, path?: string}>  $sourceDepts  源企业部门（id → 名称），只进平台侧记录
     * @param  array<int|string, array{name?: string, hint?: string}>  $names  打包向导给占位起的名字（按源部门 id）
     * @return array{departments: list<array<string, mixed>>, slots: list<array<string, mixed>>, source: array<string, array<string, mixed>>}
     */
    public static function extract(PortablePackage $strict, PortablePackage $mirror, Report $report, array $sourceDepts = [], array $names = []): array
    {
        $slots = [];
        $keyOf = [];
        $departments = [];
        $source = [];
        foreach ($report->items as $it) {
            if (($it['code'] ?? '') !== 'DEPARTMENT_CLEARED' || ($it['ref'] ?? null) === null || ($it['path'] ?? null) === null) {
                continue;
            }
            $obj = (string) $it['ref'];
            $m = $mirror->get($obj);
            if ($m === null || ! $strict->has($obj)) {
                continue;
            }
            [$found, $value, $rel] = self::locate($m['data'], (string) $it['path']);
            if (! $found) {
                continue;
            }
            [$ids, $as] = self::idsOf($value);
            if ($ids === []) {
                continue;
            }
            $keys = [];
            foreach ($ids as $id) {
                if (! isset($keyOf[$id])) {
                    $n = count($keyOf) + 1;
                    $keyOf[$id] = 'dept:d'.$n;
                    $nm = $names[$id] ?? [];
                    $departments[$keyOf[$id]] = ['key' => $keyOf[$id], 'name' => mb_substr((string) ($nm['name'] ?? ('部门 '.$n)), 0, 40),
                        'hint' => mb_substr((string) ($nm['hint'] ?? ''), 0, 200), 'used_by' => []];
                    $source[$keyOf[$id]] = ['source_dept_id' => $id, 'source_name' => (string) ($sourceDepts[$id]['name'] ?? '')];
                }
                $keys[] = $keyOf[$id];
            }
            $slots[] = ['object' => $obj, 'path' => $rel, 'keys' => array_values(array_unique($keys)), 'as' => $as];
            foreach (array_unique($keys) as $k) {
                $departments[$k]['used_by'][] = ['object' => $obj, 'name' => (string) ($m['name'] ?? $obj), 'path' => $rel];
            }
        }

        return ['departments' => array_values($departments), 'slots' => $slots, 'source' => $source];
    }

    /** 把占位写进 manifest（签名范围内） */
    public static function stamp(PortablePackage $pkg, array $extracted): void
    {
        if ($extracted['departments'] === []) {
            unset($pkg->manifest['departments'], $pkg->manifest['department_slots']);

            return;
        }
        $pkg->manifest['departments'] = $extracted['departments'];
        $pkg->manifest['department_slots'] = $extracted['slots'];
    }

    /** @return list<array{key: string, name: string, hint: string, used_by: list<array<string, string>>}> 向导要绑定的部门占位 */
    public static function placeholders(PortablePackage $pkg): array
    {
        return array_values((array) ($pkg->manifest['departments'] ?? []));
    }

    /**
     * 安装前写回绑定。
     *
     * @param  array<string, list<int|string|array>>  $bindings  dept:dX → [部门 id…]（也接受 {id,name}）
     * @param  array<int, array{name: string}>  $targetDepts  目标企业部门（校验归属 + 回填名称）
     * @return array{applied: int, unbound: list<array{key: string, name: string, used_by: list<array<string, string>>}>, rejected: list<string>}
     */
    public static function apply(PortablePackage $pkg, array $bindings, array $targetDepts): array
    {
        $slots = (array) ($pkg->manifest['department_slots'] ?? []);
        $rejected = [];
        $bound = [];
        foreach ($bindings as $key => $list) {
            if (! str_starts_with((string) $key, 'dept:')) {
                continue;
            }
            foreach ((array) $list as $d) {
                $id = (int) (is_array($d) ? ($d['id'] ?? 0) : $d);
                if ($id > 0 && isset($targetDepts[$id])) {
                    $bound[(string) $key][$id] = $id;
                } else {
                    $rejected[] = (string) $key.'#'.$id;
                }
            }
        }
        $applied = 0;
        foreach ($slots as $s) {
            $ids = [];
            foreach ((array) $s['keys'] as $k) {
                foreach ($bound[$k] ?? [] as $id) {
                    $ids[$id] = $id;
                }
            }
            if ($ids === [] || ! $pkg->has((string) $s['object'])) {
                continue;
            }
            $value = self::shape(array_values($ids), (string) $s['as'], $targetDepts);
            $obj = $pkg->objects[(string) $s['object']];
            if (self::write($obj['data'], (string) $s['path'], $value)) {
                $pkg->objects[(string) $s['object']] = $obj;
                $applied++;
            }
        }
        $unbound = [];
        foreach (self::placeholders($pkg) as $p) {
            if (($bound[$p['key']] ?? []) === []) {
                $unbound[] = ['key' => (string) $p['key'], 'name' => (string) $p['name'], 'used_by' => (array) ($p['used_by'] ?? [])];
            }
        }

        return ['applied' => $applied, 'unbound' => $unbound, 'rejected' => $rejected];
    }

    /** 绑定写成 bindings 里的「dept:*」键（MF1 可以和角色放在同一个 bindings 里，MA 原样透传） */
    public static function splitBindings(array $bindings): array
    {
        $roles = [];
        $depts = [];
        foreach ($bindings as $k => $v) {
            if (str_starts_with((string) $k, 'dept:')) {
                $depts[(string) $k] = (array) $v;
            } else {
                $roles[(string) $k] = $v;
            }
        }

        return [$roles, $depts];
    }

    /**
     * 按 report 路径（"$.a.0.b"）在对象 data 里找值。适配器只对子树做 toPortable 时（数据流的 nodes）路径相对子树，依次试 data / data.nodes。
     *
     * @return array{0: bool, 1: mixed, 2: string} [找到, 值, 相对 data 的路径]
     */
    public static function locate(array $data, string $path): array
    {
        foreach (['', 'nodes'] as $prefix) {
            $p = $prefix === '' ? $path : '$.'.$prefix.substr($path, 1);
            [$ok, $v] = self::get($data, $p);
            if ($ok) {
                return [true, $v, $p];
            }
        }

        return [false, null, $path];
    }

    private static function segments(string $path): array
    {
        $p = ltrim($path, '$');

        return $p === '' ? [] : explode('.', ltrim($p, '.'));
    }

    private static function get(array $data, string $path): array
    {
        $cur = $data;
        foreach (self::segments($path) as $seg) {
            if (! is_array($cur) || ! array_key_exists($seg, $cur)) {
                return [false, null];
            }
            $cur = $cur[$seg];
        }

        return [true, $cur];
    }

    private static function write(array &$data, string $path, mixed $value): bool
    {
        $segs = self::segments($path);
        if ($segs === []) {
            return false;
        }
        $cur = &$data;
        foreach ($segs as $i => $seg) {
            if (! is_array($cur) || ! array_key_exists($seg, $cur)) {
                return false;
            }
            if ($i === count($segs) - 1) {
                $cur[$seg] = $value;

                return true;
            }
            $cur = &$cur[$seg];
        }

        return false;
    }

    /** @return array{0: list<int>, 1: string} 部门 id 与原形状 */
    private static function idsOf(mixed $v): array
    {
        if (is_int($v) || (is_string($v) && ctype_digit($v))) {
            return [(int) $v > 0 ? [(int) $v] : [], is_int($v) ? 'scalar_int' : 'scalar_str'];
        }
        if (! is_array($v)) {
            return [[], 'int'];
        }
        $ids = [];
        $as = 'int';
        foreach ($v as $el) {
            if (is_array($el) && isset($el['id'])) {
                $ids[] = (int) $el['id'];
                $as = is_int($el['id']) ? 'obj_int' : 'obj_str';
            } elseif (is_int($el)) {
                $ids[] = $el;
                $as = 'int';
            } elseif (is_string($el) && ctype_digit($el)) {
                $ids[] = (int) $el;
                $as = 'str';
            }
        }

        return [array_values(array_unique(array_filter($ids, static fn ($i) => $i > 0))), $as];
    }

    private static function shape(array $ids, string $as, array $depts): mixed
    {
        return match ($as) {
            'scalar_int' => $ids[0],
            'scalar_str' => (string) $ids[0],
            'str' => array_map('strval', $ids),
            'obj_int' => array_map(static fn ($i) => ['id' => $i, 'name' => (string) ($depts[$i]['name'] ?? '')], $ids),
            'obj_str' => array_map(static fn ($i) => ['id' => (string) $i, 'name' => (string) ($depts[$i]['name'] ?? '')], $ids),
            default => $ids,
        };
    }

    /**
     * 企业部门（org_dept，只读；表不存在返回空）。
     *
     * @return array<int, array{id: int, name: string, parent_id: int, path: string}>
     */
    public static function companyDepartments(Db $db): array
    {
        if (! $db->hasTable('org_dept')) {
            return [];
        }
        $out = [];
        try {
            $rows = $db->select('SELECT * FROM '.$db->q('org_dept').' LIMIT 5000');
        } catch (\Throwable) {
            return [];
        }
        foreach ($rows as $r) {
            if (! empty($r['deleted_at']) || (isset($r['status']) && (string) $r['status'] === '0')) {
                continue;
            }
            $id = (int) ($r['id'] ?? 0);
            if ($id > 0) {
                $out[$id] = ['id' => $id, 'name' => (string) ($r['name'] ?? ''), 'parent_id' => (int) ($r['parent_id'] ?? 0), 'path' => (string) ($r['path'] ?? '')];
            }
        }

        return $out;
    }
}
