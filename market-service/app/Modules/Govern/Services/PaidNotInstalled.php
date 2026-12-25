<?php

namespace App\Modules\Govern\Services;

use App\Modules\License\Services\Stranded;
use App\Modules\Trade\Services\OrderLines;
use App\Support\Text;
use Illuminate\Support\Facades\DB;

/**
 * 处理商品时，付了钱还没装的客户（契约 61 §6.5）。数人数、处理后通知申请售后都用 License 的 Stranded，这里只管：
 * 这张处理单会让几家装不了、要不要写安排、普通强制删除批准时先提醒一次。
 */
final class PaidNotInstalled
{
    public function __construct(private readonly GovernNotifier $notify) {}

    /** 批准以后会装不了的客户；这个动作不影响安装的返回 null。@return ?array{companies:int, lines:int, pay_cents:int, need_plan:bool} */
    public function forAction(string $action, object $p, array $payload): ?array
    {
        if (! in_array($action, [Actions::FORCE_DELETE, Actions::RECALL], true)) {
            return null;
        }
        $vid = $action === Actions::RECALL ? (int) ($payload['version_id'] ?? 0) : null;
        if ($vid !== null && $this->otherVersion($p, $vid, ! empty($payload['stop_sale']))) {
            return ['companies' => 0, 'lines' => 0, 'pay_cents' => 0, 'need_plan' => false];
        }

        return $this->count((int) $p->id, $vid);
    }

    public function count(int $productId, ?int $versionId = null): array
    {
        $c = class_exists(Stranded::class) ? app(Stranded::class)->count($productId, $versionId) : ['companies' => 0, 'lines' => 0, 'pay_cents' => 0];

        return $c + ['need_plan' => $c['companies'] > 0];
    }

    /** 商品真正删除以后。每个订单行只发一次；发不出去只记错误，不影响已经完成的删除 */
    public function tell(int $productId, string $publicReason): void
    {
        try {
            class_exists(Stranded::class) && app(Stranded::class)->tell($productId, $publicReason);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** 普通强制删除刚批准：先提醒还没装的买家，过了这天就装不了了。@return int 几个订单行 */
    public function warn(object $p, object $rv, string $due): int
    {
        $lines = DB::table('mkt_order_lines as l')->join('mkt_orders as o', 'o.id', '=', 'l.order_id')->where('l.product_id', $p->id)->where('l.fulfill_type', 'INSTALL')
            ->whereIn('l.status', OrderLines::NOT_INSTALLED)->whereNull('l.installed_at')->whereColumn('l.pay_cents', '>', 'l.refunded_cents')->orderBy('l.id')
            ->get(['l.id', 'l.company_id', 'l.order_no', 'l.title', 'o.user_id']);
        $day = Disposals::day($due);
        foreach ($lines as $l) {
            $this->notify->buyer('govern.product.delete_notice', (int) $l->company_id, (int) $l->user_id, '「'.$l->title.'」'.$day.' 后不能再安装，请尽快安装',
                '原因：'.Text::rtrim(self::publicReason($rv), '。').'。您已付款、还没有安装。请在 '.$day.' 前安装。到时还没装的，会再通知您怎么处理。', 'gdw:'.$rv->id.':'.$l->id, '/app-market/orders?no='.$l->order_no);
        }

        return $lines->count();
    }

    /** 给客户看的原因：发起时另写的公开说明，没写就用原因分类。写给伙伴的说明不发给客户 */
    public static function publicReason(object $rv): string
    {
        $pub = trim((string) (\App\Support\Clock::decode($rv->payload)['public_reason'] ?? ''));
        $code = (string) ($rv->reason_code ?? 'OTHER');

        return $pub !== '' ? $pub : ($code === 'OTHER' || ! isset(Actions::REASONS[$code]) ? '平台已停止提供这个应用' : Actions::REASONS[$code]);
    }

    /** 召回以后还有别的版本可装 */
    private function otherVersion(object $p, int $versionId, bool $stop): bool
    {
        return (int) $p->current_version_id === $versionId ? ! $stop && ProductRequests::replacement($p, $versionId) !== null : $p->current_version_id !== null;
    }
}
