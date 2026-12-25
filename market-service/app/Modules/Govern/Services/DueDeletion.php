<?php

namespace App\Modules\Govern\Services;

use App\Http\Middleware\MarketContext;
use App\Modules\Core\Services\PlatformStaff;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 普通强制删除到 7 天以后的那一步（契约 61 §9 第 3 项）。做的事只有写 deleted_at，随时能找回。
 * 定时任务默认只列清单；人可以在「待我处理」里点「执行删除」，不能是原单发起人。
 */
final class DueDeletion
{
    public function __construct(private readonly ProductDeletion $deletion, private readonly GovernNotifier $notify, private readonly AuditLogger $audit, private readonly PlatformStaff $staff) {}

    /** @return list<object> 到期、还没删的（含有申诉挡着的） */
    public function due(): array
    {
        return DB::table('mkt_product_holds as h')->join('mkt_products as p', 'p.id', '=', 'h.product_id')->where('h.kind', 'DELETE')->where('h.status', 'ACTIVE')
            ->where('h.delete_due_at', '<=', Clock::ts())->whereNull('p.deleted_at')->orderBy('h.delete_due_at')->get(['h.*', 'p.title'])->all();
    }

    /** 人工执行 */
    public function byHand(Request $r, int $reviewId): array
    {
        $me = MarketContext::userId($r);
        if ($me <= 0 || $r->attributes->get('delegate_id') || ! $r->attributes->get('platform_admin')) {
            throw MarketException::platformOnly();
        }
        $rv = DB::table('mkt_dual_reviews')->where('id', $reviewId)->where('action', Actions::FORCE_DELETE)->first() ?? throw MarketException::notFound('处理单不存在');
        if (ProductRequests::same((int) $rv->requested_by, $me)) {
            throw new MarketException('DUAL_REVIEW_REQUIRED', '您是这张单的发起人，请另一位同事执行', 409);
        }
        if (! $this->staff->active($me, MarketContext::companyId($r))) {
            throw MarketException::platformOnly();
        }
        $h = DB::table('mkt_product_holds')->where('review_id', $reviewId)->where('kind', 'DELETE')->first() ?? throw MarketException::stateConflict((string) $rv->status, [], '这张单没有等待删除的商品');
        $out = $this->run($h, $me);
        $out['already'] || $this->audit->log($r, 'govern.product.delete_due', 'product', (int) $h->product_id, null, ['deleted' => true, 'review_id' => $reviewId], reason: (string) $h->reason);

        return $out;
    }

    /** 锁商品 → 锁限制 → 重新核对：原单确实批准过、限制还在、到期了、没有待处理的申诉。重复执行返回 already */
    public function run(object $hold, ?int $by): array
    {
        return DB::transaction(function () use ($hold, $by) {
            $pid = (int) $hold->product_id;
            $p = ProductDeletion::lock($pid);
            $h = DB::table('mkt_product_holds')->where('id', $hold->id)->lockForUpdate()->first();
            if ($h->status === 'DONE') {
                return ['product_id' => $pid, 'deleted' => true, 'already' => true];
            }
            if ($why = $this->blocked($h)) {
                throw MarketException::stateConflict((string) $h->status, [], $why);
            }
            $was = $p->deleted_at !== null;
            $this->deletion->perform($p, (string) $h->reason, $by, (int) $h->review_id);
            DB::table('mkt_product_holds')->where('id', $h->id)->update(['status' => 'DONE', 'open_key' => null, 'updated_at' => now()]);
            $was || $this->notify->owner($p, 'govern.product.deleted', '您的商品「'.$p->title.'」已被平台删除', '申诉时间已过。已有的订单、售后和服务责任照旧。', 'gdel:'.$h->review_id);

            return ['product_id' => $pid, 'deleted' => true, 'already' => false];
        }, 3);
    }

    /** 列表和按钮用 */
    public function state(object $h, object $p, int $me): array
    {
        $why = $p->deleted_at !== null || $h->status === 'DONE' ? '已经删除' : $this->blocked($h);
        if ($why === null && ProductRequests::same((int) DB::table('mkt_dual_reviews')->where('id', $h->review_id)->value('requested_by'), $me)) {
            $why = '您是发起人，请另一位同事执行';
        }

        return ['delete_due_at' => $h->delete_due_at, 'hold_status' => $h->status, 'can_execute' => $why === null, 'why_not' => $why];
    }

    private function blocked(object $h): ?string
    {
        return match (true) {
            $h->status !== 'ACTIVE' => '平台限制已经解除，不能再删',
            $h->delete_due_at === null || $h->delete_due_at > Clock::ts() => '还没到删除时间',
            DB::table('mkt_dual_reviews')->where('id', $h->review_id)->value('status') !== 'EXECUTED' => '原来的审批单没有批准',
            DB::table('mkt_product_appeals')->where('hold_id', $h->id)->where('status', 'OPEN')->exists() => '伙伴的申诉还没处理',
            default => null,
        };
    }
}
