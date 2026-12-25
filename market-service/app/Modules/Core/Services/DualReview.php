<?php

namespace App\Modules\Core\Services;

use App\Http\Middleware\MarketContext;
use App\Modules\Govern\Services\Actions;
use App\Modules\Govern\Services\ProductRequests;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 双人操作（契约 §7.7，照 partner-service Core\Services\DualReview）：平台管理员 A 发起 → 另一位平台管理员 B 批准时才执行。
 * 发起人 = 审核人 → 409 DUAL_REVIEW_REQUIRED。同一对象同一动作同时只能有一张待审单（open_key）。
 *
 * 执行器按 action 注册（各模块 ServiceProvider::boot）：
 *   DualReview::executor('LICENSE_GRANT', fn (array $payload, object $req) => [...结果...]);
 * $req 带 id、requested_by、reviewer_id、reason。执行器抛 MarketException = 业务拒绝，单子保持待审；其他异常记 FAILED。
 *
 * 第三个参数 ['recheck' => true]：批准时重新查发起人、批准人此刻还是不是平台的有效管理员（PlatformStaff）。
 *   发起人已离职 / 停用 / 降级 → 单子标 STALE、不执行；批准人无效 → 403；查不到 → 503，单子保持待审。
 *
 * 商品处理类动作（Govern\Actions::PRODUCT，契约 61）发起时自动补上商品编号、快照、有效期，一个商品同时只能有一张；
 * 批准 / 驳回整个交给 Govern\ProductRequests（固定重查身份、执行失败标 FAILED）。product_id 为空的旧单照旧处理。
 *
 * 结束时发 core.dual_review.closed {id, action, status, payload}；驳回另外照旧发 core.dual_review.rejected。
 */
final class DualReview
{
    /** 除发起人外要几位审核人通过（approve 一位通过就执行）；改审核流程时一起改 */
    public const REQUIRED_APPROVALS = 1;

    /** @var array<string, callable(array, object): mixed> */
    private static array $executors = [];

    /** @var array<string, array{recheck?: bool}> */
    private static array $opts = [];

    public function __construct(private readonly AuditLogger $audit) {}

    /** @param array{recheck?: bool} $opts */
    public static function executor(string $action, callable $fn, array $opts = []): void
    {
        self::$executors[$action] = $fn;
        self::$opts[$action] = $opts;
    }

    /** 直接跑执行器（ProductRequests 用；检查都在它那边做完了） */
    public static function execute(string $action, array $payload, object $req): mixed
    {
        return (self::$executors[$action] ?? throw new \RuntimeException('执行器未注册：'.$action))($payload, $req);
    }

    public static function actions(): array
    {
        return array_keys(self::$executors);
    }

