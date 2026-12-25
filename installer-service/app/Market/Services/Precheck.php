<?php

namespace App\Market\Services;

use App\Market\Support\DeptPlaceholders;
use App\Market\Support\MarketClient;
use App\Market\Support\PackageRepository;
use App\Market\Support\UsageCheck;
use App\Support\InstallerException;
use App\Tenant\TenantConnections;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Mapping\FieldMapper;

/**
 * 安装预检（包侧，同步只读）+ 安装向导数据（MF1）。MA 在下单确认（Checkout）与安装向导里调。
 * body {company_id, user_id?, package_sha256, version_id?, target?, mode?: field_match, field_map?}
 * 返回 {ok, items:[{key, level: error|warn|info, msg, fix_url, data?}], usage: UsageCheck::look() 的结果（组合包为 null）, wizard:{...}}：
 *   wizard.kind / target_kinds（可选安装形态）/ name
 *   wizard.roles[{key, name, hint, required, min, used_by}]         角色占位（绑定本企业成员，没绑的默认绑给安装人）
 *   wizard.departments[{key, name, hint, used_by}]                  部门占位（总控补充①：待绑定的部门清单）
 *   wizard.company_departments[{id, name, parent_id, path}]          本企业部门（供选择；≤5000）
 *   wizard.field_match {map, missing_required, missing_optional, target_fields}   模板挂表单时的字段映射（mode=field_match 或模板类目标给了表单时）
 *   wizard.requires {plan_features, quotas, services}、wizard.managed_targets（托管系统不能作为目标）
 * 绑定回传：install payload.bindings 里 {"role:x": [{id,name}], "dept:d1": [部门 id…]}（MA 原样透传即可）。
 */
class Precheck
{
    public function __construct(
        private readonly PackageRepository $repo,
        private readonly TenantConnections $tenants,
        private readonly InstallService $installer,
        private readonly MarketClient $market,
        private readonly UsageCheck $usage,
    ) {}

