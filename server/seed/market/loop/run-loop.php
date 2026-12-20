<?php

/**
 * 首批自营商品的回环（契约 MZ16、§10.7）：按 systems/<slug>.json 蓝图在「源企业」里搭系统 → kit 导出（publish 模式）→ 机审 G1–G4
 * → jdpkg 打包 + 临时 Ed25519 密钥签名 → 读包验签 → 装进全新的「目标企业」→ 再导出 → 对象哈希逐个相等、contentHash 相等 → 回滚撤干净。
 *
 * 两个企业都是 SQLite 内存库 + kit 的 EmulatedWriter（G 的测试支撑，只读复用，和 kit tests/Market 的回环同一底座）。
 * 线上真实打包走 installer package_export（market:seed-first-batch --package），本脚本只验证蓝图本身能无损回环、能过机审。
 *
 * 用法（在 /tmp 副本里跑，不碰线上）：
 *   php -d zend.assertions=1 run-loop.php --kit=/path/to/packages/jdy-tenant-kit [--only=jxc,crm] [--out=/tmp/x/summary.json]
 * 退出码：0 全部通过；1 有不通过；2 参数 / 环境不对。签名密钥在临时目录生成、跑完删除，不打印。
 */

$opt = getopt('', ['kit:', 'only::', 'out::']);
$kit = rtrim((string) ($opt['kit'] ?? ''), '/');
if ($kit === '' || ! is_dir($kit.'/src') || ! is_dir($kit.'/tests/Support')) {
    fwrite(STDERR, "用法：php run-loop.php --kit=<packages/jdy-tenant-kit> [--only=slug,…] [--out=summary.json]\n");
    exit(2);
}
spl_autoload_register(static function (string $class) use ($kit): void {
    foreach (['Jdy2\\TenantKit\\Tests\\' => $kit.'/tests/', 'Jdy2\\TenantKit\\' => $kit.'/src/'] as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $f = $dir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($f)) {
                require $f;
            }

            return;
        }
    }
}, true, true);

use Jdy2\TenantKit\Adapters\AdapterRegistry;
use Jdy2\TenantKit\Archive\Jdpkg;
use Jdy2\TenantKit\Archive\Signer;
use Jdy2\TenantKit\Portable\PackageInstaller;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\Portabilizer;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Security\ContentScanner;
use Jdy2\TenantKit\Security\LeakScanner;
use Jdy2\TenantKit\Security\MarketLinter;
use Jdy2\TenantKit\Security\PiiScanner;
use Jdy2\TenantKit\Store\ArrayDocumentStore;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Support\Canonical;
use Jdy2\TenantKit\Tests\Market\Support\MemoryAssets;
use Jdy2\TenantKit\Tests\Support\EmulatedWriter;
use Jdy2\TenantKit\Tests\Support\SqliteTenant;

const SRC_COMPANY = 880011;
const DST_COMPANY = 880022;

/** @return array{0: Db, 1: ArrayDocumentStore, 2: EmulatedWriter} */
function tenant(int $companyId): array
{
    $db = new Db(new PDO('sqlite::memory:'));
    SqliteTenant::create($db);
    $docs = new ArrayDocumentStore();

    return [$db, $docs, new EmulatedWriter($db, $docs, $companyId)];
}

function field(int $n, array $f, callable $resolve): array
{
    $settings = [];
    foreach (['maxLength'] as $k) {
        if (isset($f[$k])) {
            $settings[$k] = $f[$k];
        }
    }
    if (isset($f['options'])) {
        $settings['options'] = array_map(static fn ($o) => ['label' => $o], $f['options']);
    }
    if ($f['type'] === 'member_picker') {
        $settings += ['scope' => 'all_members', 'customScopeMembers' => []];
    }
    if (isset($f['formula'])) {
        $settings['formulaText'] = $f['formula'];
    }
    if ($f['type'] === 'select_data') {
        $settings += $resolve($f);
    }

    return ['id' => 'fld_'.$n, 'code' => $f['code'], 'type' => $f['type'], 'label' => $f['label'], 'order' => $n, 'tabId' => null, 'visible' => true, 'parentId' => null,
        'readonly' => false, 'required' => false, 'layoutSpan' => '1/2', 'specialSettings' => $settings];
}

