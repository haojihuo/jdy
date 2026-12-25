<?php

namespace App\Modules\Flow\Http;

use App\Modules\Eligibility\Metrics\MetricCatalog;
use App\Modules\Eligibility\Services\ThresholdService;
use App\Modules\Flow\Runtime\Engine;
use App\Modules\Flow\Runtime\PaymentService;
use App\Modules\Flow\Services\ExamService;
use App\Modules\Flow\Services\InstancePresenter;
use App\Modules\Flow\Support\Api;
use App\Modules\Flow\Support\Ctx;
use App\Modules\Flow\Support\FlowException;
use App\Modules\Flow\Support\Idempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 企业端 /api/v1/partner/flow/**（P2 §7.1；中间件 partner.web）。
 * 入驻 / 升级 / 退出 / 续费的「发起」在 A 的 /partner/memberships/**，A 发事件后 B 自动建实例；
 * 这里只直接发起 A 没有入口的用途（恢复、资料变更），其余用途返回 409 USE_MEMBERSHIP_API。
 */
class EnterpriseController extends FlowController
{
    public const DIRECT_PURPOSES = ['reactivate', 'profile_change'];

    public function __construct(private readonly Engine $engine, private readonly InstancePresenter $view) {}

    // ---------------- 门槛 ----------------

    /** GET eligibility?role_type_code=&plan_code=&purpose=onboard：进度（不强制重算；D 类指标读快照） */
    public function eligibility(Request $r, ThresholdService $th): JsonResponse
    {
        $in = $r->validate(['role_type_code' => 'required|string|max:32', 'plan_code' => 'nullable|string|max:32', 'purpose' => 'nullable|string|max:16']);
        $cid = Ctx::companyId($r);
        $th->markViewed($cid);
        $res = $th->evaluateFor($cid, $in['role_type_code'], $in['plan_code'] ?? null, $in['purpose'] ?? 'onboard', false);
        $last = DB::table('pf_instances')->where('company_id', $cid)->where('role_type_code', $in['role_type_code'])->where('status', 'rejected')
            ->whereNotNull('cooldown_until')->orderByDesc('id')->first();
        $res['cooldown_until'] = $last !== null && strtotime((string) $last->cooldown_until) > time() ? (string) $last->cooldown_until : null;

        return Api::ok($res);
    }

    /** POST eligibility/refresh：D 类指标立即重算（每企业 10 分钟一次） */
    public function refresh(Request $r, ThresholdService $th): JsonResponse
    {
        $this->requireStaff($r, self::READ_ROLES);

        return Api::ok($th->refresh(Ctx::companyId($r)));
    }

    /** GET metrics：指标目录（企业端只给名称 / 单位 / 去完成入口，用于展示） */
    public function metrics(): JsonResponse
    {
        return Api::ok(array_map(static fn ($m) => array_intersect_key($m, array_flip(['key', 'name', 'category', 'unit', 'guide'])), MetricCatalog::describe()));
    }

    // ---------------- 申请 ----------------

    public function index(Request $r): JsonResponse
    {
        [$page, $size] = $this->page($r);
        $q = DB::table('pf_instances')->where('company_id', Ctx::companyId($r));
        $person = $r->attributes->get('partner_person');
        if (Ctx::companyId($r) === 0 && is_array($person)) {
            $q = DB::table('pf_instances')->where('company_id', 0)->where('subject_id', (int) $person['id']);
        } elseif (is_array($person) && ($r->query('scope') === 'person' || $r->boolean('include_person'))) {
            // 自然人主体的申请（company_id=0、subject_id=本人）：在企业里登录时也要能看到（R3 P1-4）。
            // scope=person 只看本人；include_person=1 与本企业的合在一起。可见性与 ownInstance 一致。
            $pid = (int) $person['id'];
            $q = $r->query('scope') === 'person'
                ? DB::table('pf_instances')->where('company_id', 0)->where('subject_id', $pid)
                : DB::table('pf_instances')->where(fn ($w) => $w->where('company_id', Ctx::companyId($r))->orWhere(fn ($x) => $x->where('company_id', 0)->where('subject_id', $pid)));
        }
        foreach (['status', 'purpose', 'role_type_code'] as $f) {
            if ($r->filled($f)) {
                $q->where($f, (string) $r->query($f));
            }
        }
        if ($r->filled('membership_id')) {
            $q->where('membership_id', (int) $r->query('membership_id'));
        }
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('id')->forPage($page, $size)->get();

        return Api::ok(['total' => $total, 'page' => $page, 'page_size' => $size, 'items' => $rows->map(fn ($i) => $this->view->brief($i))->all()]);
    }

