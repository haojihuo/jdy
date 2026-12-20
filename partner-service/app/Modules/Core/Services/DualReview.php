<?php

namespace App\Modules\Core\Services;

use App\Support\AuditLogger;
use App\Support\PartnerException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Jdy2\OpsClient\SameStaff;
use Throwable;

/**
 * 双人审核（12 §3「总控补的漏洞」最后一条）：发起人提交 → 另一位平台管理员审核通过后执行。发起人 = 审核人 → DUAL_REVIEW_REQUIRED。
 * 执行器按 action 注册：DualReview::executor('FORCE_EXIT', fn(array $payload, object $req) => ...)。其他模块（E 的违约账单等）可复用。
 * 同一对象同一动作同时只能有一张待审单（open_key）。
 */
class DualReview
{
    /**
     * X1（R1 P1-4）：涉及钱的审核动作。审核人（和非系统发起时的发起人）必须是资金审核岗（config partner.dual_review_post）的成员，
     * 审核人不能是 billing 侧的系统操作人（否则 billing 的 operator_id = approver_id 双人校验必挂）。
     * FORCE_EXIT 只有带 reason_type=PLATFORM（年费按天退）时才算钱的动作。
     */
    // PENALTY_REVERSE：违约账单执行后退回（R2 P2-9，E 侧接入时注册执行器），预先列为资金动作
    public const MONEY_ACTIONS = ['DEPOSIT_REFUND', 'WALLET_REFUND', 'PENALTY_REVERSE'];

    /** @var array<string, callable(array, object): mixed> */
    private static array $executors = [];

    /** 当前请求的真实操作人：委托会话里网关另给 X-Real-User-Id（RequireGatewayToken 放进 real_user_id），否则就是 X-User-Id */
    public static function realUser(Request $request): int
    {
        return (int) ($request->attributes->get('real_user_id') ?: $request->attributes->get('user_id'));
    }

    public static function isMoney(string $action, array $payload): bool
    {
        return in_array($action, self::MONEY_ACTIONS, true) || ($action === 'FORCE_EXIT' && ($payload['reason_type'] ?? null) === 'PLATFORM');
    }

    /** 是否在资金审核岗；岗位没配置（空）或岗位表不存在时不限 */
    public static function inReviewPost(int $userId): bool
    {
        $post = (string) config('partner.dual_review_post', '');
        if ($post === '' || ! \Illuminate\Support\Facades\Schema::hasTable('pf_review_posts')) {
            return true;
        }
        $pid = DB::table('pf_review_posts')->where('code', $post)->value('id');

        return $pid !== null && DB::table('pf_review_post_members')->where('post_id', $pid)->where('user_id', $userId)->exists();
    }

    /**
     * Y：资金审核岗在岗情况（平台端审核单列表 / 伙伴详情顶部提示用）。
     * enforced=false 表示没配岗位（不校验）；enough = 在岗人数 ≥ 2（人工发起的资金动作要发起人、复核人两人都在岗）。
     * @return array{post:string, enforced:bool, exists:bool, members:int, enough:bool, message:?string}
     */
    public static function postStatus(): array
    {
        $post = (string) config('partner.dual_review_post', '');
        if ($post === '' || ! \Illuminate\Support\Facades\Schema::hasTable('pf_review_posts')) {
            return ['post' => $post, 'enforced' => false, 'exists' => false, 'members' => 0, 'enough' => true, 'message' => null];
        }
        $pid = DB::table('pf_review_posts')->where('code', $post)->value('id');
        $n = $pid === null ? 0 : (int) DB::table('pf_review_post_members')->where('post_id', $pid)->distinct()->count('user_id');

        return ['post' => $post, 'enforced' => true, 'exists' => $pid !== null, 'members' => $n, 'enough' => $n >= 2,
            'message' => $n >= 2 ? null : self::understaffedText($post, $n, $pid !== null)];
    }

    private static function understaffedText(string $post, int $n, bool $exists): string
    {
        return ($exists ? '资金审核岗「'.$post.'」目前只有 '.$n.' 人' : '资金审核岗「'.$post.'」还没有建立')
            .'。退保证金、钱包退回、平台原因退出、违约账单撤销退回等资金操作需要发起人和复核人两人都在岗，'
            .'请先在「伙伴流程 → 审核岗」里给「'.$post.'」至少配 2 位平台管理员，否则这些操作会一律被拒。';
    }

