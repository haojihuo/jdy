<?php

namespace App\Modules\Delegation\Services;

use App\Modules\Delegation\Support\Scope;
use App\Modules\Delegation\Support\Status;
use App\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * GET /internal/partner/delegate-context（契约 §5 H7）：网关每 30 秒、billing 每次扣点前来问「这个人此刻在这家企业还能以委托身份干活吗」。
 *
 * valid=true 必须同时满足（任何一条不满足都 valid=false，网关据此 401、billing 据此不改付款方）：
 *  - 委托功能开关开着；委托单存在；
 *  - company_id 是该委托的客户企业（生产，且委托含数据维护）或沙箱企业（沙箱）——其他企业一律无效，防止拿 A 委托的 token 进 B 企业；
 *  - user_id 是该委托在册（active）人员：伙伴侧且角色能进这一侧、状态在干活区间；或客户审核人、沙箱、状态在审核/验收区间；
 *  - 访问有效期未过。
 * 付款方：ai_payer=PARTNER → 伙伴企业；CUSTOMER → 客户企业，cap 为上限。used_points 由 billing 自己按 delegation_id 统计（此处恒 0，billing 取 max）。
 */
class DelegateContext
{
    /** @return array<string, mixed> */
    public function resolve(int $delegationId, int $userId, int $companyId): array
    {
        if (! (bool) config('partner.delegation_enabled', false)) {
            return self::invalid('feature_disabled');
        }
        $d = DB::table('dlg_delegations')->where('id', $delegationId)->first();
        if ($d === null) {
            return self::invalid('not_found');
        }
        $types = Clock::decode($d->types);
        $mode = null;
        if ($companyId > 0 && $companyId === (int) $d->customer_company_id && Scope::hasData($types)) {
            $mode = 'production';
        } elseif ($companyId > 0 && $d->sandbox_company_id && $companyId === (int) $d->sandbox_company_id && Scope::needsSandbox($types)) {
            $mode = 'sandbox';
        }
        if ($mode === null) {
            return self::invalid('company_mismatch');
        }
        if ($d->access_expires_at !== null && CarbonImmutable::parse((string) $d->access_expires_at, Clock::TZ)->lessThanOrEqualTo(Clock::now())) {
            return self::invalid('access_expired');
        }
        // 纵深防御：伙伴被冻结 / 清退时，即使暂停的事件还没处理到，也立即判无效（审核人是客户自己的人，不受影响）
        $partnerBlocked = false;
        if ($d->membership_id !== null) {
            $m = app(\App\Modules\Core\Services\PartnerDirectory::class)->membership((int) $d->membership_id);
            $partnerBlocked = $m === null || array_intersect(['PLATFORM_FROZEN', 'EXPELLED'], (array) ($m['flags'] ?? [])) !== []
                || in_array((string) ($m['status'] ?? ''), ['EXITED', 'TERMINATED', 'EXPELLED'], true);
        }
        $staff = DB::table('dlg_staff')->where('delegation_id', $d->id)->where('user_id', $userId)->where('status', 'active')->get();
        $role = null;
        foreach ($staff as $s) {
            if ($s->side === 'partner' && ! $partnerBlocked && in_array((string) $d->status, Status::PARTNER_WORKING, true)
                && in_array($mode, (array) (config('delegation.role_targets')[$s->role] ?? []), true)) {
                $role = (string) $s->role;
            }
            if ($role === null && $s->side === 'customer' && $s->role === 'reviewer' && $mode === 'sandbox'
                && in_array((string) $d->status, Status::REVIEWER_PREVIEW, true)) {
                $role = 'reviewer';
            }
        }
        if ($role === null) {
            return self::invalid($staff->isEmpty() ? 'not_staff' : ($partnerBlocked ? 'partner_blocked' : 'status_'.strtolower((string) $d->status)));
        }

        $scope = Clock::decode($d->scope_json);
        $payer = (string) $d->ai_payer === 'CUSTOMER' ? 'CUSTOMER' : 'PARTNER';
        $partnerCompany = $d->partner_company_id !== null ? (int) $d->partner_company_id : (int) DB::table('pt_subjects')->where('id', $d->partner_subject_id)->value('company_id');
        // 审核人是客户自己的人：AI 点数永远记客户
        $payerCompany = $role === 'reviewer' || $payer === 'CUSTOMER' ? (int) $d->customer_company_id : $partnerCompany;

        return [
            'valid' => true,
            'delegation_id' => (int) $d->id,
            'delegation_no' => (string) $d->no,
            'status' => (string) $d->status,
            'mode' => $mode,
            'target_company_id' => $companyId,
            'customer_company_id' => (int) $d->customer_company_id,
            'sandbox_company_id' => $d->sandbox_company_id !== null ? (int) $d->sandbox_company_id : null,
            'partner_subject_id' => (int) $d->partner_subject_id,
            'partner_name' => (string) ($d->partner_name ?? ''),
            'payer_company_id' => $payerCompany ?: null,
            'ai_payer' => $role === 'reviewer' ? 'CUSTOMER' : $payer,
            'ai_cap_points' => $payer === 'CUSTOMER' && $role !== 'reviewer' ? ($d->ai_cap_points !== null ? (int) $d->ai_cap_points : null) : null,
            'used_points' => 0,
            'scope_version' => (int) $d->scope_version,
            'staff_role' => $role,
            'expires_at' => $d->access_expires_at !== null ? CarbonImmutable::parse((string) $d->access_expires_at, Clock::TZ)->toIso8601String() : null,
            'scopes' => self::scopes($scope, $types, $mode, $mode === 'sandbox' ? self::referenceOnly((int) $d->id) : []),
        ];
    }

