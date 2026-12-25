<?php

namespace App\Market\Services;

use App\Market\Support\PackageRepository;
use App\Models\Task;
use App\Tenant\TenantConnections;
use Jdy2\TenantKit\Portable\PortablePackage;

/**
 * 打新版本用的只读信息（market → builds/{id}/report?with=source|diff|systems；不带 with 时原接口返回不变）：
 *   source  这次构建当时从哪个系统、带哪些角色打的包，以及源系统现在的栏目和包里的比多了 / 少了 / 改名了什么
 *   diff    两次构建的包逐对象比：新增、删除、内容变了，菜单带不带顺序
 */
final class ReleaseInfo
{
    public function __construct(private readonly PackageRepository $repo, private readonly TenantConnections $tenants) {}

    public function source(object $build): array
    {
        $p = (array) (Task::query()->find((int) $build->task_id)?->payload ?? []);
        $company = (int) $build->source_company_id;
        $system = (int) ($p['system_id'] ?? 0);
        $out = ['company_id' => $company, 'system_id' => $system, 'system_name' => null, 'exists' => false, 'plain' => $this->plain($p), 'columns' => null,
            'roles' => array_values(array_map(static fn ($r) => ['key' => (string) ($r['key'] ?? ''), 'name' => (string) ($r['name'] ?? ''),
                'members' => array_values(array_map('intval', (array) ($r['members'] ?? [])))], array_filter((array) ($p['roles'] ?? []), 'is_array')))];
        if ($company <= 0 || $system <= 0) {
            return $out;
        }
        $db = $this->tenants->db($company);
        $app = $db->first('SELECT id, name FROM system_apps WHERE id = ?', [$system]);
        if ($app === null) {
            return $out;
        }
        $out['exists'] = true;
        $out['system_name'] = (string) $app['name'];
        $live = [];
        foreach ($db->select('SELECT id, parent_id, node_type, name FROM '.$db->q($this->tenants->names()->columns($system)).' WHERE system_app_id = ? AND deleted_at IS NULL ORDER BY sort_no, id', [$system]) as $c) {
            $live[(int) $c['id']] = $c;
        }
        $keyOf = []; // 栏目 id → 包里的键
        foreach ((array) json_decode((string) $build->keys_json, true) as $key => $src) {
            if (is_string($src) && preg_match('/^col:(\d+)$/', $src, $m)) {
                $keyOf[(int) $m[1]] = (string) $key;
            }
        }
        $names = [];
        try {
            foreach ($this->repo->read((string) $build->blob_sha256, false)['package']->ofType('column') as $o) {
                $names[$o['key']] = (string) $o['name'];
            }
        } catch (\Throwable) {
            return $out; // 上一版的包读不到：不猜，columns 留空
        }
        $skip = self::notPacked($live);
        $cols = ['added' => [], 'removed' => [], 'renamed' => []];
        foreach ($live as $id => $c) {
            if (! isset($keyOf[$id])) {
                if (! isset($skip[$id])) {
                    $cols['added'][] = ['name' => (string) $c['name'], 'node_type' => (string) $c['node_type'], 'path' => self::path($live, $id)];
                }
            } elseif (isset($names[$keyOf[$id]]) && $names[$keyOf[$id]] !== (string) $c['name']) {
                $cols['renamed'][] = ['from' => $names[$keyOf[$id]], 'to' => (string) $c['name']];
            }
        }
        foreach ($keyOf as $id => $key) {
            if (! isset($live[$id])) {
                $cols['removed'][] = ['name' => $names[$key] ?? $key];
            }
        }
        $out['columns'] = $cols;

        return $out;
    }

    public function diff(object $build, object $base): array
    {
        $new = $this->repo->read((string) $build->blob_sha256, false)['package'];
        $old = $this->repo->read((string) $base->blob_sha256, false)['package'];
        $item = static fn (PortablePackage $p, string $k): array => ['type' => (string) $p->objects[$k]['type'], 'name' => (string) $p->objects[$k]['name'],
            'under' => (string) ($p->objects[(string) $p->objects[$k]['parent']]['name'] ?? '')];
        $out = ['added' => [], 'removed' => [], 'changed' => []];
        foreach (array_keys($new->objects) as $k) {
            if (! isset($old->objects[$k])) {
                $out['added'][] = $item($new, $k);
            } elseif ($new->hashOf($k) !== $old->hashOf($k)) {
                $out['changed'][] = $item($new, $k);
            }
        }
        foreach (array_keys($old->objects) as $k) {
            if (! isset($new->objects[$k])) {
                $out['removed'][] = $item($old, $k);
            }
        }

        return $out + ['base_version' => (string) $base->version, 'total' => count($new->objects), 'menu' => self::menu($new), 'base_menu' => self::menu($old)];
    }

    /** @param int[] $tasks @return array<int, int> 打包任务 id → 来源系统 id */
    public function systems(array $tasks): array
    {
        $out = [];
        foreach (Task::query()->whereIn('id', $tasks)->where('kind', 'package_export')->get(['id', 'payload']) as $t) {
            $s = (int) (((array) $t->payload)['system_id'] ?? 0);
            $s > 0 && $out[(int) $t->id] = $s;
        }

        return $out;
    }

    /** 打包参数里除了系统和角色还有没有别的（部门名、依赖、迁移…）：页面只会带系统和角色，有别的就不能照抄 */
    private function plain(array $p): bool
    {
        return array_filter(array_intersect_key($p, array_flip(['anchor', 'requires', 'migrations', 'adapter_options']))) === [] && (array) ($p['dept_names'] ?? []) === [];
    }

    /** @return array{columns: int, sorted: int} 菜单栏目数、其中带顺序的 */
    private static function menu(PortablePackage $p): array
    {
        $c = $p->ofType('column');

        return ['columns' => count($c), 'sorted' => count(array_filter($c, static fn ($o) => isset($o['meta']['sort'])))];
    }

    /** 不随包走的栏目：自定义页面、以及子栏目全是自定义页面的分组（同 Portabilizer::withoutCustomPages） @return array<int, true> */
    private static function notPacked(array $live): array
    {
        $skip = [];
        foreach ($live as $id => $c) {
            if ($c['node_type'] === 'custom_page') {
                $skip[$id] = true;
            }
        }
        for ($more = $skip !== []; $more;) {
            $more = false;
            foreach ($live as $id => $c) {
                if (isset($skip[$id])) {
                    continue;
                }
                $kids = array_filter($live, static fn ($x) => (int) $x['parent_id'] === $id);
                if (isset($skip[(int) $c['parent_id']]) || ($c['node_type'] === 'group' && $kids !== [] && array_diff_key($kids, $skip) === [])) {
                    $skip[$id] = $more = true;
                }
            }
        }

        return $skip;
    }

    private static function path(array $live, int $id): string
    {
        $out = [];
        for ($i = 0; $i < 20 && isset($live[$id]); $i++) {
            array_unshift($out, (string) $live[$id]['name']);
            $id = (int) ($live[$id]['parent_id'] ?? 0);
        }

        return implode(' / ', $out);
    }
}