    /** POST applications：只发起「恢复」「资料变更」；带 Idempotency-Key 防重 */
    public function store(Request $r): JsonResponse
    {
        $this->requireStaff($r, self::WRITE_ROLES);
        $in = $r->validate([
            'purpose' => 'required|string|max:16', 'role_type_code' => 'required|string|max:32', 'membership_id' => 'nullable|integer',
            'plan_code' => 'nullable|string|max:32', 'reason' => 'nullable|string|max:255', 'reuse_last' => 'nullable|boolean',
        ]);
        if (! in_array($in['purpose'], self::DIRECT_PURPOSES, true)) {
            throw new FlowException('USE_MEMBERSHIP_API', '入驻、升级、退出、续费请在伙伴中心的身份页发起', 409, ['purpose' => $in['purpose']]);
        }
        $cid = Ctx::companyId($r);

        return Idempotency::run(Ctx::idemKey($r), 'flow.apply', $cid, function () use ($r, $in, $cid) {
            $i = $this->engine->start($in + ['company_id' => $cid, 'user_id' => Ctx::userId($r), 'by' => 'user'], $this->actor($r));

            return Api::ok($this->view->detail($i, false), 'ok', 201);
        });
    }

    public function show(Request $r, string $no): JsonResponse
    {
        $i = $this->ownInstance($r, $no);
        $this->requireInstanceStaff($r, $i, self::READ_ROLES);

        return Api::ok($this->view->detail($i, false));
    }

    /** GET by-membership/{id}：A 建身份后前端用身份 id 找到对应流程实例（最近一条） */
    public function byMembership(Request $r, int $id): JsonResponse
    {
        $i = DB::table('pf_instances')->where('membership_id', $id)->orderByDesc('id')->first();
        if ($i === null) {
            throw FlowException::notFound('这个身份还没有流程申请');
        }
        $i = $this->ownInstance($r, (string) $i->instance_no);
        $this->requireInstanceStaff($r, $i, self::READ_ROLES);

        return Api::ok($this->view->detail($i, false));
    }

    public function node(Request $r, string $no, int $runId): JsonResponse
    {
        $i = $this->ownInstance($r, $no);
        $this->requireInstanceStaff($r, $i, self::READ_ROLES);
        $run = $this->run($i, $runId);
        if ($run->actor !== 'E') {
            throw FlowException::state($run->actor, ['E'], '这个节点由平台办理');
        }

        return Api::ok($this->view->node($i, $run));
    }

    public function draft(Request $r, string $no, int $runId): JsonResponse
    {
        $i = $this->ownInstance($r, $no);
        $this->requireInstanceStaff($r, $i, self::WRITE_ROLES);
        // client_id：这个页面的随机标识，只用来认出「上次其实存上了、页面没收到回包」的重发
        $in = $r->validate(['data' => 'present|array', 'rev' => 'required|integer|min:0', 'client_id' => 'nullable|string|max:64']);

        return Api::ok($this->engine->saveDraft($i, $runId, $in['data'], (int) $in['rev'], $this->actor($r), $in['client_id'] ?? null));
    }

    public function submit(Request $r, string $no, int $runId): JsonResponse
    {
        $i = $this->ownInstance($r, $no);
        $this->requireInstanceStaff($r, $i, self::WRITE_ROLES);
        $in = $r->validate(['data' => 'present|array', 'rev' => 'required|integer|min:0']);

        return Idempotency::run(Ctx::idemKey($r), 'flow.submit.'.$runId, (int) $i->company_id, function () use ($r, $i, $runId, $in, $no) {
            $this->engine->submit($i, $runId, $in['data'], (int) $in['rev'], $this->actor($r));

            return Api::ok($this->view->detail($this->ownInstance($r, $no), false));
        });
    }