/**
 * 按蓝图搭系统。成员：每个角色分一个源企业成员（2、3、…），审批「按角色」= 指定成员，发布范围「roles」= 这些成员可管理全部数据。
 *
 * @return array{app: int, roles: list<array>, members: array<string, int>}
 */
function build(EmulatedWriter $w, array $bp): array
{
    $app = $w->createApp($bp['system']);
    $members = [];
    $roles = [];
    foreach ($bp['roles'] as $i => $r) {
        $members[$r['key']] = 2 + $i;
        $roles[] = ['key' => $r['key'], 'name' => $r['name'], 'members' => [2 + $i]];
    }
    $col = [];
    $fieldIds = [];   // 栏目键 → [code → fld_n]
    $defs = [];
    foreach ($bp['columns'] as $c) {
        $nodeType = $c['type'];
        $col[$c['key']] = $w->createColumn($app, $nodeType, $c['name'], isset($c['parent']) ? $col[$c['parent']] : null, 'seed:'.$c['key']);
    }
    foreach ($bp['columns'] as $c) {
        if (! in_array($c['type'], ['form', 'flow_form'], true)) {
            continue;
        }
        $id = $col[$c['key']];
        $fields = [];
        foreach ($c['fields'] as $i => $f) {
            $fieldIds[$c['key']][$f['code']] = 'fld_'.($i + 1);
        }
        foreach ($c['fields'] as $i => $f) {
            $fields[] = field($i + 1, $f, static function (array $f) use ($app, $col, $defs, $fieldIds, $bp, $c): array {
                $src = $f['source'];
                $name = '';
                foreach ($bp['columns'] as $x) {
                    if ($x['key'] === $src) {
                        $name = $x['name'];
                    }
                }
                $s = ['sourceSystemId' => $app, 'sourceColumnId' => $col[$src], 'sourceFormName' => $name];
                if (isset($defs[$src])) {
                    $s['sourceDefinitionId'] = $defs[$src];
                }
                $rules = [];
                $k = 1;
                foreach ((array) ($f['map'] ?? []) as $from => $to) {
                    if (isset($fieldIds[$src][$from], $fieldIds[$c['key']][$to])) {
                        $rules[] = ['id' => 'map_'.$k++, 'sourceFieldId' => $fieldIds[$src][$from], 'targetFieldId' => $fieldIds[$c['key']][$to]];
                    }
                }
                if ($rules !== []) {
                    $s['mappingRules'] = $rules;
                }

                return $s;
            });
        }
        $w->createDefinition($app, $id, ['formSchema' => ['title' => $c['name'], 'fieldCodeSeq' => count($fields)], 'fieldSchema' => $fields]);
        $defs[$c['key']] = (int) $w->latestDefinitionId($app, $id);
        if ($c['type'] === 'flow_form' && ! empty($c['approval'])) {
            $nodes = [];
            foreach ($c['approval'] as $i => $n) {
                $nodes[] = ['id' => 'appr_'.($i + 1), 'name' => $n['name'], 'type' => 'approval', 'approver' => ($n['mode'] ?? '') === 'role'
                    ? ['mode' => 'member', 'members' => [['id' => (string) $members[$n['role']], 'name' => '成员'.$members[$n['role']]]]]
                    : ['mode' => 'deptLeader', 'members' => [], 'deptLeaderLevel' => 1]];
            }
            $flow = $w->createApprovalFlow($app, $id, ['nodes' => $nodes, 'settings' => ['revokeRule' => 'before_approve']]);
            $w->enableApprovalFlow($app, $flow);
        }
        if (isset($c['print'])) {
            $cells = [];
            foreach ($c['print']['fields'] as $code) {
                $label = '';
                foreach ($c['fields'] as $f) {
                    if ($f['code'] === $code) {
                        $label = $f['label'];
                    }
                }
                $cells[] = [['value' => $label, 'binding' => null], ['value' => '{{'.$label.'}}', 'binding' => ['type' => 'field', 'fieldCode' => $code, 'fieldLabel' => $label]]];
            }
            $w->createPrintTemplate($app, $id, $c['print']['name'], ['cells' => $cells, 'paper' => ['size' => 'A4', 'orientation' => 'portrait'], 'merges' => [],
                'colWidths' => [120, 300], 'rowHeights' => array_fill(0, count($cells), 32), 'printOptions' => ['watermark' => false], 'subformRegions' => []]);
        }
        $scopes = null;
        if (($c['publish'] ?? 'all') === 'roles') {
            $ids = array_map(static fn ($r) => $members[$r], (array) $c['roles']);
            $scopes = [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => $ids], ['data_scope' => 'manage_own', 'member_scope' => 'all', 'sort_order' => 1]];
        }
        $w->publishForm($app, $id, $scopes);
    }
    foreach ($bp['columns'] as $c) {
        if ($c['type'] !== 'dashboard') {
            continue;
        }
        $id = $col[$c['key']];
        $widgets = [];
        foreach ($c['widgets'] as $i => $wd) {
            $widgets[] = ['id' => 'w'.($i + 1), 'type' => $wd['type'], 'style' => ['x' => ($i % 2) * 6, 'y' => intdiv($i, 2) * 4, 'w' => 6, 'h' => 4], 'dataSource' => ['sourceType' => 'form', 'sourceId' => $col[$wd['source']], 'systemId' => $app, 'columnId' => $col[$wd['source']]],
                'dataBinding' => ['value' => ['fieldId' => $fieldIds[$wd['source']][$wd['field']]]]];
        }
        $def = $w->createPageDefinition($app, $id, 'dashboard', ['pageId' => 'dashboard_'.$id, 'widgets' => $widgets]);
        $w->publishPage($app, $id, $def, null);
    }

    return ['app' => $app, 'roles' => $roles, 'members' => $members];
}

