<?php

namespace App\Modules\Delegation\Http\Controllers;

use App\Http\Middleware\PartnerContext;
use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Delegation\Support\Status;
use App\Support\Api;
use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴端工作台 /api/v1/partner/delegations/workbench/**。
 * 权限：
 *  - 当前企业必须是伙伴主体（PartnerContext::requireSubject），只看 partner_subject_id = 自己的单子，别家一律 404；
 *  - 接受 / 拒绝 / 换人 / 申请终止：PARTNER_ADMIN（SUPER_ADMIN 视同）；
 *  - 进入 / 进度 / 提交 / 撤回：被指派到该单的人（提交、撤回限 lead 或伙伴管理员）；
 *  - DELEGATE_STAFF 只能看到自己被指派的单；
 *  - 委托会话一律不能调（Concerns::gate）。
 */
class WorkbenchController
{
    use Concerns;

    public function __construct(private readonly DelegationService $svc) {}

    public function index(Request $r): JsonResponse
    {
        $subject = $this->subject($r);
        [$page, $size] = $this->paging($r);
        $q = DB::table('dlg_delegations')->where('partner_subject_id', $subject['id'])->where('status', '!=', Status::DRAFT);
        if (! $this->isPartnerAdmin($r)) {
            $ids = DB::table('dlg_staff')->where('user_id', $this->userId($r))->where('side', 'partner')->where('status', 'active')->pluck('delegation_id')->all();
            $q->whereIn('id', $ids ?: [0]);
        }
        $tab = (string) $r->query('tab', 'all');
        if ($tab === 'pending') {
            $q->where('status', Status::PENDING_ACCEPT);
        } elseif ($tab === 'active') {
            $q->whereIn('status', Status::OPEN);
        } elseif ($tab === 'review') {
            // 已提交、等客户审核 / 发布 / 验收的单子（前端「待审核」页签，R3 P2）
            $q->whereIn('status', [Status::SUBMITTED, Status::APPROVED, Status::PUBLISHING, Status::PUBLISHED, Status::PUBLISH_FAILED, Status::ACCEPTANCE]);
        } elseif ($tab === 'done') {
            $q->whereIn('status', Status::FINAL);
        }
        if ($s = (string) $r->query('status', '')) {
            $q->whereIn('status', explode(',', $s));
        }
        $total = (clone $q)->count();
        $uid = $this->userId($r);
        $items = $q->orderByDesc('id')->forPage($page, $size)->get()->map(fn ($d) => $this->partnerShape($d, $uid))->all();

        return Api::ok(['items' => $items, 'total' => $total]);
    }

    public function show(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id);