    public function payment(Request $r, string $no, int $runId): JsonResponse
    {
        $i = $this->ownInstance($r, $no);
        $this->requireInstanceStaff($r, $i, self::READ_ROLES);
        $run = $this->run($i, $runId);
        if ($run->node_type !== 'payment') {
            throw FlowException::state($run->node_type, ['payment'], '这个节点不是缴费');
        }

        return Api::ok(app(PaymentService::class)->info($i, $run));
    }

    public function withdraw(Request $r, string $no): JsonResponse
    {
        $i = $this->ownInstance($r, $no);
        $this->requireInstanceStaff($r, $i, self::WRITE_ROLES);
        $reason = $r->validate(['reason' => 'nullable|string|max:255'])['reason'] ?? null;
        $this->engine->withdraw($i, $this->actor($r), $reason);

        return Api::ok($this->view->detail($this->ownInstance($r, $no), false));
    }

    // ---------------- 考试 / 培训（企业员工本人参加，不限团队角色） ----------------

    public function examStart(Request $r, string $no, int $runId, ExamService $svc): JsonResponse
    {
        $i = $this->ownInstance($r, $no);

        return Api::ok($svc->start($i, $runId, Ctx::userId($r), Ctx::companyRole($r)));
    }

    public function examAttempt(Request $r, int $id, ExamService $svc): JsonResponse
    {
        return Api::ok($svc->presentAttempt($this->ownAttempt($r, $id), false));
    }

    public function examAnswer(Request $r, int $id, ExamService $svc): JsonResponse
    {
        $in = $r->validate(['answers' => 'present|array']);

        return Api::ok($svc->answer($this->ownAttempt($r, $id), $in['answers']));
    }

    public function examSubmit(Request $r, int $id, ExamService $svc): JsonResponse
    {
        $in = $r->validate(['answers' => 'nullable|array']);
        $a = $this->ownAttempt($r, $id);

        return Idempotency::run(Ctx::idemKey($r), 'flow.exam.'.$id, Ctx::companyId($r), fn () => Api::ok($svc->submit($a, $in['answers'] ?? null, Ctx::companyRole($r))));
    }

    /**
     * Y（X4 遗留）：作答按「申请主体」校验，而不是按当前企业——自然人申请（company_id=0、subject_id=本人）的作答
     * company_id 也是 0，原来按企业查会 404。作答必须是本人的，且所属实例对当前请求可见（与 ownInstance 同口径）。
     */
    private function ownAttempt(Request $r, int $id): object
    {
        $a = DB::table('pf_exam_attempts')->where('id', $id)->first();
        if ($a === null || (int) $a->user_id !== Ctx::userId($r)) {
            throw FlowException::notFound('作答不存在');
        }
        $no = DB::table('pf_instances')->where('id', $a->instance_id)->value('instance_no');
        if ($no === null) {
            throw FlowException::notFound('作答不存在');
        }
        try {
            $this->ownInstance($r, (string) $no);
        } catch (FlowException) {
            throw FlowException::notFound('作答不存在');
        }

        return $a;
    }

    public function trainingProgress(Request $r, string $no, int $runId, ExamService $svc): JsonResponse
    {
        $i = $this->ownInstance($r, $no);
        $in = $r->validate(['item_id' => 'required|string|max:64', 'seconds' => 'required|integer|min:0|max:3600']);

        return Api::ok($svc->progress($i, $runId, Ctx::userId($r), $in['item_id'], (int) $in['seconds']));
    }

    public function trainingConfirm(Request $r, string $no, int $runId, ExamService $svc): JsonResponse
    {
        $i = $this->ownInstance($r, $no);
        $in = $r->validate(['item_id' => 'required|string|max:64']);

        return Api::ok($svc->confirm($i, $runId, Ctx::userId($r), $in['item_id']));
    }
}
