<?php

namespace Jdy2\TenantKit\Portable;

use Jdy2\TenantKit\Adapters\Adapter;
use Jdy2\TenantKit\Adapters\DataFactory;
use Jdy2\TenantKit\Adapters\ExportContext;
use Jdy2\TenantKit\Adapters\Ports\AssetPort;
use Jdy2\TenantKit\Inventory\InventoryBuilder;
use Jdy2\TenantKit\Mapping\FieldMapper;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Support\Ids;
use Jdy2\TenantKit\Support\OssRefs;

/**
 * 逻辑层 → 可移植层（M3 §3.1 Portabilizer）。由 TenantReader 读出逻辑包、适配器读出其余对象后执行：
 *
 *  1. 分配业务键（KeyAllocator，沿用上一版 keys.json）；
 *  2. 换引用（PortableRefs：$ref 换业务键、字符串令牌、成员换角色、部门清空）；
 *  3. 文件按 sha256 收进 assets/（AssetPort 抓源企业 oss）；
 *  4. 去运行痕迹：表单 fieldCodeSeq → meta.code_seq、打印默认模板 → meta.default、看板是否已发布 → meta.published、流水号当前值；
 *  5. 模板类（挂到已有表单）：目标表单的字段引用改写成 {"$field": "f.x"}，生成 requires.fields；
 *  6. 生成 manifest、roles（含 used_by）、结构清单 inventory.json。
 * 泄漏扫描、内容安全扫描、市场 lint 不在这里（Security/*，installer package_export / package_verify 调），打 zip 在 Archive\Jdpkg。
 *
 * 选项（$opt）：
 *   kind            PortablePackage::KINDS，默认 system
 *   mode            ExportScope::PUBLISH（上架）| MIRROR（升级时转客户现状，无损）
 *   package         {id, name, version, summary, publisher:{partner_id, name}}
 *   previous_keys   业务键 → 源逻辑键（上一版 keys.json；再导出时传安装后的 installedKeys）
 *   own_by_id       bool：previous_keys 里没有的对象按真实编号发键，不按名字（升级读客户现状时用）
 *   roles           [{key: 'role:safety_admin', name, hint?, required?, min?, default?: 'installer', members: [iam_user_id]}]
 *   anchor          模板的锚点栏目逻辑键（template.form 子树根；template.approval / print / dataflow 的目标表单栏目）
 *   prints          template.print 要导出的打印模板逻辑键（默认锚点栏目下全部）
 *   requires        模板的字段需求 [{source: <字段 code>, key: 'f.level', label?, required?, type?: [...], options_hint?: [...]}]；不给则按引用自动生成
 *   localizable     可本地化选项的字段 ['field:<col>/<code>']
 *   definition_column  callable(int definitionId): ?int（适配器原始数据里的 definition_id 用）
 *   compat / policy / permissions{network:[{domain, purpose}]} / children（bundle）/ requires_packages / migrations
 *   adapter_options 传给适配器（ai_tools、demo_forms、dataflow_flows …）
 */
final class Portabilizer
{
    private PortableRefs $refs;

    public function __construct(private readonly ?AssetPort $assets = null)
    {
        $this->refs = new PortableRefs();
    }

