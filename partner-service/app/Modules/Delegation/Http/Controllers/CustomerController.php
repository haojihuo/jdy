<?php

namespace App\Modules\Delegation\Http\Controllers;

use App\Modules\Delegation\Services\AuditLogs;
use App\Modules\Delegation\Services\Cooperations;
use App\Modules\Delegation\Services\DataChanges;
use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Delegation\Support\ReviewComments;
use App\Modules\Delegation\Support\Scope;
use App\Modules\Delegation\Support\Status;
use App\Support\Api;
use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * 企业端（委托方）/api/v1/partner/delegations/customer/**。
 * 权限：
 *  - 委托单只按「网关盖的企业号 = customer_company_id」查，别家企业的单一律 404（不暴露存在性）；
 *  - 管理（建 / 发 / 暂停 / 终止 / 延期 / 发布 / 回滚 / 改付款方）：企业角色在 delegation.customer_manage_roles（默认超管），或单子的创建人；
 *  - 看单子：管理者、创建人、审核人；审核 / 验收：审核人或管理者；
 *  - 委托会话（伙伴员工以客户身份进来）一律不能调（Concerns::gate）。
 */
class CustomerController
{
    use Concerns;

    public function __construct(private readonly DelegationService $svc) {}

    /**
     * 两个开关的当前值（不过 gate）：开关关着时企业端 / 伙伴端页面据此显示「暂未开放」，而不是让每个接口报 FEATURE_DISABLED。
     * 只读配置，不含任何业务数据，所以对所有登录用户开放。
     */
    public function features(): JsonResponse
    {
        return Api::ok([
            'delegation_enabled' => (bool) config('partner.delegation_enabled', false),
            'sandbox_enabled' => (bool) config('partner.delegation_enabled', false) && (bool) config('partner.sandbox_enabled', false),
        ]);
    }

    public function templates(Request $r): JsonResponse
    {
        $this->gate($r);
        $sandbox = (bool) config('partner.sandbox_enabled', false);
        $items = DB::table('dlg_scope_templates')->where('enabled', true)->orderBy('sort')->get()->map(function ($t) use ($sandbox) {
            $types = Clock::decode($t->types);

            return ['code' => $t->code, 'name' => $t->name, 'types' => $types, 'description' => $t->description,
                'scope_json' => Clock::decode($t->scope_json), 'requires_sandbox' => Scope::needsSandbox($types), 'available' => $sandbox || ! Scope::needsSandbox($types)];
        })->all();

        // 前端按数组取（service/api/partner-delegation.ts），沙箱开关体现在每项的 available
        return Api::ok($items);
    }

    public function partners(Request $r, Cooperations $coops): JsonResponse
    {
        $this->gate($r);
        $this->assertManager($r);

        return Api::ok($coops->partnersOf($this->companyId($r)));
    }

    public function index(Request $r): JsonResponse
    {
        $this->gate($r);
        [$page, $size] = $this->paging($r);
        $q = DB::table('dlg_delegations')->where('customer_company_id', $this->companyId($r));
        if (! $this->isManager($r)) {
            $uid = $this->userId($r);
            $ids = DB::table('dlg_staff')->where('user_id', $uid)->where('side', 'customer')->pluck('delegation_id')->all();
            $q->where(fn ($w) => $w->where('created_by', $uid)->orWhereIn('id', $ids ?: [0]));
        }
        $tab = (string) $r->query('tab', 'all');
        if ($tab === 'draft') {
            $q->where('status', Status::DRAFT);
        } elseif ($tab === 'active') {
            $q->whereIn('status', array_merge(Status::OPEN, [Status::PENDING_ACCEPT]));
        } elseif ($tab === 'review') {
            $q->whereIn('status', [Status::SUBMITTED, Status::APPROVED, Status::PUBLISHED, Status::ACCEPTANCE]);
        } elseif ($tab === 'done') {
            $q->whereIn('status', Status::FINAL);
        }
        if ($s = (string) $r->query('status', '')) {
            $q->whereIn('status', explode(',', $s));
        }
        if ($kw = trim((string) $r->query('keyword', ''))) {
            $q->where(fn ($w) => $w->where('no', 'like', '%'.$kw.'%')->orWhere('partner_name', 'like', '%'.$kw.'%'));
        }
        $total = (clone $q)->count();
        $uid = $this->userId($r);
        $items = $q->orderByDesc('id')->forPage($page, $size)->get()->map(fn ($d) => $this->svc->shape($d, 'customer', $uid))->all();

        return Api::ok(['items' => $items, 'total' => $total]);
    }