    /**
     * 岗位人数不够时直接说清楚：资金动作一律要 2 人在岗——人工发起的是发起人 + 复核人；
     * 系统发起的（XB2，RB2 P1-4）是两位不同的审核人先后批准。$requester 保留参数，调用方不用改。
     */
    public static function assertPostStaffed(int $requester): void
    {
        $st = self::postStatus();
        if (! $st['enforced']) {
            return;
        }
        $need = 2;
        if ($st['members'] < $need) {
            throw new PartnerException('REVIEW_POST_UNDERSTAFFED', self::understaffedText($st['post'], $st['members'], $st['exists']), 409, ['post' => $st['post'], 'members' => $st['members'], 'required' => $need]);
        }
    }

    /** S13-2：认不认得出是同一个人。false 不代表是两个人：只能用在驳回、撤回和「是不是我的单子」，放行审核用 assertTwoPeople */
    public static function samePerson(int $a, int $b): bool
    {
        return ($a > 0 && $a === $b) || (class_exists(\Jdy2\OpsClient\SameStaff::class) && \Jdy2\OpsClient\SameStaff::same($a, $b));
    }

    /**
     * RT1：两个人能不能构成双审。同一位员工、任何一方查不到员工身份、员工对照表读不到或过期，一律拒绝，不退回按账号比。
     * $outside = true：发起人本来就不是平台员工（系统自动发起、处罚由系统作出），只查审核人。
     */
    public static function assertTwoPeople(int $requester, int $reviewer, bool $outside = false): void
    {
        if ($reviewer <= 0 || self::samePerson($requester, $reviewer)) {
            throw PartnerException::dualReviewRequired();
        }
        self::refuse(class_exists(SameStaff::class) ? SameStaff::pair($requester, $reviewer, $outside) : 'STAFF_MAP_UNAVAILABLE', false);
    }

    /** 发起双审单的人（$requesting）或第一位审核人必须登记为平台员工：发起时就拦，免得单子建出来没人能批 */
    public static function assertStaff(int $user, bool $requesting = true): void
    {
        self::refuse(class_exists(SameStaff::class) ? SameStaff::problem($user) : 'STAFF_MAP_UNAVAILABLE', $requesting);
    }

    private static function refuse(?string $problem, bool $requesting): void
    {
        if ($problem !== null) {
            throw new PartnerException($problem, class_exists(SameStaff::class) ? SameStaff::message($problem, $requesting) : '员工登记组件没有装好，暂时不能审核，请联系运维', 409);
        }
    }

    /** 驳回用：只挡「自己驳自己的」。不要求登记——查不到身份的旧单子靠驳回收尾 */
    public static function assertNotSelf(int $requester, int $reviewer): void
    {
        if ($reviewer <= 0 || self::samePerson($requester, $reviewer)) {
            throw PartnerException::dualReviewRequired();
        }
    }

    /**
     * 两人校验（X1）：两人都要 > 0、不同；钱的动作两人（系统发起时只查审核人）都要在资金审核岗。E 的违约账单等其他双人入口也请调这个。
     */
    public static function assertReviewers(int $requester, int $reviewer, bool $money): void
    {
        self::assertTwoPeople($requester, $reviewer, $requester === 0); // 0 = 系统自动发起
        if (! $money) {
            return;
        }
        self::assertPostStaffed($requester);
        if (self::samePerson((int) config('partner.system_operator_id', 1), $reviewer)) { // S13-2：按员工判，和 billing 侧口径一致
            throw new PartnerException('DUAL_REVIEW_REQUIRED', '系统操作账号不能复核资金操作（billing 侧发起人就是它），请换一位平台管理员', 409);
        }
        if (! self::inReviewPost($reviewer) || ($requester > 0 && ! self::inReviewPost($requester))) {
            throw new PartnerException('REVIEWER_NOT_IN_POST', '资金类操作的发起人和复核人都必须在「'.config('partner.dual_review_post').'」审核岗', 403);
        }
    }

