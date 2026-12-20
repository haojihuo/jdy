<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Contracts\ApplicationGate;
use App\Modules\Core\Services\CompanyDirectory;
use App\Modules\Core\Services\PartnerDirectory;
use App\Modules\Core\Services\PartnerEntitlements;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\Score\Services\ExitObligations;
use App\Support\Api;
use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * /api/v1/partner/memberships/**（P1 §8.2 伙伴端）。
 * 权限（P6 B.3.2）：申请、撤回、退出只有企业超管（owner）；续费 / 升降级 / 自动续费 / 缴费：超管、伙伴事务管理员、财务；查看：任一团队角色。
 * 自然人主体的身份由本人操作。跨企业的身份一律 404。
 */
class MembershipController extends CoreController
{
    public function __construct(private readonly PartnerLifecycle $lifecycle, private readonly PartnerDirectory $directory) {}

    public function index(Request $request): JsonResponse
    {
        $items = [];
        if ($request->attributes->get('partner_subject') !== null) {
            $this->staff($request);
            $items = $this->directory->withOpenRefs(array_values((array) $request->attributes->get('partner_memberships', [])));
        }
        $person = $request->attributes->get('partner_person');

        return Api::ok(['items' => $items, 'person_items' => $person ? $this->directory->withOpenRefs($this->directory->memberships((int) $person['id'])) : []]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $m = $this->ownMembership($request, $id);
        $this->authorizeOn($request, $m);
        $subjectId = (int) $m['subject_id'];
        $usage = [];
        foreach (app(PartnerEntitlements::class)->snapshot($subjectId) as $key => $v) {
            $usage[$key] = $v;
        }

        return Api::ok([
            'membership' => $this->directory->withOpenRefs([$m])[0],
            'plan' => DB::table('pt_plans')->where('id', $m['plan_id'])->first(),
            'entitlements' => $usage,
            'periods' => DB::table('pt_membership_periods')->where('membership_id', $id)->orderByDesc('id')->get(),
            'open_change' => DB::table('pt_plan_changes')->where('membership_id', $id)->whereNotNull('open_key')->first(),
            'timeline' => DB::table('pt_membership_events')->where('membership_id', $id)->orderByDesc('id')->limit(100)->get(),
            'obligations' => ExitObligations::forPartner(DB::table('pt_exit_obligations')->where('membership_id', $id)->orderBy('id')->get()),
            'settlements' => DB::table('pt_exit_settlements')->where('membership_id', $id)->orderBy('seq')->get(['step', 'seq', 'amount_cents', 'status', 'due_at', 'done_at']),
        ]);
    }

    /** 申请（APPLYING）。企业主体：超管；自然人主体（subject_type=NATURAL_PERSON）：本人 */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'role_type_code' => 'required|string|max:32',
            'plan_code' => 'required|string|max:32',
            'subject_type' => 'nullable|string|in:ENTERPRISE,INDIVIDUAL_BUSINESS,NATURAL_PERSON',
            'months' => 'nullable|integer|in:12,24,36',
            'display_name' => 'nullable|string|max:128',
        ]);
        $companyId = $this->cid($request);
        $userId = $this->uid($request);
        $type = $data['subject_type'] ?? null;
        if ($type === 'NATURAL_PERSON') {
            $subjectId = $this->lifecycle->ensureSubject(null, $userId, 'NATURAL_PERSON', (string) ($data['display_name'] ?? ''));
        } else {
            if ($request->attributes->get('role') !== 'super_admin') {
                throw PartnerException::staffForbidden('只有企业超级管理员能申请成为合作伙伴');
            }
            $company = app(CompanyDirectory::class)->company($companyId);
            $type ??= $company && $company['enterprise_type'] && str_contains($company['enterprise_type'], '个体') ? 'INDIVIDUAL_BUSINESS' : 'ENTERPRISE';
            $subjectId = $this->lifecycle->ensureSubject($companyId, null, $type, (string) ($data['display_name'] ?? ($company['name'] ?? '')), $company['credit_code'] ?? null);
        }
        // 套餐对该主体类型明确不挂门槛（threshold_by_subject，种子里推广渠道对自然人）时不过申请闸
        $rtRow = DB::table('pt_role_types')->where('code', $data['role_type_code'])->first();
        $planRow = $rtRow ? app(\App\Modules\Core\Services\PlanCatalog::class)->latest($data['plan_code'], (int) $rtRow->id) : null;
        if ($planRow === null || ! app(\App\Modules\Core\Services\PlanCatalog::class)->thresholdSkipped($planRow, $type)) {
            app(ApplicationGate::class)->check($subjectId, $data['role_type_code'], $data['plan_code'], ['company_id' => $type === 'NATURAL_PERSON' ? null : $companyId, 'user_id' => $userId, 'subject_type' => $type, 'months' => $data['months'] ?? null]);
        }
        $id = $this->lifecycle->createApplication($subjectId, $data['role_type_code'], $data['plan_code'], array_filter(['operator_id' => $userId, 'months' => $data['months'] ?? null]));

        return Api::ok(['membership' => $this->directory->membership($id)], 'ok', 201);
    }

    public function withdraw(Request $request, int $id): JsonResponse
    {
        $m = $this->ownMembership($request, $id);
        $this->authorizeOn($request, $m, owner: true);
        $reason = (string) $request->input('reason', '申请人撤回');
        if (! in_array($m['status'], ['APPLYING', 'ONBOARDING'], true)) {
            throw PartnerException::stateConflict($m['status'], ['APPLYING', 'ONBOARDING']);
        }
        $this->lifecycle->withdraw($id, mb_substr($reason, 0, 255), $this->uid($request));

        return Api::ok(['membership' => $this->directory->membership($id)]);
    }

    /** 入驻缴费单（B 的缴费节点也可以直接调 PartnerLifecycle::feeOrder） */
    public function pay(Request $request, int $id): JsonResponse
    {
        $m = $this->ownMembership($request, $id);
        $this->authorizeOn($request, $m, roles: ['PARTNER_ADMIN', 'FINANCE']);

        return Api::ok($this->lifecycle->feeOrder($id, $this->uid($request)));
    }

    public function renew(Request $request, int $id): JsonResponse
    {
        $m = $this->ownMembership($request, $id);
        $this->authorizeOn($request, $m, roles: ['PARTNER_ADMIN', 'FINANCE']);
        $to = $request->validate(['to_plan_code' => 'nullable|string|max:32'])['to_plan_code'] ?? null;

        return Api::ok($this->lifecycle->renewalOrder($id, $to, $this->uid($request)));
    }

    public function upgradeQuote(Request $request, int $id): JsonResponse
    {
        $m = $this->ownMembership($request, $id);
        $this->authorizeOn($request, $m, roles: ['PARTNER_ADMIN', 'FINANCE']);
        $to = (string) $request->query('to_plan_code', '');
        if ($to === '') {
            throw PartnerException::validation(['to_plan_code' => ['必填']]);
        }

        return Api::ok($this->lifecycle->upgradeQuote($id, $to));
    }

    public function upgrade(Request $request, int $id): JsonResponse
    {
        $m = $this->ownMembership($request, $id);
        $this->authorizeOn($request, $m, roles: ['PARTNER_ADMIN', 'FINANCE']);
        $to = $request->validate(['to_plan_code' => 'required|string|max:32'])['to_plan_code'];

        return Api::ok($this->lifecycle->requestUpgrade($id, $to, $this->uid($request)));
    }

    public function downgrade(Request $request, int $id): JsonResponse
    {
        $m = $this->ownMembership($request, $id);
        $this->authorizeOn($request, $m, roles: ['PARTNER_ADMIN']);
        $to = $request->validate(['to_plan_code' => 'required|string|max:32'])['to_plan_code'];
        $this->lifecycle->requestDowngrade($id, $to, $this->uid($request));

        return Api::ok(['open_change' => DB::table('pt_plan_changes')->where('membership_id', $id)->whereNotNull('open_key')->first()]);
    }

    public function cancelChange(Request $request, int $id): JsonResponse
    {
        $m = $this->ownMembership($request, $id);
        $this->authorizeOn($request, $m, roles: ['PARTNER_ADMIN', 'FINANCE']);
        $this->lifecycle->cancelChange($id, $this->uid($request));

        return Api::ok(null);
    }

    public function autoRenew(Request $request, int $id): JsonResponse
    {
        $m = $this->ownMembership($request, $id);
        $this->authorizeOn($request, $m, roles: ['PARTNER_ADMIN', 'FINANCE']);
        $on = (bool) $request->validate(['auto_renew' => 'required|boolean'])['auto_renew'];
        $this->lifecycle->setAutoRenew($id, $on, $this->uid($request));

        return Api::ok(['auto_renew' => $on]);
    }

    public function exit(Request $request, int $id): JsonResponse
    {
        $m = $this->ownMembership($request, $id);
        $this->authorizeOn($request, $m, owner: true);
        $reason = $request->validate(['reason' => 'required|string|max:255'])['reason'];

        return Api::ok($this->lifecycle->requestExit($id, $reason, $this->uid($request)));
    }

    public function gifts(Request $request, int $id): JsonResponse
    {
        $m = $this->ownMembership($request, $id);
        $this->authorizeOn($request, $m);
        $rows = DB::table('pt_gift_grants')->where('subject_id', $m['subject_id'])->where('role_type_id', $m['role_type_id'])->orderBy('id')->get()
            ->map(fn ($g) => ['id' => (int) $g->id, 'membership_id' => (int) $g->membership_id, 'item_code' => $g->item_code, 'item_type' => $g->item_type, 'amount' => (int) $g->amount, 'status' => $g->status, 'release_at' => $g->release_at, 'granted_at' => $g->granted_at, 'clawed_back_at' => $g->clawed_back_at, 'item' => Clock::decode($g->item)]);

        return Api::ok(['items' => $rows]);
    }

    /** 变更记录（时间线），分页 */
    public function events(Request $request, int $id): JsonResponse
    {
        $m = $this->ownMembership($request, $id);
        $this->authorizeOn($request, $m);
        $per = min(100, max(1, (int) $request->query('per_page', 20)));
        $page = max(1, (int) $request->query('page', 1));
        $q = DB::table('pt_membership_events')->where('membership_id', $id);
        $total = (clone $q)->count();

        return Api::ok(['items' => $q->orderByDesc('id')->forPage($page, $per)->get()->map(fn ($e) => (array) $e + ['payload' => Clock::decode($e->payload ?? null)]), 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    /** 本主体全部身份的礼包发放记录（GET /gifts） */
    public function allGifts(Request $request): JsonResponse
    {
        $subject = $request->attributes->get('partner_subject');
        if ($subject === null) {
            return Api::ok(['items' => []]);
        }
        $this->staff($request);
        $rows = DB::table('pt_gift_grants')->where('subject_id', $subject['id'])->orderByDesc('id')->get()
            ->map(fn ($g) => ['id' => (int) $g->id, 'membership_id' => (int) $g->membership_id, 'item_code' => $g->item_code, 'item_type' => $g->item_type, 'amount' => (int) $g->amount, 'status' => $g->status, 'release_at' => $g->release_at, 'granted_at' => $g->granted_at, 'clawed_back_at' => $g->clawed_back_at, 'item' => Clock::decode($g->item)]);

        return Api::ok(['items' => $rows]);
    }

    /** 自然人身份只能本人操作；企业身份按团队角色（owner=true 时只有超管） */
    private function authorizeOn(Request $request, array $m, bool $owner = false, array $roles = []): void
    {
        $person = $request->attributes->get('partner_person');
        if ($person !== null && (int) $person['id'] === (int) $m['subject_id']) {
            return;
        }
        if ($owner) {
            if (! in_array('SUPER_ADMIN', (array) $request->attributes->get('partner_staff_roles', []), true)) {
                throw PartnerException::staffForbidden('只有企业超级管理员能做这个操作');
            }

            return;
        }
        $this->staff($request, ...$roles);
    }
}