    public function store(Request $r): JsonResponse
    {
        $this->gate($r);
        $this->assertManager($r);
        $d = $this->svc->createDraft($this->companyId($r), $this->userId($r), $r->all());

        return Api::ok($this->svc->shape($d, 'customer', $this->userId($r)), 'ok', 201);
    }

    public function show(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id);

        return Api::ok($this->svc->shape($d, 'customer', $this->userId($r), [
            'staff' => $this->staff($d), 'data_rollback_open' => $this->svc->dataRollbackOpen($d),
            'current_submission' => ($s = DB::table('dlg_submissions')->where('delegation_id', $d->id)->orderByDesc('id')->first()) ? $this->submissionShape($s, $d) : null,
        ]));
    }

    public function update(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id, true);

        return Api::ok($this->svc->shape($this->svc->updateDraft($d, $r->all()), 'customer', $this->userId($r)));
    }

    public function action(Request $r, int $id, string $action): JsonResponse
    {
        $uid = $this->userId($r);
        if ($action === 'accept') {
            // 验收：审核人或管理者
            $d = $this->load($r, $id);
            $this->assertReviewer($r, $d);
            $d = $this->svc->complete($d, 'customer', $uid);

            return Api::ok($this->svc->shape($d, 'customer', $uid) + ['feedback_url' => 'service-provider_feedback?target=delegation:'.$d->id]);
        }
        $d = $this->load($r, $id, true);
        $d = match ($action) {
            'send' => $this->svc->send($d, $uid),
            'cancel' => $this->svc->cancel($d, $uid),
            'pause' => $this->svc->pause($d, 'customer', $uid, 'CUSTOMER', $this->reason($r, false)),
            'resume' => $this->svc->resume($d, 'customer', $uid),
            'terminate' => $this->svc->terminate($d, 'customer', $uid, $this->reason($r)),
            'extend' => $this->svc->extend($d, $uid, $r->all()),
            'go-live' => $this->svc->goLive($d, $uid),
            'rollback' => $this->svc->rollbackPublish($d, $uid),
            'retry-prepare' => $this->svc->retryPrepare($d, $uid),
            default => throw PartnerException::validation(['action' => ['不支持的操作']]),
        };

        return Api::ok($this->svc->shape($d, 'customer', $uid));
    }

    public function aiPayer(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id, true);
        $cap = $r->input('ai_cap_points');
        $d = $this->svc->setAiPayer($d, $this->userId($r), (string) $r->input('ai_payer', 'PARTNER'), $cap !== null && $cap !== '' ? (int) $cap : null);

        return Api::ok($this->svc->shape($d, 'customer', $this->userId($r)));
    }

    public function timelineOf(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->timeline($this->load($r, $id)));
    }

    public function staffOf(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->staff($this->load($r, $id)));
    }

    public function sessionsOf(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->sessions($this->load($r, $id)));
    }

    public function auditLogs(Request $r, int $id, AuditLogs $logs): JsonResponse
    {
        $d = $this->load($r, $id);
        [$page, $size] = $this->paging($r, 200);

        return Api::ok($logs->list((int) $d->id, $r->query(), $page, $size));
    }

    public function auditExport(Request $r, int $id, AuditLogs $logs): Response
    {
        $d = $this->load($r, $id, true);
        $csv = $logs->csv((int) $d->id, $r->query());
        $this->svc->log($d, 'audit_exported', 'customer', $this->userId($r));

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="delegation-'.$d->no.'-audit.csv"']);
    }

    public function dataChanges(Request $r, int $id, DataChanges $changes): JsonResponse
    {
        $d = $this->load($r, $id);
        [$page, $size] = $this->paging($r, 200);

        return Api::ok($changes->list((int) $d->id, $r->query('batch_id'), $page, $size) + ['rollback_open' => $this->svc->dataRollbackOpen($d)]);
    }

    public function rollbackData(Request $r, int $id, DataChanges $changes): JsonResponse
    {
        $d = $this->load($r, $id, true);
        if (! $this->svc->dataRollbackOpen($d)) {
            throw PartnerException::stateConflict((string) $d->status, Status::DATA_ROLLBACK, '已超过数据回滚期限');
        }
        $res = $changes->rollback($d, ['ids' => (array) $r->input('ids', []), 'batch_id' => (string) $r->input('batch_id', ''), 'all' => (bool) $r->input('all', false)], $this->userId($r));
        $this->svc->log($d, 'data_rolled_back', 'customer', $this->userId($r), null, null, ['ok' => $res['ok'], 'skipped' => count($res['skipped']), 'failed' => count($res['failed'])]);

        return Api::ok($res);
    }

    public function submissions(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id);

        return Api::ok(DB::table('dlg_submissions')->where('delegation_id', $d->id)->orderByDesc('id')->get()->map(fn ($s) => $this->submissionShape($s, $d))->all());
    }

    public function submission(Request $r, int $id, int $sid): JsonResponse
    {
        $d = $this->load($r, $id);
        $s = DB::table('dlg_submissions')->where('delegation_id', $d->id)->where('id', $sid)->first();
        if ($s === null) {
            throw new PartnerException('NOT_FOUND', '提交记录不存在', 404);
        }

        return Api::ok($this->submissionShape($s, $d) + ['delegation' => $this->svc->shape($d, 'customer', $this->userId($r))]);
    }

    public function review(Request $r, int $id, int $sid, string $verdict): JsonResponse
    {
        $d = $this->load($r, $id);
        $this->assertReviewer($r, $d);
        // comment（总体意见）与 comments（字符串或逐对象意见）两种都收，落库统一成 {comment, items}（ReviewComments）
        $c = ReviewComments::normalize($r->input('comment'), $r->input('comments'));
        if ($verdict === 'reject' && $c['comment'] === '' && $c['items'] === []) {
            throw PartnerException::validation(['comment' => ['驳回请写明修改意见']]);
        }
        $d = $this->svc->review($d, $sid, $this->userId($r), $verdict === 'approve', $c);

        return Api::ok($this->svc->shape($d, 'customer', $this->userId($r)));
    }

    public function precheck(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->svc->precheck($this->load($r, $id, true)));
    }

    public function publish(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id, true);

        return Api::ok($this->svc->shape($this->svc->publish($d, $this->userId($r), (array) $r->input('options', [])), 'customer', $this->userId($r)));
    }

    public function previewEnter(Request $r, int $id): JsonResponse
    {
        $d = $this->load($r, $id);

        return Api::ok($this->svc->previewEnter($d, $this->userId($r)));
    }

    // ---------------------------------------------------------------- 权限

    private function load(Request $r, int $id, bool $manage = false): object
    {
        $this->gate($r);
        $d = DB::table('dlg_delegations')->where('id', $id)->where('customer_company_id', $this->companyId($r))->first();
        if ($d === null) {
            throw new PartnerException('NOT_FOUND', '委托单不存在', 404);
        }
        $uid = $this->userId($r);
        $isManager = $this->isManager($r) || (int) $d->created_by === $uid;
        if ($manage && ! $isManager) {
            throw PartnerException::staffForbidden('只有企业超管或委托创建人可以操作');
        }
        if (! $isManager && ! in_array($uid, array_map('intval', Clock::decode($d->reviewer_user_ids)), true)) {
            throw new PartnerException('NOT_FOUND', '委托单不存在', 404);
        }

        return $d;
    }

    private function isManager(Request $r): bool
    {
        return in_array((string) $r->attributes->get('role'), (array) config('delegation.customer_manage_roles', ['super_admin']), true);
    }

    private function assertManager(Request $r): void
    {
        if (! $this->isManager($r)) {
            throw PartnerException::staffForbidden('只有企业超管可以发起委托');
        }
    }

    private function assertReviewer(Request $r, object $d): void
    {
        $uid = $this->userId($r);
        if (! $this->isManager($r) && (int) $d->created_by !== $uid && ! in_array($uid, array_map('intval', Clock::decode($d->reviewer_user_ids)), true)) {
            throw PartnerException::staffForbidden('只有审核人可以审核 / 验收');
        }
    }
}
