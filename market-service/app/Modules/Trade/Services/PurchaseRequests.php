<?php

namespace App\Modules\Trade\Services;

use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Sequence;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 采购申请（M1 §3.1，10 D8）：没有财务权限的成员申请 → 财务（超管 / 财务管理员）处理：驳回，或「去下单」（确认订单时带 purchase_request_id，
 * Orders::persist 把申请标 ORDERED；订单关闭会回到 APPROVED）。7 天未处理自动失效。
 */
final class PurchaseRequests
{
    public function __construct(private readonly Sequence $seq, private readonly Notifier $notifier, private readonly Checkout $checkout) {}

    public function create(int $companyId, int $userId, array $items, ?string $purpose): array
    {
        // 只校验可售（价格以财务下单时服务端重算为准）
        $this->checkout->expand($companyId, $items);
        $id = (int) DB::table('mkt_purchase_requests')->insertGetId([
            'pr_no' => $this->seq->next('PR'), 'company_id' => $companyId, 'user_id' => $userId,
            'items' => json_encode(array_map(fn ($i) => array_intersect_key($i, array_flip(['sku_id', 'qty', 'bundle_options'])), $items)),
            'purpose' => $purpose, 'status' => 'PENDING', 'expires_at' => Clock::now()->addDays((int) config('market.trade.purchase_request_days', 7))->format('Y-m-d H:i:s'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $pr = DB::table('mkt_purchase_requests')->where('id', $id)->first();
        $this->notifier->notify('market.purchase_request', [['company_id' => $companyId, 'role' => 'SUPER_ADMIN'], ['company_id' => $companyId, 'role' => 'FINANCE']],
            ['title' => '有新的应用采购申请', 'content' => '申请单 '.$pr->pr_no, 'link' => '/app-market/purchase-requests?no='.$pr->pr_no, 'ref' => 'pr:'.$pr->pr_no]);
        $this->notifier->todo('market.purchase_request', $companyId, null, '采购申请 '.$pr->pr_no.' 待处理', '/app-market/purchase-requests?no='.$pr->pr_no, 'pr:'.$pr->pr_no);

        return self::shape($pr);
    }

    public function reject(object $pr, int $userId, string $note): array
    {
        return $this->move($pr, ['PENDING', 'APPROVED'], 'REJECTED', $userId, $note);
    }

    public function cancel(object $pr, int $userId): array
    {
        if ((int) $pr->user_id !== $userId) {
            throw MarketException::staffForbidden('只能撤销自己的申请');
        }

        return $this->move($pr, ['PENDING', 'APPROVED'], 'CANCELLED', $userId, '申请人撤销');
    }

    public function expire(): int
    {
        $n = 0;
        foreach (DB::table('mkt_purchase_requests')->whereIn('status', ['PENDING', 'APPROVED'])->where('expires_at', '<=', Clock::ts())->limit(500)->get() as $pr) {
            try {
                $this->move($pr, ['PENDING', 'APPROVED'], 'EXPIRED', 0, '7 天未处理自动失效');
                $this->notifier->notify('market.purchase_request.expired', [['company_id' => (int) $pr->company_id, 'user_id' => (int) $pr->user_id]],
                    ['title' => '采购申请已失效', 'content' => '申请单 '.$pr->pr_no.' 7 天未处理，已自动失效', 'link' => '/app-market/purchase-requests', 'ref' => 'prx:'.$pr->pr_no]);
                $n++;
            } catch (MarketException) {
            }
        }

        return $n;
    }

    private function move(object $pr, array $from, string $to, int $userId, string $note): array
    {
        $won = DB::table('mkt_purchase_requests')->where('id', $pr->id)->whereIn('status', $from)
            ->update(['status' => $to, 'handler_user_id' => $userId ?: null, 'handle_note' => mb_substr($note, 0, 255), 'updated_at' => now()]);
        if ($won !== 1) {
            throw MarketException::stateConflict((string) $pr->status, $from, '申请单当前状态不允许这个操作');
        }
        $this->notifier->resolveTodo('pr:'.$pr->pr_no);
        if ($to === 'REJECTED') {
            $this->notifier->notify('market.purchase_request.rejected', [['company_id' => (int) $pr->company_id, 'user_id' => (int) $pr->user_id]],
                ['title' => '采购申请被驳回', 'content' => $note, 'link' => '/app-market/purchase-requests?no='.$pr->pr_no, 'ref' => 'prr:'.$pr->pr_no]);
        }

        return self::shape(DB::table('mkt_purchase_requests')->where('id', $pr->id)->first());
    }

    public static function shape(object $p): array
    {
        return ['id' => (int) $p->id, 'pr_no' => $p->pr_no, 'user_id' => (int) $p->user_id, 'items' => Clock::decode($p->items), 'purpose' => $p->purpose, 'status' => $p->status,
            'handler_user_id' => $p->handler_user_id ? (int) $p->handler_user_id : null, 'handle_note' => $p->handle_note, 'order_no' => $p->order_no,
            'expires_at' => $p->expires_at, 'created_at' => $p->created_at];
    }
}
