<?php

namespace Tests\Support\CubeSim;

/**
 * 假的企业、表单、审批、账号服务（契约 37）。不依赖框架：phpunit 里接 Http::fake，真 HTTP 走查时由 upstream.php 当服务跑。
 * 返回的样子逐个照 upstream 里的控制器抄（表单定义包在 definition 里、没保存过是 404，审批版本列表包在 items 里），别图省事改。
 * 规则照真服务写：企业之间互相看不见；同一个防重复编号只建一次；保存表单带了旧版本号就 409；审批流只往设计中的版本存。
 */
final class CubeWorld
{
    /** @var array<string, mixed> 整个世界的状态，能直接存成 JSON */
    public array $s = ['next' => 1000, 'systems' => [], 'columns' => [], 'defs' => [], 'flows' => [], 'published' => [], 'users' => [], 'writes' => [], 'faults' => []];

    /** 全部服务都连不上 */
    public bool $down = false;

    /** @param list<int> $designable */
    public function user(int $company, int $id, string $level = 'admin', array $designable = [], bool $maintain = true, string $name = ''): void
    {
        $this->s['users'][$id] = ['company' => $company, 'level' => $level, 'designable' => $designable, 'maintain' => $maintain, 'name' => $name !== '' ? $name : '成员'.$id];
    }

    public function system(int $company, int $id, string $name = '测试系统', int $creator = 1): void
    {
        $this->s['systems'][$id] = ['id' => $id, 'company' => $company, 'name' => $name, 'created_by_user_id' => $creator];
    }

    /** @param list<array<string, mixed>>|null $fields null = 只有栏目，没保存过 */
    public function column(int $app, string $name, string $type = 'form', ?array $fields = null, ?int $parent = null): int
    {
        $id = $this->s['next']++;
        $this->s['columns'][$id] = ['id' => $id, 'app' => $app, 'name' => $name, 'node_type' => $type, 'parent_id' => $parent, 'client_node_id' => null];
        if ($fields !== null) {
            $this->define($id, $name, $fields);
        }

        return $id;
    }

    /** @param list<array<string, mixed>> $fields */
    public function define(int $column, string $title, array $fields): int
    {
        $id = $this->s['next']++;
        $this->s['defs'][$column] = ['id' => $id, 'title' => $title, 'schema' => ['formSchema' => ['title' => $title], 'fieldSchema' => $fields]];

        return $id;
    }

    /** @return list<array<string, mixed>> */
    public function fields(int $column): array
    {
        return $this->s['defs'][$column]['schema']['fieldSchema'] ?? [];
    }

    public function named(string $name, bool $group = false): int
    {
        foreach ($this->s['columns'] as $c) {
            if ($c['name'] === $name && ($c['node_type'] === 'group') === $group) {
                return $c['id'];
            }
        }
        throw new \RuntimeException('系统里没有「'.$name.'」');
    }

