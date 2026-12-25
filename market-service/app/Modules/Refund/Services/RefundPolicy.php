<?php

namespace App\Modules\Refund\Services;

use App\Modules\AfterSale\Services\AfterSales;
use App\Modules\SiteItems\Support\SiteTypes;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/** 订单每一行现在能不能申请退款、为什么、下一步（契约 69 §7）。只用来显示；真正能不能退以提交时的核对为准 */
final class RefundPolicy
{
    public function forOrder(object $order): array
    {
        $lines = DB::table('mkt_order_lines')->where('order_id', $order->id)->orderBy('line_no')->get();
        $busy = [];
        foreach (DB::table('mka_after_sales')->where('order_no', $order->order_no)->whereIn('status', AfterSales::OPEN)->get() as $a) {
            foreach (Clock::decode($a->line_nos) as $no) {
                $busy[(int) $no] = ['as_no' => $a->as_no, 'kind' => $a->kind];
            }
        }
        foreach (DB::table('mkt_refunds')->where('order_no', $order->order_no)->whereIn('status', ['PENDING', 'SUBMITTED', 'PROCESSING'])->get() as $r) {
            foreach (Clock::decode($r->lines) as $p) {
                $busy[(int) $p['line_no']] ??= ['as_no' => null, 'kind' => $r->category];
            }
        }

        return ['order_no' => $order->order_no, 'paid_at' => $order->paid_at, 'old_rules' => RefundSwitches::isOld($order->paid_at), 'consent' => RefundTerms::of((string) $order->order_no),
            'lines' => $lines->map(fn ($l) => $this->line($order, $l, $busy[(int) $l->line_no] ?? null, $lines))->all()];
    }

    private function line(object $order, object $l, ?array $busy, iterable $all): array
    {
        $first = FirstInstalls::at($l->license_id !== null ? (int) $l->license_id : null);
        $left = (int) $l->pay_cents - (int) $l->refunded_cents;
        $out = static fn (?string $kind, string $code, string $text, ?string $next = null, array $kinds = []) => ['line_no' => (int) $l->line_no, 'title' => $l->title, 'status' => $l->status, 'can_refund' => $kind !== null, 'kind' => $kind,
            'kinds' => $kinds ?: ($kind !== null ? [$kind] : []), // 都能选的类型；kind 是默认选的那个
            'refundable_cents' => $kind !== null ? $left : 0, 'code' => $code, 'text' => $text, 'next' => $next, 'first_installed_at' => $first->installed_at ?? null, 'can_repair' => in_array($l->fulfill_type, ['INSTALL', 'SITE_ITEM', 'ENTITLE'], true) && $order->paid_at !== null];
        if (in_array($l->status, ['REFUNDED', 'CLOSED', 'OWNED'], true)) {
            return $out(null, 'ENDED', $l->status === 'REFUNDED' ? '已退款' : '没有可退的钱');
        }
        if ($busy !== null) {
            return $busy['kind'] === 'REPAIR' ? $out(null, 'REPAIRING', '正在报修', 'repair') : $out(null, 'REFUNDING', '正在退款。钱退到企业余额，需要平台审核', 'wait');
        }
        if ($order->paid_at === null || $left <= 0) {
            return $out(null, 'FREE', '没有可退的钱');
        }
        if ($l->fulfill_type === 'SERVICE') {
            return $out(null, 'SERVICE', '没开工可以在服务工单里取消，全额退回企业余额；开工后请联系平台客服', 'work_order');
        }
        if ($first === null && in_array($l->status, ['PENDING', 'TO_INSTALL', 'BLOCKED'], true)
            && ($why = app(Unavailable::class)->why($l, $all, static fn ($x) => $x->installed_at === null && FirstInstalls::at((int) $x->license_id) === null)) !== null) {
            return $out('UNAVAILABLE', 'UNAVAILABLE', $why['text'].'。您还没有装成功，可以申请全额退款，平台审核后退到企业余额');
        }
        if ($first === null && in_array($l->status, ['INSTALL_FAILED', 'BLOCKED'], true)) {
            return $out('INSTALL_FAILED', 'INSTALL_FAILED', '没有装成功，可以申请全额退款，钱退到企业余额');
        }
        if ($l->status === 'INSTALLING') {
            return $out(null, 'INSTALLING', '正在安装，等有了结果再看', 'wait');
        }
        $kinds = array_values(array_filter($this->older($l, $first), static fn ($k) => RefundSwitches::allowed(RefundSwitches::KINDS[$k], $order->paid_at)));
        if ($kinds !== []) {
            return $out($kinds[0], 'OPEN', '可以申请，能不能退以提交时的核对为准', null, $kinds);
        }

        return $first === null && $l->fulfill_type === 'INSTALL' ? $out(null, 'NOT_INSTALLED', '还没安装的应用，付款 7 天内可以联系平台客服处理', 'support')
            : $out(null, 'INSTALLED', '已经安装成功过，按购买时的约定不支持退款。遇到问题请报修，或联系平台客服', 'repair');
    }

    /** 旧规则里的几种（开关打开，或规则生效前付款的订单才用得上），排在前面的默认选中 */
    private function older(object $l, ?object $first): array
    {
        if ($first === null && $l->fulfill_type === 'INSTALL') {
            return $l->bundle_group ? ['UNUSED_REFUND', 'BUNDLE_PARTIAL'] : ['UNUSED_REFUND'];
        }
        $mode = $l->license_id ? (string) DB::table('lic_licenses')->where('id', $l->license_id)->value('mode') : '';

        return array_values(array_filter([$l->fulfill_type === SiteTypes::FULFILL ? 'UNUSED_REFUND' : null, 'QUALITY', $mode === 'MANAGED' ? 'MANAGED_NO_REASON' : null, (int) $l->period_months >= 12 && $l->license_id ? 'SUB_CANCEL' : null]));
    }
}