    /** @param array{reason_code?: string, level?: string, internal_note?: string, evidence?: array, urgent?: bool, expires_at?: string} $extra */
    public function request(Request $r, string $action, string $targetType, string $targetId, array $payload, string $reason, array $extra = []): int
    {
        if (! isset(self::$executors[$action])) {
            throw MarketException::validation(['action' => ['不支持的审核动作：'.$action]]);
        }
        if (trim($reason) === '') {
            throw MarketException::validation(['reason' => ['必须填写原因']]);
        }
        if ($r->attributes->get('delegate_id') || ! $r->attributes->get('platform_admin')) {
            throw MarketException::platformOnly();
        }
        $requester = MarketContext::userId($r);
        if (in_array($action, Actions::PRODUCT, true) && (int) ($payload['product_id'] ?? 0) > 0) {
            return app(ProductRequests::class)->open($r, $action, $targetType, $targetId, $payload, $reason, $extra);
        }
        $cols = self::extraColumns($extra);
        try {
            $id = (int) DB::table('mkt_dual_reviews')->insertGetId($cols + [
                'action' => $action, 'target_type' => mb_substr($targetType, 0, 32), 'target_id' => mb_substr($targetId, 0, 64),
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'reason' => mb_substr($reason, 0, 500),
                'requested_by' => $requester, 'status' => 'PENDING', 'open_key' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException) {
            throw MarketException::duplicate('这个对象已有一张同类的待审单');
        }
        $this->audit->log($r, 'dual_review.request', 'dual_review', $id, null, ['action' => $action, 'target' => $targetType.':'.$targetId, 'payload' => $payload], reason: $reason);

        return $id;
    }

    public function approve(Request $r, int $id, ?string $note = null): array
    {
        $req = $this->pending($id);
        if ($req->product_id !== null) {
            return app(ProductRequests::class)->approve($r, $id, $note, true, true); // 从旧入口来：旧页面没有「我看过变化了」
        }
        if ($r->attributes->get('delegate_id') || ! $r->attributes->get('platform_admin')) {
            throw MarketException::platformOnly();
        }
        $reviewer = MarketContext::userId($r);
        if ($reviewer <= 0 || $reviewer === (int) $req->requested_by || (class_exists(\Jdy2\OpsClient\SameStaff::class) && \Jdy2\OpsClient\SameStaff::same((int) $req->requested_by, $reviewer))) { // Y1：按员工判（packages/jdy-ops-client）
            throw MarketException::dualReviewRequired();
        }
        if ($req->expires_at !== null && $req->expires_at <= Clock::ts()) {
            $this->expire($id);
            throw new MarketException('REQUEST_EXPIRED', '这张单已过期，请重新发起', 409);
        }
        if (self::$opts[$req->action]['recheck'] ?? false) {
            $staff = app(PlatformStaff::class);
            if (! $staff->active($reviewer, MarketContext::companyId($r))) {
                throw MarketException::platformOnly();
            }
            if (! $staff->active((int) $req->requested_by, MarketContext::companyId($r))) {
                self::finish($req, 'STALE', $reviewer, '发起人已不是平台的有效管理员');
                throw new MarketException('REQUEST_STALE', '发起人已不是平台的有效管理员，这张单已失效，请重新发起', 409);
            }
        }
        $payload = Clock::decode($req->payload);
        // 抢占：并发两人同时批准时只有一个能把 PENDING 改成 EXECUTING
        $won = DB::table('mkt_dual_reviews')->where('id', $id)->where('status', 'PENDING')->update(['status' => 'EXECUTING', 'reviewed_by' => $reviewer, 'updated_at' => now()]);
        if ($won !== 1) {
            throw MarketException::stateConflict('EXECUTING', ['PENDING'], '审核单正在被处理');
        }
        try {
            $req->reviewer_id = $reviewer;
            $result = self::execute($req->action, $payload, $req);
            $status = 'EXECUTED';
        } catch (MarketException $e) {
            DB::table('mkt_dual_reviews')->where('id', $id)->update(['status' => 'PENDING', 'reviewed_by' => null, 'updated_at' => now()]);
            throw $e;
        } catch (Throwable $e) {
            $result = ['error' => $e->getMessage()];
            $status = 'FAILED';
        }
        DB::table('mkt_dual_reviews')->where('id', $id)->update([
            'status' => $status, 'reviewed_by' => $reviewer, 'reviewed_at' => now(), 'review_note' => $note !== null ? mb_substr($note, 0, 500) : null,
            'result' => json_encode($result, JSON_UNESCAPED_UNICODE), 'open_key' => null, 'updated_at' => now(),
        ]);
        $this->audit->log($r, 'dual_review.approve', 'dual_review', $id, ['status' => 'PENDING'], ['status' => $status, 'result' => $result], reason: $note);
        self::closed($req, $status);

        return ['id' => $id, 'status' => $status, 'result' => $result];
    }

    public function reject(Request $r, int $id, ?string $note = null): void
    {
        $req = $this->pending($id);
        if ($req->product_id !== null) {
            app(ProductRequests::class)->reject($r, $id, $note, true);

            return;
        }
        if ($r->attributes->get('delegate_id') || ! $r->attributes->get('platform_admin')) {
            throw MarketException::platformOnly();
        }
        if (! self::finish($req, 'REJECTED', MarketContext::userId($r), $note)) { // 别人刚批准 / 刚过期：不能再说「已驳回」
            throw MarketException::stateConflict('EXECUTING', ['PENDING'], '审核单已处理');
        }
        $this->audit->log($r, 'dual_review.reject', 'dual_review', $id, ['status' => 'PENDING'], ['status' => 'REJECTED'], reason: $note);
        MarketEvents::emit('core.dual_review.rejected', ['id' => $id, 'action' => $req->action, 'payload' => Clock::decode($req->payload)], 'drr:'.$id);
    }

    /** 到期（定时任务、批准时发现过期都走这里）。只有一个进程能改成功 */
    public function expire(int $id): bool
    {
        $req = DB::table('mkt_dual_reviews')->where('id', $id)->whereNotNull('expires_at')->where('expires_at', '<=', Clock::ts())->first();

        return $req !== null && self::finish($req, 'EXPIRED', null, null);
    }

    /** 不执行就结束（驳回 / 撤回 / 过期 / 失效）。返回 false = 已被别人处理 */
    public static function finish(object $req, string $status, ?int $by, ?string $note): bool
    {
        $n = DB::table('mkt_dual_reviews')->where('id', $req->id)->where('status', 'PENDING')->update([
            'status' => $status, 'reviewed_by' => $by, 'reviewed_at' => now(), 'review_note' => $note !== null ? mb_substr($note, 0, 500) : null,
            'open_key' => null, 'guard_key' => null, 'updated_at' => now(),
        ]);
        $n === 1 && self::closed($req, $status);

        return $n === 1;
    }

    public static function closed(object $req, string $status): void
    {
        DB::afterCommit(static fn () => MarketEvents::emit('core.dual_review.closed',
            ['id' => (int) $req->id, 'action' => $req->action, 'status' => $status, 'payload' => Clock::decode($req->payload)], 'drc:'.$req->id));
    }

    /** 可选列；商品编号、快照只由 ProductRequests 写 */
    public static function extraColumns(array $x): array
    {
        $cut = static fn (string $k, int $n): ?string => isset($x[$k]) && is_scalar($x[$k]) && trim((string) $x[$k]) !== '' ? mb_substr(trim((string) $x[$k]), 0, $n) : null;

        return ['reason_code' => $cut('reason_code', 32), 'level' => $cut('level', 12), 'internal_note' => $cut('internal_note', 500),
            'evidence' => Clock::json(Actions::evidence($x['evidence'] ?? null)), 'urgent' => empty($x['urgent']) ? 0 : 1, 'expires_at' => $cut('expires_at', 19)];
    }

    public static function shape(object $r): array
    {
        return [
            'id' => (int) $r->id, 'action' => $r->action, 'target_type' => $r->target_type, 'target_id' => $r->target_id, 'status' => $r->status,
            'reason' => $r->reason, 'requested_by' => (int) $r->requested_by, 'reviewed_by' => $r->reviewed_by !== null ? (int) $r->reviewed_by : null,
            'payload' => Clock::decode($r->payload), 'result' => $r->result !== null ? Clock::decode($r->result) : null,
            'review_note' => $r->review_note, 'created_at' => $r->created_at, 'reviewed_at' => $r->reviewed_at,
            'reason_code' => $r->reason_code ?? null, 'expires_at' => $r->expires_at ?? null, 'evidence' => Clock::decode($r->evidence ?? null), 'internal_note' => $r->internal_note ?? null,
        ];
    }

    private function pending(int $id): object
    {
        $req = DB::table('mkt_dual_reviews')->where('id', $id)->first();
        if ($req === null) {
            throw MarketException::notFound('审核单不存在');
        }
        if ($req->status !== 'PENDING') {
            throw MarketException::stateConflict((string) $req->status, ['PENDING'], '审核单已处理');
        }

        return $req;
    }
}