        return Api::ok($this->partnerShape($d, $this->userId($r), [
            'staff' => array_values(array_filter($this->staff($d), static fn ($s) => $s['side'] === 'partner')),
            'submissions' => DB::table('dlg_submissions')->where('delegation_id', $d->id)->orderByDesc('id')->get()
                // 驳回意见要给伙伴看（R3 P1-12）；审核人是谁属于客户内部信息，去掉
                ->map(fn ($s) => ['reviewer_user_id' => null] + $this->submissionShape($s, $d))->all(),
        ]));
    }

    public function staffCandidates(Request $r): JsonResponse
    {
        $subject = $this->subject($r);
        PartnerContext::requireStaff($r, ...(array) config('delegation.partner_manage_roles', ['PARTNER_ADMIN']));
        $rows = DB::table('pt_company_staff')->where('company_id', (int) $subject['company_id'])->whereIn('role', (array) config('delegation.assignable_roles', []))->get(['user_id', 'role', 'display_name']);
        $by = [];
        foreach ($rows as $row) {
            $uid = (int) $row->user_id;
            $by[$uid] ??= ['user_id' => $uid, 'name' => $row->display_name, 'mobile_tail' => null, 'roles' => [], 'busy_count' => 0];
            $by[$uid]['roles'][] = (string) $row->role;
        }
        if ($by !== []) {
            $busy = DB::table('dlg_staff as s')->join('dlg_delegations as d', 'd.id', '=', 's.delegation_id')
                ->where('d.partner_subject_id', $subject['id'])->where('s.side', 'partner')->where('s.status', 'active')->whereIn('d.status', Status::OPEN)
                ->whereIn('s.user_id', array_keys($by))->select('s.user_id', DB::raw('count(*) as c'))->groupBy('s.user_id')->pluck('c', 'user_id');
            foreach ($busy as $uid => $c) {
                $by[(int) $uid]['busy_count'] = (int) $c;
            }
        }

        return Api::ok(array_values($by));
    }

    public function accept(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id, true);
        $mid = $r->input('membership_id');
        $d = $this->svc->accept($d, $this->subject($r), $this->userId($r), $mid !== null && (int) $mid > 0 ? (int) $mid : null,
            (array) $r->input('staff', []), (bool) $r->input('ai_payer_confirmed', false));

        return Api::ok($this->partnerShape($d, $this->userId($r)));
    }

    public function decline(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id, true);

        return Api::ok($this->partnerShape($this->svc->decline($d, $this->userId($r), $this->reason($r)), $this->userId($r)));
    }

    public function setStaff(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id, true);

        return Api::ok($this->partnerShape($this->svc->setStaff($d, $this->subject($r), $this->userId($r), (array) $r->input('staff', [])), $this->userId($r)));
    }

    public function staffOf(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id);

        return Api::ok(array_values(array_filter($this->staff($d), static fn ($s) => $s['side'] === 'partner')));
    }

    public function timelineOf(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->timeline($this->load($r, $id)));
    }

    public function enter(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id);

        return Api::ok($this->svc->enter($d, $this->userId($r), (string) $r->input('target', '')));
    }

    public function progress(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id);
        $this->assertLead($r, $d);

        return Api::ok($this->partnerShape($this->svc->progress($d, $this->userId($r), (array) $r->input('milestones', [])), $this->userId($r)));
    }

    public function submit(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id);
        $this->assertLead($r, $d);

        return Api::ok($this->partnerShape($this->svc->submit($d, $this->userId($r), (string) $r->input('note', '')), $this->userId($r)));
    }

    public function withdraw(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id);
        $this->assertLead($r, $d);

        return Api::ok($this->partnerShape($this->svc->withdraw($d, $this->userId($r)), $this->userId($r)));
    }

    public function requestTerminate(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id, true);

        return Api::ok($this->partnerShape($this->svc->requestTerminate($d, $this->userId($r), $this->reason($r)), $this->userId($r)));
    }

    // ---------------------------------------------------------------- 内部

    private function subject(Request $r): array
    {
        $this->gate($r);

        return PartnerContext::requireSubject($r);
    }

    private function load(Request $r, int $id, bool $manage = false): object
    {
        $subject = $this->subject($r);
        $d = DB::table('dlg_delegations')->where('id', $id)->where('partner_subject_id', (int) $subject['id'])->where('status', '!=', Status::DRAFT)->first();
        if ($d === null) {
            throw new PartnerException('NOT_FOUND', '委托单不存在', 404);
        }
        if ($manage) {
            PartnerContext::requireStaff($r, ...(array) config('delegation.partner_manage_roles', ['PARTNER_ADMIN']));
        } elseif (! $this->isPartnerAdmin($r) && ! DB::table('dlg_staff')->where('delegation_id', $d->id)->where('side', 'partner')->where('user_id', $this->userId($r))->where('status', 'active')->exists()) {
            throw new PartnerException('NOT_FOUND', '委托单不存在', 404);
        }

        return $d;
    }

    private function isPartnerAdmin(Request $r): bool
    {
        $have = (array) $r->attributes->get('partner_staff_roles', []);

        return array_intersect(array_merge(['SUPER_ADMIN'], (array) config('delegation.partner_manage_roles', ['PARTNER_ADMIN'])), $have) !== [];
    }

    private function assertLead(Request $r, object $d): void
    {
        if ($this->isPartnerAdmin($r)) {
            return;
        }
        $me = DB::table('dlg_staff')->where('delegation_id', $d->id)->where('side', 'partner')->where('user_id', $this->userId($r))->where('status', 'active')->value('role');
        if ($me !== 'lead') {
            throw PartnerException::staffForbidden('只有负责人或伙伴管理员可以操作');
        }
    }

    /** 伙伴侧看不到客户内部信息：审核人 id、授权同步错误等去掉 */
    private function partnerShape(object $d, int $uid, array $extra = []): array
    {
        $out = $this->svc->shape($d, 'partner', $uid, $extra);
        $out['reviewer_user_ids'] = [];
        $out['my_role'] = DB::table('dlg_staff')->where('delegation_id', $d->id)->where('side', 'partner')->where('user_id', $uid)->where('status', 'active')->value('role');
        unset($out['access_sync_error']);
        if ($d->status === Status::PENDING_ACCEPT) {
            $out['customer_scope_summary'] = ['systems' => count((array) (Clock::decode($d->scope_json)['systems'] ?? []))];
        }

        return $out;
    }
}
