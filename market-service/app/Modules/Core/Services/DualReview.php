<?php

namespace App\Modules\Core\Services;

use App\Http\Middleware\MarketContext;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\MarketException;
use App\Support\StaffReview;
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
 */
final class DualReview
{
    /** 除发起人外要几位审核人通过（approve 一位通过就执行）；改审核流程时一起改 */
    public const REQUIRED_APPROVALS = 1;

    /** @var array<string, callable(array, object): mixed> */
    private static array $executors = [];

    public function __construct(private readonly AuditLogger $audit) {}

    public static function executor(string $action, callable $fn): void
    {
        self::$executors[$action] = $fn;
    }

    public static function actions(): array
    {
        return array_keys(self::$executors);
    }

    public function request(Request $r, string $action, string $targetType, string $targetId, array $payload, string $reason): int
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
        StaffReview::assertRequester($requester);
        try {
            $id = (int) DB::table('mkt_dual_reviews')->insertGetId([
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
        if ($r->attributes->get('delegate_id') || ! $r->attributes->get('platform_admin')) {
            throw MarketException::platformOnly();
        }
        $reviewer = MarketContext::userId($r);
        StaffReview::assertPair((int) $req->requested_by, $reviewer);
        $payload = Clock::decode($req->payload);
        // 抢占：并发两人同时批准时只有一个能把 PENDING 改成 EXECUTING
        $won = DB::table('mkt_dual_reviews')->where('id', $id)->where('status', 'PENDING')->update(['status' => 'EXECUTING', 'reviewed_by' => $reviewer, 'updated_at' => now()]);
        if ($won !== 1) {
            throw MarketException::stateConflict('EXECUTING', ['PENDING'], '审核单正在被处理');
        }
        try {
            $req->reviewer_id = $reviewer;
            $result = (self::$executors[$req->action] ?? throw new \RuntimeException('执行器未注册：'.$req->action))($payload, $req);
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

        return ['id' => $id, 'status' => $status, 'result' => $result];
    }

    public function reject(Request $r, int $id, ?string $note = null): void
    {
        $req = $this->pending($id);
        if ($r->attributes->get('delegate_id') || ! $r->attributes->get('platform_admin')) {
            throw MarketException::platformOnly();
        }
        DB::table('mkt_dual_reviews')->where('id', $id)->where('status', 'PENDING')->update([
            'status' => 'REJECTED', 'reviewed_by' => MarketContext::userId($r), 'reviewed_at' => now(),
            'review_note' => $note !== null ? mb_substr($note, 0, 500) : null, 'open_key' => null, 'updated_at' => now(),
        ]);
        $this->audit->log($r, 'dual_review.reject', 'dual_review', $id, ['status' => 'PENDING'], ['status' => 'REJECTED'], reason: $note);
        MarketEvents::emit('core.dual_review.rejected', ['id' => $id, 'action' => $req->action, 'payload' => Clock::decode($req->payload)], 'drr:'.$id);
    }

    public static function shape(object $r): array
    {
        return [
            'id' => (int) $r->id, 'action' => $r->action, 'target_type' => $r->target_type, 'target_id' => $r->target_id, 'status' => $r->status,
            'reason' => $r->reason, 'requested_by' => (int) $r->requested_by, 'reviewed_by' => $r->reviewed_by !== null ? (int) $r->reviewed_by : null,
            'payload' => Clock::decode($r->payload), 'result' => $r->result !== null ? Clock::decode($r->result) : null,
            'review_note' => $r->review_note, 'created_at' => $r->created_at, 'reviewed_at' => $r->reviewed_at,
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