    public function __construct(private readonly AuditLogger $audit) {}

    /** 审核单对外形状（J 前端：所有双人操作返回 {review:{...}}，/admin/reviews 列表同形） */
    public static function shape(int|object $req): ?array
    {
        $r = is_object($req) ? $req : DB::table('pt_admin_requests')->where('id', $req)->first();
        if ($r === null) {
            return null;
        }

        return [
            'id' => (int) $r->id, 'action' => (string) $r->action, 'target_type' => (string) $r->target_type, 'target_id' => (string) $r->target_id,
            'status' => (string) $r->status, 'reason' => $r->reason, 'requested_by' => (int) $r->requested_by, 'reviewed_by' => $r->reviewed_by !== null ? (int) $r->reviewed_by : null,
            // XB2：系统发起的资金单的第一位审核人（还差第二位时 status 仍是 PENDING）
            'first_reviewed_by' => isset($r->first_reviewed_by) ? (int) $r->first_reviewed_by : null,
            'payload' => json_decode((string) $r->payload, true) ?: [], 'result' => $r->result !== null ? json_decode((string) $r->result, true) : null,
            'review_note' => $r->review_note, 'created_at' => $r->created_at, 'reviewed_at' => $r->reviewed_at,
        ];
    }

    /**
     * 系统发起的审核单（requested_by = 0）。非资金动作任何平台管理员都可审批；
     * 资金动作（MONEY_ACTIONS）要两位不同的资金审核岗成员先后批准（XB2，RB2 P1-4，见 approve()）。
     * Y：$requestedBy > 0 时记为该平台人员发起（例如申诉裁定人触发的 PENALTY_REVERSE），审核时仍要求另一人复核。
     */
    public static function system(string $action, string $targetType, string $targetId, array $payload, string $reason, int $requestedBy = 0): int
    {
        $open = DB::table('pt_admin_requests')->where('action', $action)->where('target_type', $targetType)->where('target_id', $targetId)->whereNotNull('open_key')->value('id');
        if ($open !== null) {
            return (int) $open;
        }

        return (int) DB::table('pt_admin_requests')->insertGetId([
            'action' => $action, 'target_type' => $targetType, 'target_id' => $targetId, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'reason' => mb_substr($reason, 0, 500), 'requested_by' => max(0, $requestedBy), 'status' => 'PENDING', 'open_key' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public static function executor(string $action, callable $fn): void
    {
        self::$executors[$action] = $fn;
    }

    public function request(Request $request, string $action, string $targetType, string $targetId, array $payload, string $reason): int
    {
        if (! isset(self::$executors[$action])) {
            throw PartnerException::validation(['action' => ['不支持的审核动作：'.$action]]);
        }
        if (trim($reason) === '') {
            throw PartnerException::validation(['reason' => ['必须填写原因']]);
        }
        if ($request->attributes->get('delegate_id')) {
            throw PartnerException::platformOnly(); // 委托身份不能发起平台双人操作
        }
        $requester = self::realUser($request);
        self::assertStaff($requester);
        if (self::isMoney($action, $payload) && ! self::inReviewPost($requester)) {
            throw new PartnerException('REVIEWER_NOT_IN_POST', '资金类操作的发起人必须在「'.config('partner.dual_review_post').'」审核岗', 403);
        }
        if (self::isMoney($action, $payload)) {
            self::assertPostStaffed($requester); // Y：岗里不足 2 人时发起了也没人能复核，提前说清楚
        }
        try {
            $id = DB::table('pt_admin_requests')->insertGetId([
                'action' => $action, 'target_type' => $targetType, 'target_id' => $targetId, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'reason' => mb_substr($reason, 0, 500), 'requested_by' => $requester, 'status' => 'PENDING', 'open_key' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException) {
            throw PartnerException::duplicate('这个对象已有一张同类的待审单');
        }
        $this->audit->log($request, 'dual_review.request', 'admin_request', $id, null, ['action' => $action, 'target' => $targetType.':'.$targetId, 'payload' => $payload], reason: $reason);

        return $id;
    }

    public function approve(Request $request, int $id, ?string $note = null): array
    {
        $req = $this->pending($id);
        if ($request->attributes->get('delegate_id')) {
            throw PartnerException::platformOnly();
        }
        // X1（R1 P1-4）：审核人取网关给的真实操作人，不信请求体；两人不同、钱的动作都在审核岗
        $reviewer = self::realUser($request);
        $payload = json_decode((string) $req->payload, true) ?: [];
        $money = self::isMoney((string) $req->action, $payload);
        self::assertReviewers((int) $req->requested_by, $reviewer, $money);
        if ($money && (int) $req->requested_by === 0) {
            // XB2（RB2 P1-4）：系统发起的资金单没有「发起人」这个人——第一位批准只记下来（单子仍待审），
            // 第二位不同的审核人批准才执行。条件更新保证并发时只有一个人成为「第一位」
            $first = (int) ($req->first_reviewed_by ?? 0);
            if ($first === 0) {
                $n = DB::table('pt_admin_requests')->where('id', $id)->where('status', 'PENDING')->whereNull('first_reviewed_by')
                    ->update(['first_reviewed_by' => $reviewer, 'first_reviewed_at' => now(), 'updated_at' => now()]);
                if ($n === 1) {
                    $this->audit->log($request, 'dual_review.first_approve', 'admin_request', $id, ['status' => 'PENDING'], ['status' => 'PENDING', 'first_reviewed_by' => $reviewer], reason: $note);

                    return ['id' => $id, 'status' => 'PENDING', 'result' => null, 'first_reviewed_by' => $reviewer,
                        'message' => '已记录第一位审核人。系统发起的资金审核单还需要另一位资金审核岗成员复核后才执行'];
                }
                $req = $this->pending($id);
                $first = (int) ($req->first_reviewed_by ?? 0);
            }
            if (self::samePerson($first, $reviewer)) { // S13-2：同一员工换个账号也算同一人
                throw new PartnerException('DUAL_REVIEW_REQUIRED', '系统发起的资金审核单要两位不同的审核人批准：你已批过第一道，请另一位资金审核岗成员复核', 409);
            }
            self::assertTwoPeople($first, $reviewer);
            $req->first_reviewer_id = $first;
        }
        try {
            $req->reviewer_id = $reviewer;
            $result = (self::$executors[$req->action])($payload, $req);
            $status = 'EXECUTED';
        } catch (PartnerException $e) {
            throw $e; // 业务拒绝（状态不对等）：单子保持待审，提示审核人
        } catch (Throwable $e) {
            $result = ['error' => $e->getMessage()];
            $status = 'FAILED';
        }
        DB::table('pt_admin_requests')->where('id', $id)->update([
            'status' => $status, 'reviewed_by' => $reviewer, 'reviewed_at' => now(), 'review_note' => $note !== null ? mb_substr($note, 0, 500) : null,
            'result' => json_encode($result, JSON_UNESCAPED_UNICODE), 'open_key' => null, 'updated_at' => now(),
        ]);
        $this->audit->log($request, 'dual_review.approve', 'admin_request', $id, ['status' => 'PENDING'], ['status' => $status, 'result' => $result], reason: $note);

        return ['id' => $id, 'status' => $status, 'result' => $result];
    }

    public function reject(Request $request, int $id, ?string $note = null): void
    {
        $req = $this->pending($id);
        DB::table('pt_admin_requests')->where('id', $id)->update([
            'status' => 'REJECTED', 'reviewed_by' => self::realUser($request), 'reviewed_at' => now(),
            'review_note' => $note !== null ? mb_substr($note, 0, 500) : null, 'open_key' => null, 'updated_at' => now(),
        ]);
        $this->audit->log($request, 'dual_review.reject', 'admin_request', $id, ['status' => 'PENDING'], ['status' => 'REJECTED'], reason: $note);
    }

    private function pending(int $id): object
    {
        $req = DB::table('pt_admin_requests')->where('id', $id)->first();
        if ($req === null) {
            throw PartnerException::notFound('审核单不存在');
        }
        if ($req->status !== 'PENDING') {
            throw PartnerException::stateConflict((string) $req->status, ['PENDING'], '审核单已处理');
        }

        return $req;
    }
}
