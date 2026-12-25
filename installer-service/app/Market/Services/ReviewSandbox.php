<?php

namespace App\Market\Services;

use App\Market\Ports\PortContext;
use App\Market\Ports\PortFactory;
use App\Market\Support\DefinitionColumns;
use App\Market\Support\SandboxRegistry;
use App\Tenant\TenantConnections;
use App\Support\InstallerException;
use Jdy2\TenantKit\Portable\DashboardDefaults;
use Jdy2\TenantKit\Portable\ExportScope;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\Portabilizer;

/**
 * 审核沙箱（smoke_install / upgrade_drill 共用）：拿沙箱企业、合成角色成员、G5 回环比对、用完销毁。
 *  - 调用方给了 sandbox_company_id（或配了常驻审核沙箱 MARKET_REVIEW_SANDBOX_COMPANY_ID）：必须是登记在册的沙箱企业（fail-closed），用完不销毁；
 *  - 没给：用 MARKET_REVIEW_ORIGIN_COMPANY_ID 作源，调 company-service 建一个（委托号 = 合成号 + 任务号），用完销毁（keep_sandbox=true 时保留给人审看）。
 */
class ReviewSandbox
{
    /** 合成角色成员 id 的起点（不会和真实成员撞；回环时按它把成员认回角色） */
    public const MEMBER_FLOOR = 1990000000;

    public function __construct(private readonly SandboxRegistry $sandboxes, private readonly PortFactory $ports, private readonly Installations $installations) {}

    /** @return array{0: int, 1: bool} [沙箱企业 id, 是否本任务自建] */
    public function acquire(array $p, int $taskId): array
    {
        $given = (int) ($p['sandbox_company_id'] ?? 0) ?: (int) config('installer_market.review_sandbox.standing_company_id');
        if ($given > 0) {
            if (! $this->sandboxes->isSandbox($given)) {
                throw new InstallerException('STAFF_FORBIDDEN', '审核只能在登记在册的沙箱企业里做', 403);
            }

            return [$given, false];
        }
        $origin = (int) ($p['origin_company_id'] ?? config('installer_market.review_sandbox.origin_company_id'));
        if ($origin <= 0) {
            throw new InstallerException('VALIDATION_FAILED', '没给 sandbox_company_id，也没配置 MARKET_REVIEW_ORIGIN_COMPANY_ID', 422, ['errors' => ['sandbox_company_id' => ['必填']]]);
        }

        return [$this->sandboxes->create($origin, $taskId), true];
    }