function gates(PortablePackage $pkg, $logical, $report, Db $srcDb, int $app): array
{
    $g1 = (new MarketLinter())->lint($pkg, $logical, $report);
    $needles = LeakScanner::needlesFromTenant($srcDb, [$app], SRC_COMPANY);
    $needles['allow'] = ['#^manifest\.json\#\$\.package\.publisher#'];
    $g2 = (new LeakScanner())->scan($pkg, $needles);
    $g3 = (new PiiScanner())->scan($pkg);
    $g4 = (new ContentScanner([], []))->scan($pkg);
    $bad = static fn (array $items) => array_values(array_filter($items, static fn ($i) => ($i['level'] ?? '') === 'error'));

    return ['G1' => $bad($g1), 'G2' => $bad($g2), 'G3_warn' => count($g3), 'G4' => $bad($g4)];
}

$catalog = json_decode((string) file_get_contents(__DIR__.'/../../../../market-service/app/Modules/Seed/Data/first-batch.json'), true)
    ?? json_decode((string) @file_get_contents(__DIR__.'/../first-batch.json'), true);
$only = isset($opt['only']) && $opt['only'] !== false ? array_filter(explode(',', (string) $opt['only'])) : [];
$files = glob(__DIR__.'/../systems/*.json') ?: [];
sort($files);
$codeOf = [];
foreach ((array) ($catalog['products'] ?? []) as $p) {
    if (! empty($p['blueprint'])) {
        $codeOf[basename($p['blueprint'], '.json')] = $p;
    }
}

$keyDir = sys_get_temp_dir().'/jdy2-mkt-seed-keys-'.bin2hex(random_bytes(4));
mkdir($keyDir, 0700);
$pub = Signer::generateKeyFiles($keyDir.'/sk', $keyDir.'/pk');
$signer = new Signer('seed-loop', $keyDir.'/sk');