    /**
     * @param  array<string, mixed>  $opt
     * @param  list<Adapter>  $adapters
     * @return array{package: PortablePackage, report: Report}
     */
    public function export(LogicalPackage $logical, array $opt = [], array $adapters = []): array
    {
        $kind = (string) ($opt['kind'] ?? 'system');
        if (! in_array($kind, PortablePackage::KINDS, true)) {
            throw new \InvalidArgumentException('未知的包种类 '.$kind);
        }
        $report = new Report();
        $alloc = new KeyAllocator((array) ($opt['previous_keys'] ?? []));
        if (! empty($opt['own_by_id'])) {
            $alloc->ownById();
        }
        $memberRoles = [];
        foreach ((array) ($opt['roles'] ?? []) as $r) {
            foreach ((array) ($r['members'] ?? []) as $m) {
                $memberRoles[(int) (is_array($m) ? ($m['id'] ?? 0) : $m)] = self::roleKey((string) $r['key']);
            }
        }
        $sysKeys = array_keys($logical->ofType('system'));
        sort($sysKeys, SORT_STRING);
        if (count($sysKeys) > 1) {
            $report->error('MULTI_SYSTEM', '一个市场包只能有一个系统（多系统请做成组合包）', null);
        }
        $systemIds = array_map(static fn (string $k): int => Ids::of($k), $sysKeys);
        foreach ($sysKeys as $k) {
            $alloc->fixed($k, 'sys');
        }
        $scope = new ExportScope($alloc, $memberRoles, (string) ($opt['mode'] ?? ExportScope::PUBLISH), $report, $systemIds, $opt['definition_column'] ?? null);
        $pkg = new PortablePackage(['format' => PortablePackage::FORMAT, 'package' => ['kind' => $kind]]);

        $anchorCol = isset($opt['anchor']) ? Ids::of((string) $opt['anchor']) : 0;
        $selected = $this->select($logical, $kind, $anchorCol, $opt, $report);
        $this->assignKeys($logical, $selected, $kind, $anchorCol, $alloc);
        if ($anchorCol > 0) {
            $pkg->manifest['package']['anchor'] = $alloc->known('col:'.$anchorCol);
        }

        $ctx = new ExportContext($pkg, $logical, $scope, $this->refs, $systemIds, (array) ($opt['adapter_options'] ?? []));
        foreach ($adapters as $a) {
            $a->prepare($ctx);
        }
        if ($scope->strict()) {
            $this->collectAssets($logical, $selected, $pkg, $scope);
        }

        foreach ($selected as $lk) {
            $this->putObject($logical, $lk, $kind, $alloc, $scope, $pkg);
        }
        foreach ($adapters as $a) {
            $a->export($ctx);
        }
        // 适配器原始数据里的文件（示例数据附件等）在 export 时自己收进 assets；这里只收租户库对象的

        $requires = [];
        if (in_array($kind, ['template.approval', 'template.print', 'template.dataflow'], true)) {
            $requires = $this->abstractFields($logical, $anchorCol, $pkg, (array) ($opt['requires'] ?? []), $report);
        }

        foreach ((array) ($opt['migrations'] ?? []) as $m) {
            $mk = 'migration:'.preg_replace('/[^0-9A-Za-z.x_-]+/', '_', (string) ($m['from'] ?? '')).'__'.preg_replace('/[^0-9A-Za-z._-]+/', '_', (string) ($m['to'] ?? ''));
            $pkg->put($mk, 'migration', $mk, null, ['from' => (string) ($m['from'] ?? ''), 'to' => (string) ($m['to'] ?? ''), 'reversible' => (bool) ($m['reversible'] ?? false), 'steps' => array_values((array) ($m['steps'] ?? []))]);
        }

        $pkg->keys = $alloc->keys();
        $pkg->manifest = $this->manifest($pkg, $opt, $kind, $scope, $requires, $logical);
        $pkg->inventory = (new InventoryBuilder())->build($pkg);
        $pkg->manifest['inventory'] = InventoryBuilder::summary($pkg->inventory);

        return ['package' => $pkg, 'report' => $report];
    }

    public static function roleKey(string $key): string
    {
        return str_starts_with($key, 'role:') ? $key : 'role:'.KeyAllocator::slug($key);
    }

    // ---------------------------------------------------------------- 选对象