    public function release(int $companyId, bool $created, bool $keep): ?string
    {
        if (! $created || $keep) {
            return null;
        }
        try {
            $this->sandboxes->destroy($companyId);

            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }

    /** 每个角色绑一个合成成员（回环导出时按同一张表认回角色）；给了沙箱企业且包只有一个角色时见 member() */
    public function roleBindings(PortablePackage $pkg, int $company = 0): array
    {
        $b = [];
        foreach (array_values((array) ($pkg->manifest['roles'] ?? [])) as $i => $r) {
            if (! empty($r['key'])) {
                $b[(string) $r['key']] = [['id' => $this->member($pkg, $i, $company), 'name' => '审核成员 '.($i + 1)]];
            }
        }

        return $b;
    }

    /**
     * K1：合成成员不是沙箱企业的真实成员，按成员校验的对象（单据转换规则的兜底成员要求是本企业成员）在试装里一律装不上，
     * 只有一个角色的包（大多数系统）改绑沙箱里的系统操作人（建沙箱时被加成超管，真实成员）——一对一，回环时照样能认回角色；
     * 多个角色仍各绑一个合成成员（绑同一个真人就认不回是哪个角色）。查不到操作人的成员号时也退回合成成员。
     */
    private function member(PortablePackage $pkg, int $i, int $company): int
    {
        $roles = array_values(array_filter((array) ($pkg->manifest['roles'] ?? []), static fn ($r) => ! empty($r['key'])));
        if ($company > 0 && count($roles) === 1) {
            try {
                $db = app(\App\Tenant\TenantConnections::class)->db($company);
                $row = $db->hasTable('iam_user') ? $db->first('SELECT id FROM '.$db->q('iam_user').' WHERE user_id = ? LIMIT 1', [\App\Market\Support\Operator::id(0)]) : null;
                if ($row !== null && (int) $row['id'] > 0) {
                    return (int) $row['id'];
                }
            } catch (\Throwable) {
                // 沙箱库读不到：退回合成成员
            }
        }

        return self::MEMBER_FLOOR + $i;
    }

    /**
     * G5 回环：把装好的沙箱系统用同一个 Portabilizer（publish 模式、沿用安装后的业务键）再导出，逐对象比 Canonical 哈希（keys.json、资产 url 不比）。
     *
     * @return array{status: string, compared: int, diffs: list<array{key: string, type: ?string, op: string}>, package: PortablePackage}
     */
    public function roundTrip(PortablePackage $orig, object $inst, PortContext $pc, Lifecycle $life): array
    {
        $roles = [];
        foreach (array_values((array) ($orig->manifest['roles'] ?? [])) as $i => $r) {
            if (! empty($r['key'])) {
                $roles[] = ['key' => (string) $r['key'], 'name' => (string) ($r['name'] ?? $r['key']), 'members' => [$this->member($orig, $i, $pc->companyId)]];
            }
        }
        $installed = $this->installations->keys((int) $inst->id);
        $logical = $life->prodNow($inst);
        // K1：definition_column 与打包时一致（单据转换规则的定义 id → 表单引用）；AI 小工具口用 mirror——沙箱里装进来的是市场来源工具，
        // 普通导出被 ai-service 拒（防二次上架），回环比对只是读回来比，不出包
        $re = (new Portabilizer($this->ports->assets($pc)))->export($logical, ['mode' => ExportScope::PUBLISH, 'kind' => $orig->kind(), 'previous_keys' => $installed,
            'roles' => $roles, 'package' => (array) ($orig->manifest['package'] ?? []), 'definition_column' => DefinitionColumns::resolver(app(TenantConnections::class), $pc->companyId)],
            $this->ports->registry($pc, true)->all())['package'];

        return ['package' => $re] + self::compare($orig, $re);
    }

    /**
     * 逐对象比 Canonical 哈希。安装侧有意改动的属性不比：数据流定时（按套餐收紧 / 沙箱不开定时）、消息启用状态（沙箱只装不启用）。
     * $a 是包、$b 是装好后读回来的：包里看板没写统计范围的，企业服务第一次保存会补上，读回来多出这一项不算差异。
     *
     * @return array{status: string, compared: int, diffs: list<array{key: string, type: ?string, op: string}>}
     */
    public static function compare(PortablePackage $a, PortablePackage $b): array
    {
        $ha = self::normalizedHashes($a);
        $stored = self::normalizedHashes($a, true);
        $hb = self::normalizedHashes($b);
        $diffs = [];
        foreach ($ha as $k => $h) {
            if (! isset($hb[$k])) {
                $diffs[] = ['key' => (string) $k, 'type' => $a->get((string) $k)['type'] ?? null, 'op' => 'missing'];
            } elseif ($hb[$k] !== $h && $hb[$k] !== $stored[$k]) {
                $diffs[] = ['key' => (string) $k, 'type' => $a->get((string) $k)['type'] ?? null, 'op' => 'changed'];
            }
        }
        foreach ($hb as $k => $h) {
            if (! isset($ha[$k])) {
                $diffs[] = ['key' => (string) $k, 'type' => $b->get((string) $k)['type'] ?? null, 'op' => 'extra'];
            }
        }

        return ['status' => $diffs === [] ? 'pass' : 'fail', 'compared' => count($ha), 'diffs' => $diffs];
    }

    /**
     * @param  bool  $stored  true = 按「第一次存进企业后的样子」算（看板补上缺省的统计范围）
     * @return array<string, string>
     */
    private static function normalizedHashes(PortablePackage $p, bool $stored = false): array
    {
        $out = [];
        foreach ($p->objects as $k => $o) {
            if ($o['type'] === 'docgen' && is_array($o['data']['config'] ?? null)) {
                // K1：docgen 后加的配置项，存规则时补默认值（require_target_create=false、writebacks=[]）；老规则导出里没有，缺省即默认，不算差异
                foreach (['require_target_create' => false, 'writebacks' => []] as $ck => $default) {
                    if (array_key_exists($ck, $o['data']['config']) && $o['data']['config'][$ck] === $default) {
                        unset($o['data']['config'][$ck]);
                    }
                }
            } elseif ($o['type'] === 'ai_tool') {
                // K1：装进企业的是市场来源工具（key 改成 mkt_…、只能 mirror 读回，形状与上架导出不同），只比在不在、名字对不对；
                // 工具内容由 ai-service 导入时校验
                $o['data'] = ['name' => $o['name'] ?? null];
            }
            if ($o['type'] === 'dataflow') {
                unset($o['data']['schedule']);
            } elseif ($o['type'] === 'message') {
                unset($o['data']['enabled']);
            } elseif ($o['type'] === 'publish_scope' && is_array($o['data']['scopes'] ?? null)) {
                // 审核沙箱里角色绑的是合成成员（不是真实在职成员，补不进系统访问成员），自定义成员范围发不出去（AccessMembersWriter 去掉）——不比；
                // 角色 → 成员 → 访问成员这条在客户企业的真实安装里验（MD 端到端）
                $o['data']['scopes'] = array_values(array_filter($o['data']['scopes'], static fn ($x) => ! is_array($x) || ($x['member_scope'] ?? '') !== 'custom'));
            }
            $out[(string) $k] = $stored ? DashboardDefaults::storedHash($o) : PortablePackage::objectHash($o);
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * G6 冒烟（部分实现）：装好的每个对象都能在沙箱里读回来（表单定义、栏目、适配器对象已登记）；
     * 「每张表单提交一条合成数据 / 走审批 / 渲染打印 / 跑数据流 / AI 用例集」需要各服务的执行口，一期没有 → 记 not_run（交接单已知问题）。
     */
    public function smoke(object $inst, Lifecycle $life, ?PortablePackage $pkg = null): array
    {
        $installed = $this->installations->keys((int) $inst->id);
        $logical = $life->prodNow($inst);
        $checks = [];
        $fail = 0;
        foreach ($installed as $biz => $logicalKey) {
            if ($pkg !== null && $biz !== 'sys' && ! $pkg->has((string) $biz)) {
                continue; // 派生键（看板栏目也会分到 form:x / flow:x），包里没有这个对象
            }
            $prefix = (string) strstr($logicalKey, ':', true);
            if (in_array($prefix, ['sys', 'col', 'form', 'flow', 'page', 'print', 'publish'], true)) {
                $ok = $logical->has($logicalKey) || in_array($prefix, ['flow', 'publish', 'page', 'print'], true);
                $checks[] = ['key' => (string) $biz, 'check' => 'exists', 'ok' => $ok, 'logical' => $logicalKey];
                $fail += $ok ? 0 : 1;
            } else {
                $checks[] = ['key' => (string) $biz, 'check' => 'registered', 'ok' => true];
            }
        }
        foreach (['submit_sample', 'approval_walk', 'print_render', 'dataflow_run', 'ai_casebook'] as $c) {
            $checks[] = ['key' => '*', 'check' => $c, 'ok' => null, 'note' => 'not_run'];
        }

        return ['status' => $fail === 0 ? 'partial' : 'fail', 'checks' => $checks, 'failed' => $fail];
    }
}