    /** 下一次匹配的写请求出故障。lost = 写成了但结果没回来；down = 没写成也没结果；409 / 422 / 500 = 直接回这个状态 */
    public function fault(string $match, string|int $mode, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->s['faults'][] = [$match, $mode];
        }
    }

    /**
     * @param  array<string, mixed>  $in  查询参数和请求体合在一起
     * @return array{0: int, 1: array<mixed>}
     */
    public function handle(string $method, string $path, array $in, int $company, int $user): array
    {
        if ($this->down) {
            return [500, ['message' => 'down']];
        }
        $path = trim(preg_replace('#^/?api/v1/#', '', $path), '/');
        if ($method !== 'GET') {
            foreach ($this->s['faults'] as $i => [$match, $mode]) {
                if (fnmatch($match, $method.' '.$path)) {
                    unset($this->s['faults'][$i]);
                    if ($mode === 'lost') {
                        $this->route($method, $path, $in, $company, $user);
                    }

                    return is_int($mode) ? [$mode, ['message' => '模拟故障']] : [504, ['message' => '超时']];
                }
            }
        }

        return $this->route($method, $path, $in, $company, $user);
    }

    private function route(string $method, string $path, array $in, int $company, int $user): array
    {
        $me = $this->s['users'][$user] ?? null;
        $me = ($me['company'] ?? 0) === $company ? $me : null;
        switch ($method.' '.$path) {
            case 'GET internal/admin-perm/effective':
                $who = $this->s['users'][(int) ($in['user_id'] ?? 0)] ?? null;
                $who = ($who['company'] ?? 0) === $company ? $who : null;

                return [200, ['permission_level' => $who['level'] ?? 'employee', 'perm_keys' => ($who['maintain'] ?? false) ? ['formDesignerMaintain'] : []]];
            case 'GET users/batch':
                // 照用户服务 UserPlatformProfileService::batchProfiles：账号在就回，member_status 按本企业的成员关系，不在企业里为 null
                $items = [];
                foreach (array_map('intval', explode(',', (string) ($in['ids'] ?? ''))) as $id) {
                    if ($id > 0 && ! in_array($id, $this->s['deleted_accounts'] ?? [], true)) {
                        $u = $this->s['users'][$id] ?? null;
                        $items[] = ['id' => $id, 'mobile' => null, 'wechat_bound' => false,
                            'member_status' => $u !== null && $u['company'] === (int) ($in['company_id'] ?? 0) ? ($u['status'] ?? 'active') : null];
                    }
                }

                return [200, ['items' => $items]];
            case 'GET form-designer/maintain-access':
                return [200, ['access' => ($me['level'] ?? '') === 'super_admin' || (($me['level'] ?? '') === 'admin' && $me['maintain']) ? 'edit' : 'none']];
            case 'GET companies/me/subscription':
                return [200, ['status' => 'active', 'is_platform' => false, 'readonly' => false, 'exempt' => true]];
            case 'GET org/members':
                $items = [];
                foreach ($this->s['users'] as $id => $u) {
                    if ($u['company'] === $company) {
                        $items[] = ['id' => (int) $id, 'user_id' => (int) $id, 'display_name' => $u['name'], 'permission_level' => $u['level']];
                    }
                }

                return [200, ['items' => $items, 'total' => count($items)]];
            case 'GET system-apps/accessible':
            case 'GET system-apps/designable':
                $all = array_filter($this->s['systems'], static fn ($a) => $a['company'] === $company && (($me['level'] ?? '') === 'super_admin' || in_array($a['id'], $me['designable'] ?? [], true)));

                return [200, array_values(array_map(static fn ($a) => ['id' => $a['id'], 'name' => $a['name']], $all))];
            case 'GET forms/designer/definitions':
                $d = $this->mine($in, $company) ? ($this->s['defs'][(int) $in['column_id']] ?? null) : null;

                return $d === null ? [404, ['message' => 'definition not found']] : [200, ['definition' => ['id' => $d['id'], 'system_id' => (int) $in['system_id'], 'column_id' => (int) $in['column_id'], 'title' => $d['title'], 'version' => 1, 'status' => 'draft'], 'schema' => $d['schema']]];
            case 'POST forms/designer/definitions':
                return $this->saveForm($in, $company, $user);
            case 'GET approval-flows/current':
                return $this->mine($in, $company) ? [200, $this->s['flows'][(int) $in['column_id']] ?? ['id' => null, 'flow' => ['nodes' => []]]] : [404, ['message' => 'not found']];
            case 'GET approval-flows':
                return $this->mine($in, $company) ? [200, ['items' => isset($this->s['flows'][(int) $in['column_id']]) ? [$this->s['flows'][(int) $in['column_id']], ...($this->s['drafts'][(int) $in['column_id']] ?? [])] : []]] : [404, ['message' => 'not found']];
            case 'POST approval-flows':
                return $this->saveFlow($in, $company, $user);
        }
        if ($method === 'GET' && preg_match('#^approval-flows/(\d+)$#', $path, $m) === 1) {
            foreach ([...$this->s['flows'], ...array_merge([], ...array_values($this->s['drafts'] ?? []))] as $f) {
                if ($f['id'] === (int) $m[1]) {
                    return [200, $f];
                }
            }

            return [404, ['message' => 'not found']];
        }
        if (preg_match('#^approval-flows/(\d+)/enable$#', $path, $m) === 1 && $method === 'POST') {
            foreach ($this->s['flows'] as $c => $f) {
                if ($f['id'] === (int) $m[1]) {
                    $this->s['flows'][$c]['status'] = 'active';
                    $this->wrote('enable', $user, ['flow' => $f['id']]);

                    return [200, $this->s['flows'][$c]];
                }
            }

            return [404, ['message' => 'not found']];
        }
        if (preg_match('#^system-apps/(\d+)(?:/(.*))?$#', $path, $m) !== 1 || ($this->s['systems'][(int) $m[1]]['company'] ?? 0) !== $company) {
            return [404, ['message' => 'not found']];
        }
        $app = (int) $m[1];
        $rest = $m[2] ?? '';
        if ($method === 'GET' && $rest === '') {
            return [200, $this->s['systems'][$app]];
        }
        if ($method === 'GET' && $rest === 'columns/tree') {
            return [200, $this->tree($app, null)];
        }
        if ($method === 'POST' && $rest === 'columns') {
            return $this->addColumn($app, $in, $user);
        }
        $column = preg_match('#^columns/(\d+)(?:/(name|publish))?$#', $rest, $m) === 1 && ($this->s['columns'][(int) $m[1]]['app'] ?? 0) === $app ? (int) $m[1] : 0;
        if ($column === 0) {
            return [404, ['message' => 'not found']];
        }
        if ($method === 'GET' && ($m[2] ?? '') === 'publish') {
            if (($me['level'] ?? '') !== 'super_admin' && ! in_array($app, $me['designable'] ?? [], true)) {
                return [403, ['message' => '该应用不在表单设计器可用范围内']];
            }

            return in_array($column, $this->s['published'], true) ? [200, ['id' => 1, 'column_id' => $column, 'status' => 1, 'scopes' => [['id' => 1, 'name' => '全部']]]] : [200, ['id' => null, 'column_id' => $column, 'status' => 0, 'scopes' => []]];
        }
        if ($method === 'PUT' && ($m[2] ?? '') === 'name') {
            $this->s['columns'][$column]['name'] = (string) $in['name'];
            $this->wrote('rename', $user, ['column' => $column, 'name' => $in['name']]);

            return [200, $this->s['columns'][$column]];
        }
        if ($method === 'DELETE' && ! isset($m[2])) {
            $this->erase($column);
            $this->wrote('delete', $user, ['column' => $column]);

            return [200, ['ok' => true]];
        }
        if (($m[2] ?? '') === 'publish') {
            $this->s['published'][] = $column;
            $this->wrote('publish', $user, ['column' => $column]);

            return [200, ['id' => 1, 'scopes' => $in['scopes'] ?? []]];
        }

        return [405, ['message' => 'method']];
    }

    public function erase(int $column): void
    {
        unset($this->s['columns'][$column], $this->s['defs'][$column], $this->s['flows'][$column]);
    }

    private function mine(array $in, int $company): bool
    {
        $app = (int) ($in['system_id'] ?? 0);

        return ($this->s['systems'][$app]['company'] ?? 0) === $company && ($this->s['columns'][(int) ($in['column_id'] ?? 0)]['app'] ?? 0) === $app;
    }

    private function tree(int $app, ?int $parent): array
    {
        $out = [];
        foreach ($this->s['columns'] as $c) {
            if ($c['app'] === $app && $c['parent_id'] === $parent) {
                $out[] = $c + ['children' => $c['node_type'] === 'group' ? $this->tree($app, $c['id']) : []];
            }
        }

        return $out;
    }

    private function addColumn(int $app, array $in, int $user): array
    {
        $node = (string) ($in['client_node_id'] ?? '');
        foreach ($this->s['columns'] as $c) {
            if ($node !== '' && $c['app'] === $app && $c['client_node_id'] === $node) {
                return [200, $c];
            }
        }
        $id = $this->column($app, (string) (($in['name'] ?? '') ?: '未命名表单'), (string) $in['node_type'], null, isset($in['parent_id']) ? (int) $in['parent_id'] : null);
        $this->s['columns'][$id]['client_node_id'] = $node !== '' ? $node : null;
        $this->wrote('column', $user, ['column' => $id]);

        return [201, $this->s['columns'][$id]];
    }

    private function saveForm(array $in, int $company, int $user): array
    {
        if (! $this->mine($in, $company)) {
            return [404, ['message' => 'not found']];
        }
        $column = (int) $in['column_id'];
        $latest = $this->s['defs'][$column]['id'] ?? null;
        $base = (int) ($in['base_definition_id'] ?? 0);
        if ($base > 0 && $latest !== null && $latest !== $base) {
            return [409, ['code' => 'DEFINITION_STALE', 'message' => '表单已被他人修改，请刷新后再保存', 'latest_definition_id' => $latest]];
        }
        $id = $this->define($column, (string) ($in['schema']['formSchema']['title'] ?? ''), $in['schema']['fieldSchema'] ?? []);
        $this->wrote('definition', $user, ['column' => $column, 'definition' => $id]);

        return [201, ['id' => $id, 'mongo_object_id' => 'm'.$id, 'version' => 1]];
    }

    private function saveFlow(array $in, int $company, int $user): array
    {
        $column = (int) ($in['column_id'] ?? 0);
        $now = $this->s['flows'][$column] ?? null;
        if (! $this->mine($in, $company) || (isset($in['id']) && (int) $in['id'] !== ($now['id'] ?? 0))) {
            return [422, ['message' => '这个流程版本不存在，或者不是这张表单的，请刷新后重试']];
        }
        $this->s['flows'][$column] = ['id' => $now['id'] ?? $this->s['next']++, 'status' => $now['status'] ?? 'draft', 'flow' => $in['flow'], 'updated_at' => 'rev-'.$this->s['next']++];
        $this->wrote('flow', $user, ['column' => $column]);

        return [200, $this->s['flows'][$column]];
    }

    private function wrote(string $what, int $user, array $more): void
    {
        $this->s['writes'][] = ['what' => $what, 'user' => $user] + $more;
    }

    /** @return list<array<string, mixed>> */
    public function writes(string $what): array
    {
        return array_values(array_filter($this->s['writes'], static fn ($w) => $w['what'] === $what));
    }
}
