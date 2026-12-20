<?php

namespace App\Proto;

/**
 * 原型规格的程序侧校验 / 补全：模型给的 JSON 千奇百怪，这里统一成 ProtoGenerator / 前端 manifest 都能吃的形状。
 * 规则一律「能修就修、修不了就扔」，不抛异常；最后至少保证有一个角色、一个页面。
 */
final class ProtoSpec
{
    public const KINDS = ['list', 'form', 'detail', 'board', 'calendar', 'settings'];

    public const LEVELS = ['super_admin', 'admin', 'employee'];

    public const SCOPES = ['self', 'dept', 'all'];

    public const FIELD_TYPES = ['string', 'text', 'number', 'money', 'date', 'datetime', 'enum', 'bool', 'user', 'dept', 'attachment'];

    /** @param array<string, mixed> $raw  @return array<string, mixed> */
    public static function normalize(array $raw, string $systemName, string $slug): array
    {
        $spec = [
            'system' => ['name' => trim((string) ($raw['system']['name'] ?? $systemName)) ?: $systemName, 'slug' => $slug],
            'permissions' => [], 'roles' => [], 'menus' => [], 'pages' => [], 'entities' => [], 'depts' => [], 'users' => [],
            'theme' => ['primary' => self::hex((string) ($raw['theme']['primary'] ?? '')) ?? '#2F7BFF'],
        ];

        // 权限点
        $permKeys = [];
        foreach ((array) ($raw['permissions'] ?? []) as $p) {
            $key = self::key((string) ($p['key'] ?? ''), '.');
            if ($key === '' || isset($permKeys[$key])) {
                continue;
            }
            $permKeys[$key] = true;
            $spec['permissions'][] = ['key' => $key, 'label' => self::str($p['label'] ?? $key, 40)];
        }

        // 部门 / 人员（假数据，只给选人选部门用）
        $deptIds = [];
        foreach (array_slice((array) ($raw['depts'] ?? []), 0, 12) as $i => $d) {
            $name = self::str(is_array($d) ? ($d['name'] ?? '') : $d, 20);
            if ($name === '') {
                continue;
            }
            $id = count($deptIds) + 1;
            $deptIds[$name] = $id;
            $spec['depts'][] = ['id' => $id, 'name' => $name];
        }
        if ($spec['depts'] === []) {
            $spec['depts'] = [['id' => 1, 'name' => '综合管理部'], ['id' => 2, 'name' => '生产部'], ['id' => 3, 'name' => '安全环保部']];
            $deptIds = ['综合管理部' => 1, '生产部' => 2, '安全环保部' => 3];
        }
        foreach (array_slice((array) ($raw['users'] ?? []), 0, 30) as $i => $u) {
            $name = self::str($u['display_name'] ?? $u['name'] ?? '', 20);
            if ($name === '') {
                continue;
            }
            $dept = $deptIds[(string) ($u['dept_name'] ?? '')] ?? ($deptIds[array_key_first($deptIds)] ?? 1);
            $spec['users'][] = ['user_id' => $i + 1, 'display_name' => $name, 'level' => in_array($u['level'] ?? '', self::LEVELS, true) ? $u['level'] : 'employee', 'primary_dept_id' => $dept, 'dept_ids' => [$dept]];
        }
        if ($spec['users'] === []) {
            foreach (['张伟', '李娜', '王强', '刘芳', '陈杰', '赵敏'] as $i => $n) {
                $dept = $spec['depts'][$i % count($spec['depts'])]['id'];
                $spec['users'][] = ['user_id' => $i + 1, 'display_name' => $n, 'level' => $i === 0 ? 'admin' : 'employee', 'primary_dept_id' => $dept, 'dept_ids' => [$dept]];
            }
        }

        // 角色（原型查看视角）
        $roleKeys = [];
        foreach ((array) ($raw['roles'] ?? []) as $i => $r) {
            if (! is_array($r)) {
                continue;
            }
            $key = self::key((string) ($r['key'] ?? $r['name'] ?? ''), '_') ?: 'role'.($i + 1);
            if (isset($roleKeys[$key])) {
                continue;
            }
            $roleKeys[$key] = true;
            $perms = array_values(array_unique(array_filter(array_map(fn ($p): string => self::key((string) $p, '.'), (array) ($r['permissions'] ?? [])), fn (string $p): bool => $p !== '')));
            $spec['roles'][] = [
                'key' => $key, 'name' => self::str($r['name'] ?? $key, 20),
                'level' => in_array($r['level'] ?? '', self::LEVELS, true) ? $r['level'] : 'employee',
                'data_scope' => in_array($r['data_scope'] ?? '', self::SCOPES, true) ? $r['data_scope'] : 'self',
                'permissions' => $perms,
                'user_name' => self::str($r['user_name'] ?? '', 20) ?: null,
                'dept_name' => self::str($r['dept_name'] ?? '', 20) ?: null,
            ];
            foreach ($perms as $p) {
                if (! isset($permKeys[$p])) {
                    $permKeys[$p] = true;
                    $spec['permissions'][] = ['key' => $p, 'label' => $p];
                }
            }
        }
        if ($spec['roles'] === []) {
            $spec['roles'][] = ['key' => 'admin', 'name' => '管理员', 'level' => 'admin', 'data_scope' => 'all', 'permissions' => array_keys($permKeys), 'user_name' => null, 'dept_name' => null];
        }
        // 保证有一个「全权限」视角排在最前，演示 / 截图默认用它
        usort($spec['roles'], fn (array $a, array $b): int => count($b['permissions']) <=> count($a['permissions']));

        // 实体 + 假数据
        $entityKeys = [];
        foreach ((array) ($raw['entities'] ?? []) as $i => $e) {
            if (! is_array($e)) {
                continue;
            }
            $key = self::key((string) ($e['key'] ?? $e['name'] ?? ''), '_') ?: 'entity'.($i + 1);
            if (isset($entityKeys[$key])) {
                continue;
            }
            $fields = [];
            $fkeys = [];
            $srcOf = [];
            foreach ((array) ($e['fields'] ?? []) as $j => $f) {
                if (! is_array($f)) {
                    continue;
                }
                $fk = self::key((string) ($f['key'] ?? $f['name'] ?? ''), '_') ?: 'f'.($j + 1);
                $srcKey = $fk;
                if ($fk === 'id') {
                    // id 是程序维护的数字主键；模型声明的「id = 业务单号」改名成 no / code
                    $fk = isset($fkeys['no']) ? 'code' : 'no';
                }
                if (isset($fkeys[$fk])) {
                    continue;
                }
                $fkeys[$fk] = true;
                $srcOf[$fk] = $srcKey;
                $type = in_array($f['type'] ?? '', self::FIELD_TYPES, true) ? $f['type'] : 'string';
                $field = ['key' => $fk, 'label' => self::str($f['label'] ?? $fk, 20), 'type' => $type];
                if ($type === 'enum') {
                    $field['options'] = array_values(array_filter(array_map(fn ($o): array => is_array($o)
                        ? ['value' => (string) ($o['value'] ?? $o['label'] ?? ''), 'label' => self::str($o['label'] ?? $o['value'] ?? '', 20), 'type' => self::tagType($o['tag'] ?? $o['type'] ?? '')]
                        : ['value' => (string) $o, 'label' => (string) $o, 'type' => ''], (array) ($f['options'] ?? [])), fn (array $o): bool => $o['value'] !== ''));
                }
                $fields[] = $field;
            }
            if ($fields === []) {
                continue;
            }
            $entityKeys[$key] = true;
            $rows = [];
            foreach (array_slice((array) ($e['rows'] ?? []), 0, 40) as $i => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $r = [];
                foreach ($fields as $f) {
                    $v = $row[$srcOf[$f['key']] ?? $f['key']] ?? $row[$f['key']] ?? null;
                    if ($f['type'] === 'number' && is_string($v) && is_numeric($v)) {
                        $v = $v + 0;
                    }
                    $r[$f['key']] = $v;
                }
                // Row.id 在 data.ts 里是 number：模型常把业务单号（"YH-2026-0001"）放进 id，统一改成序号，原值挪到 no / code 这类字段
                $orig = $row['id'] ?? null;
                $r['id'] = $i + 1;
                if (is_string($orig) && $orig !== '' && ! is_numeric($orig)) {
                    foreach (['no', 'code', 'number', 'sn'] as $alt) {
                        if (isset($fkeys[$alt]) && ($r[$alt] === null || $r[$alt] === '')) {
                            $r[$alt] = $orig;
                            break;
                        }
                    }
                }
                $rows[] = $r;
            }
            $spec['entities'][] = ['key' => $key, 'name' => self::str($e['name'] ?? $key, 20), 'fields' => $fields, 'rows' => $rows];
        }

        // 页面
        $pageKeys = [];
        $paths = [];
        foreach ((array) ($raw['pages'] ?? []) as $i => $p) {
            if (! is_array($p)) {
                continue;
            }
            $key = self::key((string) ($p['key'] ?? $p['path'] ?? $p['title'] ?? ''), '_') ?: 'page'.($i + 1);
            if (isset($pageKeys[$key]) || count($pageKeys) >= 24) {
                continue;
            }
            $path = '/'.trim(preg_replace('/[^a-z0-9\/_-]+/', '-', strtolower((string) ($p['path'] ?? $key))) ?? '', '/-');
            if ($path === '/' || isset($paths[$path])) {
                $path = '/'.str_replace('_', '-', $key);
                if (isset($paths[$path])) {
                    continue;
                }
            }
            $pageKeys[$key] = true;
            $paths[$path] = true;
            $permission = self::key((string) ($p['permission'] ?? ''), '.');
            if ($permission !== '' && ! isset($permKeys[$permission])) {
                $permKeys[$permission] = true;
                $spec['permissions'][] = ['key' => $permission, 'label' => self::str($p['title'] ?? $permission, 40)];
            }
            $actions = [];
            foreach ((array) ($p['actions'] ?? []) as $j => $a) {
                if (! is_array($a)) {
                    continue;
                }
                $ap = self::key((string) ($a['permission'] ?? ''), '.');
                // 中文 label 派生不出 key：用权限点最后一段，再不行按序号
                $ak = self::key((string) ($a['key'] ?? $a['label'] ?? ''), '_') ?: ($ap !== '' ? substr(strrchr('.'.$ap, '.'), 1) : 'action'.($j + 1));
                if ($ap !== '' && ! isset($permKeys[$ap])) {
                    $permKeys[$ap] = true;
                    $spec['permissions'][] = ['key' => $ap, 'label' => self::str($a['label'] ?? $ap, 40)];
                }
                $actions[] = ['key' => $ak, 'label' => self::str($a['label'] ?? $ak, 20), 'permission' => $ap ?: null, 'kind' => in_array($a['kind'] ?? '', ['primary', 'default', 'danger'], true) ? $a['kind'] : 'default'];
            }
            $entity = self::key((string) ($p['entity'] ?? ''), '_');
            $spec['pages'][] = [
                'key' => $key, 'path' => $path, 'title' => self::str($p['title'] ?? $key, 20),
                'kind' => in_array($p['kind'] ?? '', self::KINDS, true) ? $p['kind'] : 'list',
                'icon' => self::icon((string) ($p['icon'] ?? '')),
                'permission' => $permission ?: null,
                'entity' => isset($entityKeys[$entity]) ? $entity : null,
                'description' => self::str($p['description'] ?? '', 300),
                'columns' => array_values(array_filter(array_map(fn ($c): string => self::key((string) $c, '_'), (array) ($p['columns'] ?? [])))),
                'filters' => array_values(array_filter(array_map(fn ($c): string => self::key((string) $c, '_'), (array) ($p['filters'] ?? [])))),
                'actions' => $actions,
                'in_menu' => (bool) ($p['in_menu'] ?? true),
                'file' => 'src/pages/'.self::pascal($key).'.vue',
                'refs' => array_values(array_filter(array_map('strval', (array) ($p['refs'] ?? [])))),
            ];
        }
        if ($spec['pages'] === []) {
            $spec['pages'][] = ['key' => 'home', 'path' => '/home', 'title' => '工作台', 'kind' => 'board', 'icon' => 'HomeFilled', 'permission' => null, 'entity' => null, 'description' => '总览', 'columns' => [], 'filters' => [], 'actions' => [], 'in_menu' => true, 'file' => 'src/pages/Home.vue', 'refs' => []];
        }
        foreach ($spec['pages'] as $p) {
            if ($p['in_menu']) {
                $spec['menus'][] = ['key' => $p['key'], 'title' => $p['title'], 'path' => $p['path'], 'icon' => $p['icon'], 'permission' => $p['permission']];
            }
        }

        // 排第一的角色（权限最多的那个）如果是管理员视角，补齐所有权限点，保证截图 / 演示能看到每一页
        if ($spec['roles'][0]['level'] !== 'employee') {
            $spec['roles'][0]['permissions'] = array_keys($permKeys);
        }

        return $spec;
    }