    /** @return list<string> 要导出的逻辑键（父在子前） */
    private function select(LogicalPackage $logical, string $kind, int $anchor, array $opt, Report $report): array
    {
        $all = array_keys($logical->objects);
        sort($all, SORT_STRING);
        $needAnchor = in_array($kind, ['template.form', 'template.approval', 'template.print', 'template.dataflow'], true);
        if ($needAnchor && ($anchor <= 0 || ! $logical->has('col:'.$anchor))) {
            throw new \InvalidArgumentException('模板包必须指定锚点栏目（anchor）');
        }
        switch ($kind) {
            case 'system':
                $keys = $this->withoutCustomPages($logical, $all, $report);
                break;
            case 'template.form':
                $cols = $this->subtree($logical, 'col:'.$anchor);
                $keys = array_values(array_filter($all, static fn (string $k) => in_array($k, $cols, true) || in_array((string) $logical->get($k)['parent'], $cols, true) && $logical->get($k)['type'] !== 'column'));
                break;
            case 'template.approval':
                if (! $logical->has('flow:'.$anchor)) {
                    $report->error('TEMPLATE_EMPTY', '锚点表单没有启用中的审批流', 'col:'.$anchor);
                }
                $keys = $logical->has('flow:'.$anchor) ? ['flow:'.$anchor] : [];
                break;
            case 'template.print':
                $keys = array_values(array_filter((array) ($opt['prints'] ?? []), static fn ($k) => $logical->has((string) $k)));
                if ($keys === []) {
                    $keys = array_keys(array_filter($logical->ofType('print'), static fn (array $o) => $o['parent'] === 'col:'.$anchor));
                }
                if ($keys === []) {
                    $report->error('TEMPLATE_EMPTY', '锚点表单下没有打印模板', 'col:'.$anchor);
                }
                break;
            default:
                $keys = [];
        }
        // 父在子前：系统 → 栏目（按深度）→ 其余
        $order = ['system' => 0, 'column' => 1, 'form' => 2, 'approval' => 3, 'print' => 4, 'page' => 5, 'publish_scope' => 6];
        usort($keys, function (string $a, string $b) use ($logical, $order): int {
            $oa = $logical->get($a);
            $ob = $logical->get($b);
            $c = ($order[$oa['type']] ?? 9) <=> ($order[$ob['type']] ?? 9);
            if ($c === 0 && $oa['type'] === 'column') {
                $c = $this->depth($logical, $a) <=> $this->depth($logical, $b);
            }

            return $c !== 0 ? $c : (Ids::of($a) <=> Ids::of($b) ?: strcmp($a, $b));
        });

        return array_values($keys);
    }

    /**
     * K1：自定义页面（page-service，未过安全审计，契约 MZ4 不上架）读出来只有栏目壳、没有内容，装到客户企业是空白页。
     * 这类栏目和挂在它下面的对象不打包；子栏目全是自定义页面的分组一并不打包。报告里逐个提示（warning，不阻断）。
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function withoutCustomPages(LogicalPackage $logical, array $keys, Report $report): array
    {
        $columns = $logical->ofType('column');
        $drop = [];
        foreach ($columns as $k => $c) {
            if (($c['data']['node_type'] ?? '') === 'custom_page') {
                $drop[$k] = true;
                $report->warn('CUSTOM_PAGE_SKIPPED', '自定义页面「'.$c['name'].'」不随包（自定义页面暂不支持上架）', $k);
            }
        }
        if ($drop === []) {
            return $keys;
        }
        for ($changed = true; $changed;) {
            $changed = false;
            foreach ($logical->objects as $k => $o) {
                if (! isset($drop[$k]) && isset($drop[(string) $o['parent']])) {
                    $drop[$k] = true;
                    $changed = true;
                }
            }
            foreach ($columns as $k => $c) {
                if (isset($drop[$k]) || ($c['data']['node_type'] ?? '') !== 'group') {
                    continue;
                }
                $kids = array_filter($columns, static fn (array $x): bool => (string) $x['parent'] === $k);
                if ($kids !== [] && array_diff_key($kids, $drop) === []) {
                    $drop[$k] = true;
                    $changed = true;
                }
            }
        }

        return array_values(array_filter($keys, static fn (string $k): bool => ! isset($drop[$k])));
    }

    /** @return list<string> */
    private function subtree(LogicalPackage $logical, string $root): array
    {
        $out = [$root];
        for ($changed = true; $changed;) {
            $changed = false;
            foreach ($logical->ofType('column') as $k => $c) {
                if (! in_array($k, $out, true) && in_array((string) $c['parent'], $out, true)) {
                    $out[] = $k;
                    $changed = true;
                }
            }
        }

        return $out;
    }

    private function depth(LogicalPackage $logical, string $key): int
    {
        $d = 0;
        $p = $logical->get($key)['parent'] ?? null;
        while (is_string($p) && str_starts_with($p, 'col:') && $d < 50) {
            $d++;
            $p = $logical->get($p)['parent'] ?? null;
        }

        return $d;
    }

