<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Services\PartnerEntitlements;
use App\Modules\Core\Services\PlanCatalog;
use App\Modules\Flow\Http\FlowController;
use App\Modules\Flow\Services\InstancePresenter;
use App\Support\Api;
use App\Support\Clock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 企业 / 伙伴端只读：GET /me、/role-types、/plans（P1 §8.2） */
class PartnerController extends CoreController
{
    public function __construct(private readonly PartnerEntitlements $entitlements, private readonly PlanCatalog $plans) {}

    /** 当前企业的主体与各身份（全员可看概要，首页卡片 / 头像下拉用）；团队成员另看到权益快照 */
    public function me(Request $request): JsonResponse
    {
        $subject = $request->attributes->get('partner_subject');
        $person = $request->attributes->get('partner_person');
        $roles = (array) $request->attributes->get('partner_staff_roles', []);
        $memberships = (array) $request->attributes->get('partner_memberships', []);
        $caps = [];
        foreach ($memberships as $m) {
            $caps = array_merge($caps, $m['effective_capabilities']);
        }
        $companyId = $this->cid($request);
        $data = [
            'subject' => $subject,
            'person_subject' => $person,
            'memberships' => app(\App\Modules\Core\Services\PartnerDirectory::class)->withOpenRefs(array_values($memberships)),
            'person_memberships' => $person ? app(\App\Modules\Core\Services\PartnerDirectory::class)->withOpenRefs(app(\App\Modules\Core\Services\PartnerDirectory::class)->memberships((int) $person['id'])) : [],
            'staff_roles' => $roles,
            'capabilities' => array_values(array_unique($caps)),
            'is_partner' => $subject !== null && array_filter($memberships, fn ($m) => $m['live']) !== [],
            'can_join' => $request->attributes->get('role') === 'super_admin'
                && ! in_array($companyId, (array) config('partner.platform_company_ids'), true)
                && ! in_array($companyId, (array) config('partner.bridge_company_ids'), true)
                && ($subject === null || $subject['status'] !== 'BLACKLISTED'),
            'features' => ['delegation' => (bool) config('partner.delegation_enabled'), 'sandbox' => (bool) config('partner.sandbox_enabled')],
        ];
        // 被驳回后提前说明原因和何时能再申请；只给看得了申请的人（同 FlowController::READ_ROLES）
        if ($companyId > 0 && array_intersect(FlowController::READ_ROLES, $roles) !== [] && DB::getSchemaBuilder()->hasTable('pf_instances')) {
            $data['last_rejection'] = InstancePresenter::lastRejection($companyId);
        }
        if ($subject !== null && $roles !== []) {
            $data['entitlements'] = $this->entitlements->snapshot((int) $subject['id']);
        }

        return Api::ok($data);
    }

    /** 可申请的角色类型与套餐对比（已发布；不允许自助申请的只在已持有时出现） */
    public function roleTypes(Request $request): JsonResponse
    {
        $subject = $request->attributes->get('partner_subject');
        $held = collect((array) $request->attributes->get('partner_memberships', []))->filter(fn ($m) => $m['live'])->keyBy('role_type_code');
        $capNames = DB::table('pt_capabilities')->pluck('name', 'code');
        $out = [];
        foreach (DB::table('pt_role_types')->where('status', 'PUBLISHED')->orderBy('sort')->orderBy('id')->get() as $rt) {
            if (! $rt->self_apply && ! $held->has($rt->code)) {
                continue;
            }
            $caps = DB::table('pt_role_type_capabilities')->where('role_type_id', $rt->id)->where('version', $rt->published_version)->pluck('capability_code')->all();
            $out[] = [
                'code' => $rt->code, 'name' => $rt->name, 'icon' => $rt->icon, 'description' => $rt->description,
                'subject_types' => Clock::decode($rt->subject_types), 'qualifications' => Clock::decode($rt->qualifications),
                'self_apply' => (bool) $rt->self_apply,
                'subject_type_allowed' => $subject === null || in_array($subject['subject_type'], Clock::decode($rt->subject_types), true),
                'capabilities' => array_map(fn ($c) => ['code' => $c, 'name' => $capNames[$c] ?? $c], $caps),
                'held' => $held->has($rt->code) ? ['membership_id' => $held[$rt->code]['id'], 'status' => $held[$rt->code]['status'], 'plan_code' => $held[$rt->code]['plan_code']] : null,
                'plans' => $this->planList((int) $rt->id),
                'threshold_code' => $rt->default_threshold_code,
            ];
        }

        return Api::ok(['items' => $out]);
    }

    public function plans(Request $request): JsonResponse
    {
        $rtCode = (string) $request->query('role_type_code', '');
        $rtId = $rtCode !== '' ? DB::table('pt_role_types')->where('code', $rtCode)->value('id') : null;

        return Api::ok(['items' => $this->planList($rtId !== null ? (int) $rtId : null)]);
    }

    private function planList(?int $roleTypeId): array
    {
        $keys = DB::table('pt_entitlement_keys')->pluck('name', 'key');
        $q = DB::table('pt_plans')->where('is_latest', true)->where('status', 'PUBLISHED')->where('visible', true);
        if ($roleTypeId !== null) {
            $q->where('role_type_id', $roleTypeId);
        }

        return $q->orderBy('role_type_id')->orderBy('tier_rank')->get()->map(fn ($p) => [
            'id' => (int) $p->id, 'code' => $p->code, 'name' => $p->name, 'tier_rank' => (int) $p->tier_rank, 'version' => (int) $p->version,
            'role_type_code' => DB::table('pt_role_types')->where('id', $p->role_type_id)->value('code'),
            'applicable' => (bool) $p->applicable, 'description' => $p->description,
            'prices' => $this->plans->prices((int) $p->id),
            'grace_days' => (int) $p->grace_days, 'suspend_days' => (int) $p->suspend_days, 'deactivated_hold_days' => (int) $p->deactivated_hold_days,
            'deposit_required_cents' => (int) $p->deposit_required_cents, 'prepay_required_cents' => (int) $p->prepay_required_cents,
            'exit_fee_refund' => $p->exit_fee_refund, 'auto_renew_default' => (bool) $p->auto_renew_default,
            'threshold_code' => $this->plans->thresholdCode($p), 'onboarding_flow_code' => $this->plans->flowCode($p, 'onboarding'),
            // 按主体类型覆盖门槛；值为空 = 该主体类型不挂门槛（自然人申请推广渠道，R3 P1-4 前端据此提示）
            'threshold_by_subject' => Clock::decode($p->threshold_by_subject ?? null) ?: null,
            'entitlements' => array_map(fn ($e) => $e + ['name' => $keys[$e['key']] ?? $e['key']], $this->plans->entitlements((int) $p->id)),
            'gifts' => array_map(fn ($i) => ['item_code' => $i->item_code, 'item_type' => $i->item_type, 'meter_key' => $i->meter_key, 'edition_code' => $i->edition_code, 'wallet_code' => $i->wallet_code, 'amount' => (int) $i->amount, 'validity_days' => $i->validity_days, 'release_timing' => $i->release_timing, 'release_after_days' => $i->release_after_days], $this->plans->giftItems($p->gift_bundle_id !== null ? (int) $p->gift_bundle_id : null)),
        ])->all();
    }
}