    public static function key(string $s, string $sep): string
    {
        $s = strtolower(trim($s));
        $s = preg_replace('/[^a-z0-9._-]+/', $sep, $s) ?? '';
        $s = preg_replace('/'.preg_quote($sep, '/').'{2,}/', $sep, $s) ?? '';
        $s = trim($s, '._-');
        if ($s !== '' && ! preg_match('/^[a-z]/', $s)) {
            $s = 'p'.$s;
        }

        return substr($s, 0, 40);
    }

    public static function pascal(string $key): string
    {
        return str_replace(' ', '', ucwords(str_replace(['_', '-', '.'], ' ', $key)));
    }

    private static function str(mixed $v, int $max): string
    {
        return mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
    }

    private static function hex(string $v): ?string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', trim($v)) ? strtoupper(trim($v)) : null;
    }

    private static function tagType(mixed $v): string
    {
        return in_array($v, ['success', 'warning', 'danger', 'info', 'primary'], true) ? $v : '';
    }

    /** Element Plus 图标名白名单（都是 @element-plus/icons-vue 里有的） */
    public const ICONS = ['Document', 'Tickets', 'List', 'Grid', 'Warning', 'Tools', 'CircleCheck', 'DataAnalysis', 'DataLine', 'PieChart', 'Histogram', 'Calendar', 'Clock', 'User', 'UserFilled', 'OfficeBuilding', 'Setting', 'Files', 'Folder', 'Bell', 'Message', 'Notebook', 'Memo', 'Finished', 'Checked', 'Edit', 'Search', 'Monitor', 'Box', 'Goods', 'ShoppingCart', 'Van', 'Location', 'Money', 'Wallet', 'Coin', 'Odometer', 'TrendCharts', 'Star', 'Flag', 'HomeFilled', 'Menu', 'Operation', 'Postcard', 'Stamp', 'Briefcase', 'Collection', 'Management', 'Reading', 'School', 'Suitcase', 'Timer', 'Printer', 'Upload', 'Download', 'Link', 'Lock', 'Key', 'Promotion', 'Present', 'FirstAidKit', 'Help', 'InfoFilled', 'QuestionFilled', 'Cpu', 'SetUp', 'Aim', 'Compass'];

    private static function icon(string $v): string
    {
        $v = trim($v);
        foreach (self::ICONS as $i) {
            if (strcasecmp($i, $v) === 0 || strcasecmp($i, str_replace(['-', '_', ' '], '', $v)) === 0) {
                return $i;
            }
        }

        return 'Document';
    }
}