    // ---------------------------------------------------------------- 键

    private function assignKeys(LogicalPackage $logical, array $selected, string $kind, int $anchor, KeyAllocator $alloc): void
    {
        if (in_array($kind, ['template.approval', 'template.print', 'template.dataflow'], true)) {
            // 挂到已有表单：锚点是「目标表单」，安装时由向导选定
            $alloc->fixed('col:'.$anchor, 'col:target');
        }
        foreach ($selected as $lk) {
            if (str_starts_with($lk, 'col:')) {
                $alloc->assign($lk, 'col', (string) $logical->get($lk)['name']);
            }
        }
        // 派生键：同一栏目的表单 / 审批 / 看板 / 发布范围共用栏目的 slug（form 键要先于引用编码定下来）
        foreach (array_keys($logical->ofType('column')) as $ck) {
            $colBiz = $alloc->known($ck);
            if ($colBiz === null) {
                continue;
            }
            $slug = substr($colBiz, 4);
            foreach (['form', 'flow', 'page', 'publish'] as $p) {
                if ($alloc->known($p.':'.Ids::of($ck)) === null) {
                    $alloc->fixed($p.':'.Ids::of($ck), $p.':'.$slug);
                }
            }
        }
        foreach ($selected as $lk) {
            $o = $logical->get($lk);
            if ($o['type'] === 'print') {
                $colBiz = (string) $alloc->known((string) $o['parent']);
                $alloc->assign($lk, 'print:'.substr($colBiz, 4), (string) $o['name']);
            }
        }
    }

    // ---------------------------------------------------------------- 文件

    private function collectAssets(LogicalPackage $logical, array $selected, PortablePackage $pkg, ExportScope $scope): void
    {
        $ids = [];
        foreach ($selected as $lk) {
            foreach (OssRefs::find($logical->get($lk)['data']) as $id) {
                $ids[$id] = $lk;
            }
        }
        foreach ($ids as $id => $lk) {
            $f = $this->assets?->fetch((int) $id);
            if ($f === null) {
                // 不在这里报：编码时命中这个 id 会报 ASSET_NOT_FETCHED（带 JSON 路径）
                continue;
            }
            $sha = self::addAsset($pkg, (string) $f['bytes'], (string) ($f['mime'] ?? 'application/octet-stream'), (string) ($f['name'] ?? ''));
            $scope->assetIds[(int) $id] = $sha;
            $scope->assetSources[$sha] = ['fileId' => (int) $id, 'sha' => $sha];
        }
    }

    /** 收一个文件进包，返回 sha256（适配器收示例数据附件也用它） */
    public static function addAsset(PortablePackage $pkg, string $bytes, string $mime, string $name = ''): string
    {
        $sha = hash('sha256', $bytes);
        $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        $ext = $ext !== '' ? $ext : (['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/svg+xml' => 'svg', 'application/pdf' => 'pdf'][$mime] ?? 'bin');
        $pkg->assets[$sha] = ['mime' => $mime, 'ext' => $ext, 'bytes' => $bytes];

        return $sha;
    }

    // ---------------------------------------------------------------- 对象