    public function run(array $b): array
    {
        $company = (int) ($b['company_id'] ?? 0);
        $sha = (string) ($b['package_sha256'] ?? '');
        if ($company <= 0 || ! preg_match('/^[0-9a-f]{64}$/', $sha)) {
            throw new InstallerException('VALIDATION_FAILED', '缺少 company_id / package_sha256', 422, ['errors' => ['company_id' => ['必填'], 'package_sha256' => ['必填']]]);
        }
        $items = [];
        $add = static function (string $key, string $level, string $msg, ?string $fix = null) use (&$items): void {
            $items[] = ['key' => $key, 'level' => $level, 'msg' => $msg, 'fix_url' => $fix];
        };
        if (! $this->repo->exists($sha)) {
            $add('package', 'error', '安装包还没到安装器（请稍后重试或联系平台）');

            return ['ok' => false, 'items' => $items, 'wizard' => null];
        }
        try {
            $read = $this->repo->inspect($sha);
        } catch (InstallerException $e) {
            $add('package', 'error', '安装包损坏：'.$e->getMessage());

            return ['ok' => false, 'items' => $items, 'wizard' => null];
        }
        $pkg = $read['package'];
        if (! $read['signed']) {
            $add('package.signature', 'error', '这个版本还没有平台签名，不能安装');
        }
        $kind = $pkg->kind();
        $target = (array) ($b['target'] ?? []);
        $wizard = ['kind' => $kind, 'name' => (string) ($pkg->manifest['package']['name'] ?? ''), 'version' => (string) ($pkg->manifest['package']['version'] ?? ''),
            'target_kinds' => [], 'roles' => array_values((array) ($pkg->manifest['roles'] ?? [])), 'departments' => DeptPlaceholders::placeholders($pkg),
            'company_departments' => [], 'field_match' => null, 'requires' => (array) ($pkg->manifest['requires'] ?? []), 'children' => (array) ($pkg->manifest['children'] ?? [])];
        unset($wizard['requires']['fields']);
        foreach (['new_system', 'into_system', 'onto_form', 'tool', 'bundle'] as $tk) {
            try {
                $this->installer->targetKind($kind, $tk);
                $wizard['target_kinds'][] = $tk;
            } catch (InstallerException) {
            }
        }

        // 兼容：平台版本
        $want = (string) ($pkg->manifest['compat']['platform'] ?? '');
        $info = $this->market->platformInfo();
        if ($want !== '' && preg_match('/^>=\s*([0-9.]+)$/', $want, $m) && is_array($info) && ! empty($info['version'])
            && version_compare((string) $info['version'], $m[1], '<')) {
            $add('compat.platform', 'error', '这个应用需要平台版本 '.$want.'，当前 '.$info['version']);
        }

        try {
            $db = $this->tenants->db($company);
            $wizard['company_departments'] = array_values(DeptPlaceholders::companyDepartments($db));
        } catch (\Throwable) {
            $add('tenant', 'warn', '暂时读不到企业数据，安装时会再检查');
            $db = null;
        }
        // 用量自检：没说装到哪的（商品详情页）按默认形态算，让人先看到需要多少、放不放得下
        $usage = null;
        if (empty($b['sandbox']) && $kind !== 'bundle') {
            try {
                $want = $this->installer->targetKind($kind, (string) ($target['kind'] ?? ''));
                $usage = $this->usage->look($company, $this->usage->demand($pkg, $want), in_array($want, ['into_system', 'onto_form'], true) ? (int) ($target['system_id'] ?? 0) : 0);
                array_push($items, ...UsageCheck::items($usage));
            } catch (InstallerException) {
                // 安装形态不对：下面核目标时会报
            }
        }
        if ($wizard['departments'] !== []) {
            $add('departments', 'info', '有 '.count($wizard['departments']).' 个部门设置需要绑定到本企业的部门（不绑也能装，之后在设计里补）');
        }
        $wizard['managed_targets'] = DB::table('ins_installations')->where('company_id', $company)->where('mode', 'MANAGED')->whereIn('status', Installations::LIVE)
            ->where('system_id', '>', 0)->pluck('system_id')->map(fn ($v) => (int) $v)->values()->all();

        if (($target['kind'] ?? '') !== '' && $kind !== 'bundle') {
            try {
                $tk = $this->installer->targetKind($kind, (string) ($target['kind'] ?? ''));
                if ($db !== null) {
                    $uid = (int) ($b['user_id'] ?? 0);
                    $this->installer->guardTarget($company, $tk, $target, $uid > 0 ? $uid : null, (bool) ($b['sandbox'] ?? false));
                }
            } catch (InstallerException $e) {
                foreach ((array) ($e->data['items'] ?? [['key' => 'target', 'level' => 'error', 'msg' => $e->getMessage(), 'fix_url' => null]]) as $it) {
                    $items[] = $it;
                }
                $tk = null;
            }
            $isTemplate = in_array($kind, ['template.approval', 'template.print', 'template.dataflow'], true) || ($kind === 'ai_tool' && ($tk ?? '') === 'onto_form');
            if ($db !== null && $tk === 'onto_form' && ($isTemplate || ($b['mode'] ?? '') === 'field_match')) {
                $form = $this->installer->targetForm($company, (int) ($target['system_id'] ?? 0), (int) ($target['column_id'] ?? 0));
                $requires = (array) ($pkg->manifest['requires']['fields'] ?? []);
                $m = (new FieldMapper())->map($requires, (array) ($form['fieldSchema'] ?? []), array_map('strval', (array) ($b['field_map'] ?? [])));
                $wizard['field_match'] = ['requires' => $requires, 'map' => $m['map'], 'missing_required' => $m['missing_required'], 'missing_optional' => $m['missing_optional'],
                    'target_fields' => array_values(array_map(static fn ($f) => ['id' => $f['id'] ?? null, 'code' => $f['code'] ?? null, 'label' => $f['label'] ?? null, 'type' => $f['type'] ?? null], (array) ($form['fieldSchema'] ?? [])))];
                foreach ($m['missing_required'] as $k) {
                    $add('field:'.$k, empty($target['add_missing']) ? 'error' : 'warn', '目标表单缺少字段「'.$k.'」'.(empty($target['add_missing']) ? '（可在向导里手动对应，或勾选「自动补字段」）' : '（安装时自动补上）'));
                }
                foreach ($m['missing_optional'] as $k) {
                    $add('field:'.$k, 'info', '可选字段「'.$k.'」没对上，相关内容会留空');
                }
            }
        }
        $ok = array_filter($items, static fn ($i) => $i['level'] === 'error') === [];

        return ['ok' => $ok, 'items' => $items, 'usage' => $usage, 'wizard' => $wizard];
    }
}
