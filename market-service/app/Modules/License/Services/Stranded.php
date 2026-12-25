<?php

namespace App\Modules\License\Services;

use App\Modules\Catalog\Services\InstallGate;
use App\Modules\Core\Services\Notifier;
use App\Modules\Trade\Services\OrderLines;
use App\Support\Text;
use Illuminate\Support\Facades\DB;

/**
 * 付了钱还没装上的客户（契约 61 §6.5）：商品被强制删除、停止安装，或版本召回后没有别的版本可装，他们就装不了了。
 * 处理前用 count() 告诉平台有几家；处理后用 tell() 通知他们：退款规则认这种情况时写去哪里申请，还不认时写联系客服（canRefund）。能不能装只问 InstallGate::blocked()，退款那边也用它。
 */
final class Stranded
{
    public function __construct(private readonly Notifier $notifier) {}

    /** 只看某个版本时传 $versionId（召回）。@return array{companies:int, lines:int, pay_cents:int} */
    public function count(int $productId, ?int $versionId = null): array
    {
        $r = $this->lines($productId, true)->when($versionId !== null, fn ($q) => $q->where('l.version_id', $versionId))
            ->selectRaw('count(distinct l.company_id) as c, count(*) as n, coalesce(sum(l.pay_cents - l.refunded_cents), 0) as m')->first();

        return ['companies' => (int) $r->c, 'lines' => (int) $r->n, 'pay_cents' => (int) $r->m];
    }

    /** 现在确实装不了的，每个订单行只通知一次。正在装的不发：装不上时会有「没有装成功」的通知。@return int 通知了几行 */
    public function tell(int $productId, string $publicReason): int
    {
        $n = 0;
        $can = self::canRefund();
        foreach ($this->lines($productId, false)->orderBy('l.id')->get(['l.*', 'o.user_id as buyer_id']) as $l) {
            $ref = 'stranded:'.$l->id;
            if (! InstallGate::blocked($l) || DB::table('mkt_notifications')->where('event', 'market.install.unavailable')->where('ref', $ref)->exists()) {
                continue;
            }
            $this->notifier->notify('market.install.unavailable', [['company_id' => (int) $l->company_id, 'user_id' => (int) $l->buyer_id]], ['title' => '「'.$l->title.'」不能再安装'.($can ? '，可以申请退款' : ''),
                'content' => '原因：'.Text::rtrim($publicReason, '。').'。您已付款、还没有安装，现在装不了了。'.($can ? '请打开订单 '.$l->order_no.'，点「申请售后」申请退款。' : '请联系平台客服处理，订单号 '.$l->order_no.'。'), 'link' => '/app-market/orders?no='.$l->order_no, 'ref' => $ref]);
            $n++;
        }

        return $n;
    }

    /** 退款规则现在认不认「平台让客户装不了」：由退款程序自己回答，它还没上或没开时是 false，不用人记着改文字 */
    public static function canRefund(): bool
    {
        return method_exists(InstallProof::class, 'refundsBlocked') && InstallProof::refundsBlocked();
    }

    private function lines(int $productId, bool $running)
    {
        return DB::table('mkt_order_lines as l')->join('mkt_orders as o', 'o.id', '=', 'l.order_id')->where('l.product_id', $productId)->where('l.fulfill_type', 'INSTALL')
            ->whereIn('l.status', [...OrderLines::NOT_INSTALLED, ...($running ? ['INSTALLING'] : [])])->whereNull('l.installed_at')->whereColumn('l.pay_cents', '>', 'l.refunded_cents');
    }
}