$summary = [];
$fail = 0;
foreach ($files as $file) {
    $slug = basename($file, '.json');
    if ($only !== [] && ! in_array($slug, $only, true)) {
        continue;
    }
    $bp = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
    $p = $codeOf[$slug] ?? ['code' => 'com.platform.'.$slug, 'title' => $bp['system'], 'version' => '1.0.0'];
    $row = ['slug' => $slug, 'code' => $p['code'], 'ok' => false];
    try {
        [$sdb, $sdocs, $sw] = tenant(SRC_COMPANY);
        $sw->createApp('源企业里别的系统');   // 让源系统 id 不是 1，泄漏扫描更像线上
        $b = build($sw, $bp);
        $logical = (new TenantReader($sdb, $sdocs))->read([$b['app']]);
        $pkgMeta = ['id' => $p['code'], 'name' => $p['title'], 'version' => $p['version'] ?? '1.0.0', 'summary' => $p['subtitle'] ?? null,
            'publisher' => ['partner_id' => 0, 'name' => '平台官方']];
        ['package' => $pkg1, 'report' => $rep] = (new Portabilizer(new MemoryAssets()))->export($logical, ['roles' => $b['roles'], 'package' => $pkgMeta]);
        if ($rep->hasErrors()) {
            throw new RuntimeException('导出报告有错误：'.json_encode($rep->toArray(), JSON_UNESCAPED_UNICODE));
        }
        $g = gates($pkg1, $logical, $rep, $sdb, $b['app']);
        if ($g['G1'] !== [] || $g['G2'] !== [] || $g['G4'] !== []) {
            throw new RuntimeException('机审不通过：'.json_encode($g, JSON_UNESCAPED_UNICODE));
        }
        $zip = Jdpkg::sign(Jdpkg::write($pkg1), $signer);
        $read = Jdpkg::read($zip, ['seed-loop' => $pub]);
        if (! $read['signed'] || $read['package']->contentHash() !== $pkg1->contentHash()) {
            throw new RuntimeException('读包验签后内容不一致');
        }
        [$tdb, $tdocs, $tw] = tenant(DST_COMPANY);
        $tw->createApp('目标企业已有系统');
        $tw->createApp('目标企业已有系统 2');
        $bindings = [];
        $tRoles = [];
        foreach ($b['roles'] as $i => $r) {
            $bindings[$r['key']] = [['id' => 700 + $i, 'name' => '目标成员'.$i]];
            $tRoles[] = ['key' => $r['key'], 'name' => $r['name'], 'members' => [700 + $i]];
        }
        $installer = new PackageInstaller(new AdapterRegistry(), new MemoryAssets());
        $res = $installer->install($read['package'], $tw, ['target' => 'new_system', 'bindings' => $bindings, 'tag' => 'mkseed']);
        if ($res['status'] !== 'succeeded') {
            throw new RuntimeException('安装失败：'.json_encode($res['errors'], JSON_UNESCAPED_UNICODE));
        }
        $pkg2 = (new Portabilizer(new MemoryAssets()))->export((new TenantReader($tdb, $tdocs))->read([$res['system_id']]),
            ['roles' => $tRoles, 'previous_keys' => $res['installed_keys'], 'package' => $pkg1->manifest['package']])['package'];
        $diff = [];
        foreach (array_unique(array_merge(array_keys($pkg1->objects), array_keys($pkg2->objects))) as $k) {
            if ($pkg1->hashOf($k) !== $pkg2->hashOf($k)) {
                $diff[$k] = Canonical::json($pkg1->get($k)['data'] ?? null).' <> '.Canonical::json($pkg2->get($k)['data'] ?? null);
            }
        }
        if ($diff !== [] || $pkg1->contentHash() !== $pkg2->contentHash()) {
            throw new RuntimeException('再导出不一致：'.json_encode(array_slice($diff, 0, 3), JSON_UNESCAPED_UNICODE));
        }
        $rb = $installer->rollback($res['journal'], $tw);
        if (! $rb['ok'] || $rb['incomplete'] !== []) {
            throw new RuntimeException('回滚没撤干净：'.json_encode($rb, JSON_UNESCAPED_UNICODE));
        }
        $types = [];
        foreach ($pkg1->objects as $o) {
            $types[$o['type']] = ($types[$o['type']] ?? 0) + 1;
        }
        ksort($types);
        $row = ['slug' => $slug, 'code' => $p['code'], 'ok' => true, 'objects' => count($pkg1->objects), 'types' => $types,
            'content_hash' => $pkg1->contentHash(), 'jdpkg_sha256' => hash('sha256', $zip), 'g3_warn' => $g['G3_warn'], 'installed_system' => $res['system_id']];
    } catch (Throwable $e) {
        $fail++;
        $row['error'] = mb_substr($e->getMessage(), 0, 2000);
    }
    $summary[] = $row;
    printf("%-22s %s %s\n", $slug, $row['ok'] ? 'OK  ' : 'FAIL', $row['ok'] ? ($row['objects'].' 个对象 content='.substr($row['content_hash'], 0, 12)) : $row['error']);
}
foreach (glob($keyDir.'/*') ?: [] as $f) {
    unlink($f);
}
rmdir($keyDir);
if (! empty($opt['out'])) {
    file_put_contents((string) $opt['out'], json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}
printf("回环：%d 个，通过 %d，失败 %d\n", count($summary), count($summary) - $fail, $fail);
exit($fail > 0 ? 1 : 0);