    /**
     * installer 克隆时自动带进沙箱的「只读引用」外部系统（sbx_sandboxes.reference_only_system_ids，G 写）。
     * 读不到（表没建 / 沙箱还没就绪）就是空：网关照旧放行搭建写口，发布时 Linter 的 REFERENCE_ONLY_MODIFIED 仍会拦。
     *
     * @return list<int>
     */
    private static function referenceOnly(int $delegationId): array
    {
        try {
            $raw = DB::table('sbx_sandboxes')->where('delegation_id', $delegationId)->value('reference_only_system_ids');
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', Clock::decode($raw)), static fn (int $v) => $v > 0)));
    }

    /**
     * 网关用的范围：生产只给数据范围；沙箱给搭建范围。
     * 沙箱里除了委托的系统，还有克隆进来的只读引用系统：以 mode=reference_only 下发，网关 Jdy2DelegationRoutes::isReferenceOnly
     * 据此拒绝对它们的写操作（R1 P2-1：原来只下发 new / modify，这道闸形同虚设）。
     *
     * @param  list<int>  $referenceOnly
     */
    private static function scopes(array $scope, array $types, string $mode, array $referenceOnly = []): array
    {
        $data = ['systems' => [], 'bulk_delete_confirm' => (int) ($scope['bulk_delete_confirm'] ?? 50)];
        $build = ['systems' => [], 'objects' => ['publish_config' => false, 'data_factory' => false, 'ai_tools' => false, 'ai_studio' => false]];
        if ($mode === 'production') {
            $data['systems'] = array_values(Scope::dataScope($scope));
        } else {
            $writable = [];
            foreach ((array) ($scope['systems'] ?? []) as $s) {
                if (in_array($s['mode'] ?? '', ['new', 'modify'], true)) {
                    $build['systems'][] = ['system_id' => (int) ($s['system_id'] ?? 0), 'mode' => (string) $s['mode']];
                    $writable[] = (int) ($s['system_id'] ?? 0);
                }
            }
            // 企业在范围里手工标的只读引用 + installer 自动发现的；同一系统既在可改范围又被标只读时以可改为准（网关按第一条匹配）
            foreach ((array) ($scope['systems'] ?? []) as $s) {
                if (($s['mode'] ?? '') === 'reference_only') {
                    $referenceOnly[] = (int) ($s['system_id'] ?? 0);
                }
            }
            foreach (array_values(array_unique($referenceOnly)) as $sid) {
                if ($sid > 0 && ! in_array($sid, $writable, true)) {
                    $build['systems'][] = ['system_id' => $sid, 'mode' => 'reference_only'];
                }
            }
            foreach (array_keys($build['objects']) as $k) {
                $build['objects'][$k] = (bool) (($scope['objects'] ?? [])[$k] ?? false);
            }
        }

        return ['data' => $data, 'build' => $build, 'sensitive_fields' => array_values((array) ($scope['sensitive_fields'] ?? []))];
    }

    private static function invalid(string $reason): array
    {
        return ['valid' => false, 'reason' => $reason];
    }
}