    private function putObject(LogicalPackage $logical, string $lk, string $kind, KeyAllocator $alloc, ExportScope $scope, PortablePackage $pkg): void
    {
        $o = $logical->get($lk);
        $biz = $alloc->known($lk);
        if ($biz === null) {
            return;
        }
        $parent = null;
        if ($o['parent'] !== null) {
            $parent = $alloc->known((string) $o['parent']);
            if ($parent === null) {
                // template.form 子树根的父栏目不在包里：挂到系统下（安装时由向导选分组）
                $parent = 'sys';
            }
        }
        $data = $this->refs->toPortable($o['data'], $scope, $biz);
        $meta = [];
        switch ($o['type']) {
            case 'column':
                if (isset($logical->meta['column_sort'][$lk])) {
                    $meta['sort'] = (int) $logical->meta['column_sort'][$lk];
                }
                break;
            case 'form':
                if (isset($data['formSchema']) && is_array($data['formSchema']) && array_key_exists('fieldCodeSeq', $data['formSchema'])) {
                    $meta['code_seq'] = (int) $data['formSchema']['fieldCodeSeq'];
                    unset($data['formSchema']['fieldCodeSeq']);
                }
                if ($scope->strict()) {
                    $data['fieldSchema'] = $this->stripSerialCounters((array) ($data['fieldSchema'] ?? []));
                    $data['fieldSchema'] = $this->unpinToolVersions((array) $data['fieldSchema'], $scope, $biz);
                }
                break;
            case 'print':
                $meta['default'] = (bool) ($data['is_default'] ?? false);
                unset($data['is_default']);
                break;
            case 'page':
                $meta['published'] = (bool) ($data['published'] ?? false);
                unset($data['published']);
                if (is_array($data['schema'] ?? null)) {
                    $data['schema'] = DataFactory::abstractPageFields($data['schema']);
                }
                break;
        }
        if ($o['type'] === 'system' && $kind !== 'system') {
            return;
        }
        $pkg->put($biz, (string) $o['type'], (string) $o['name'], $parent, $data, $meta);
    }

    /** 流水号当前值不随包走（M3 §3.1 第 5 步）；键名照上游流水号设置里可能出现的计数器 */
    private function stripSerialCounters(array $fields): array
    {
        foreach ($fields as $i => $f) {
            if (is_array($f) && ($f['type'] ?? '') === 'serial_number' && is_array($f['specialSettings'] ?? null)) {
                foreach (['currentValue', 'current_value', 'currentSeq', 'current_seq', 'nextValue', 'next_value', 'lastValue', 'counter'] as $k) {
                    unset($fields[$i]['specialSettings'][$k]);
                }
            }
        }

        return $fields;
    }

    /** AI 小工具绑定钉死的版本号是源企业的版本，跨企业没意义：改为「跟随最新」（安装后是新导入的工具） */
    private function unpinToolVersions(array $fields, ExportScope $scope, string $biz): array
    {
        foreach ($fields as $i => $f) {
            foreach ((array) ($f['specialSettings']['aiBindings'] ?? []) as $j => $b) {
                if (is_array($b) && ($b['toolVersion'] ?? null) !== null) {
                    $fields[$i]['specialSettings']['aiBindings'][$j]['toolVersion'] = null;
                    $scope->report->warn('AI_BINDING_UNPINNED', '字段「'.($f['label'] ?? '').'」绑定的 AI 小工具改为跟随最新版本', $biz);
                }
            }
        }

        return $fields;
    }

    /**
     * 模板类：把对目标表单字段的引用改写成 {"$field": key, "as": id|code}，返回 requires.fields。
     *
     * @return list<array<string, mixed>>
     */
    private function abstractFields(LogicalPackage $logical, int $anchor, PortablePackage $pkg, array $spec, Report $report): array
    {
        $form = $logical->get('form:'.$anchor);
        if ($form === null) {
            $report->error('TEMPLATE_NO_FORM', '锚点栏目不是表单', 'col:'.$anchor);

            return [];
        }
        $fields = [];
        foreach ((array) ($form['data']['fieldSchema'] ?? []) as $f) {
            if (is_array($f) && isset($f['id'])) {
                $fields[] = $f;
            }
        }
        $result = FieldMapper::abstractRefs($pkg, $fields, $spec);
        foreach ($result['unknown'] as $u) {
            $report->error('REQUIRES_FIELDS_UNCOVERED', '模板引用了目标表单的字段 '.$u.'，但字段需求清单里没有', 'col:target');
        }

        return $result['requires'];
    }

    // ---------------------------------------------------------------- manifest

    private function manifest(PortablePackage $pkg, array $opt, string $kind, ExportScope $scope, array $requires, LogicalPackage $logical): array
    {
        $p = (array) ($opt['package'] ?? []);
        $roles = [];
        foreach ((array) ($opt['roles'] ?? []) as $r) {
            $key = self::roleKey((string) $r['key']);
            $roles[] = [
                'key' => $key,
                'name' => (string) ($r['name'] ?? $key),
                'hint' => (string) ($r['hint'] ?? ''),
                'required' => (bool) ($r['required'] ?? true),
                'min' => (int) ($r['min'] ?? 1),
                'default' => (string) ($r['default'] ?? 'installer'),
                'used_by' => $scope->roleUsage[$key] ?? [],
            ];
            if ($scope->strict() && ($scope->roleUsage[$key] ?? []) === []) {
                $scope->report->warn('ROLE_UNUSED', '角色「'.($r['name'] ?? $key).'」没有被任何对象用到', $key);
            }
        }
        $types = array_count_values(array_map(static fn (array $o) => $o['type'], $pkg->objects));
        $features = [];
        foreach (['print' => 'f_print_designer', 'dataflow' => 'f_data_factory', 'ai_tool' => 'f_ai_tools', 'message' => 'f_message_push', 'docgen' => 'f_docgen'] as $t => $f) {
            if (($types[$t] ?? 0) > 0) {
                $features[] = $f;
            }
        }
        $quotas = [];
        if ($kind === 'system') {
            $quotas['max_cube_systems'] = 1;
        }
        if (($types['form'] ?? 0) > 0) {
            $quotas['max_forms_per_system'] = (int) $types['form'];
        }
        if (($types['dataflow'] ?? 0) > 0) {
            $quotas['data_factory_cards'] = (int) $types['dataflow'];
        }
        if (($types['message'] ?? 0) > 0) {
            $quotas['crontab_tasks'] = (int) $types['message'];
        }
        $services = [];
        foreach (['dataflow' => 'datafactory', 'dataset' => 'datafactory', 'ai_tool' => 'ai', 'message' => 'crontab', 'docgen' => 'docgen', 'qrcode' => 'qrstudio'] as $t => $svc) {
            if (($types[$t] ?? 0) > 0 && ! in_array($svc, $services, true)) {
                $services[] = $svc;
            }
        }
        $localizable = [];
        foreach ((array) ($opt['localizable'] ?? []) as $fk) {
            if (preg_match('#^field:(\d+)/(.+)$#', (string) $fk, $m)) {
                $formBiz = $scope->keys->known('form:'.$m[1]);
                if ($formBiz !== null && $pkg->has($formBiz)) {
                    $localizable[] = ['form' => $formBiz, 'code' => $m[2]];
                }
            }
        }
        $migrations = [];
        foreach ($pkg->ofType('migration') as $k => $m) {
            $migrations[] = ['key' => $k, 'from' => $m['data']['from'], 'to' => $m['data']['to'], 'reversible' => $m['data']['reversible']];
        }

        return [
            'format' => PortablePackage::FORMAT,
            'package' => array_filter([
                'id' => (string) ($p['id'] ?? ''),
                'name' => (string) ($p['name'] ?? ($logical->ofType('system') !== [] ? array_values($logical->ofType('system'))[0]['name'] : '')),
                'version' => (string) ($p['version'] ?? '0.0.0'),
                'kind' => $kind,
                'anchor' => $pkg->manifest['package']['anchor'] ?? null,
                'summary' => (string) ($p['summary'] ?? ''),
                'publisher' => $p['publisher'] ?? null,
                'built_at' => (string) ($p['built_at'] ?? gmdate('c')),
            ], static fn ($v) => $v !== null),
            'compat' => (array) ($opt['compat'] ?? ['platform' => '>=2026.12', 'schema' => ['form' => 1, 'approval' => 1, 'print' => '3.0', 'dataflow' => 1, 'dashboard' => 1], 'breaking' => false]),
            'requires' => [
                'fields' => $requires,
                'plan_features' => $features,
                'quotas' => $quotas,
                'packages' => array_values((array) ($opt['requires_packages'] ?? [])),
                'services' => $services,
            ],
            'policy' => (array) ($opt['policy'] ?? []),
            'roles' => $roles,
            'localizable' => $localizable,
            'children' => array_values((array) ($opt['children'] ?? [])),
            'permissions' => ['network' => array_values((array) ($opt['permissions']['network'] ?? []))],
            'migrations' => $migrations,
        ];
    }
}
