<?php

namespace App\Modules\Refund\Services;

use App\Modules\Catalog\Services\InstallGate;
use Illuminate\Support\Facades\DB;

/**
 * 付了钱还没装、商品却装不了了（契约 69 §1）：商品被删除、平台停止安装、购买的版本被召回且没有别的可装。
 * 能不能装只问 InstallGate::blocked，和安装入口、客户通知同一个标准；商品恢复可装，这里马上就不成立。
 * 只看商品，不看有没有装过；装没装过由 InstallProof 核对。
 */
final class Unavailable
{
    /** 这一行自己的商品现在为什么装不了；还能装、或不是平台原因 → null。@return array{code: string, text: string}|null */
    public function own(object $line): ?array
    {
        if (! RefundPrep::ownsWholeLicense($line) || ! InstallGate::blocked($line)) {
            return null;
        }
        if (! InstallGate::stopped((int) $line->product_id)) {
            return ['code' => 'RECALLED', 'text' => '购买的版本已召回，也没有别的版本可以安装'];
        }

        return ! empty(DB::table('mkt_products')->where('id', (int) $line->product_id)->first()?->deleted_at)
            ? ['code' => 'DELETED', 'text' => '商品已被下架删除，不能再安装'] : ['code' => 'STOPPED', 'text' => '商品已被平台停止安装'];
    }

    /**
     * 申请以后商品又恢复可装了没有（只看商品，已经在退的行也能问）。
     *
     * @return array{all: bool, titles: list<string>} 是不是全恢复了、哪几项恢复了
     */
    public function restored(string $orderNo, array $nos): array
    {
        $all = DB::table('mkt_order_lines')->where('order_no', $orderNo)->orderBy('line_no')->get();
        $nos = array_map('intval', $nos);
        $sel = $all->filter(static fn ($l) => in_array((int) $l->line_no, $nos, true));
        $back = $sel->filter(fn ($l) => $this->why($l, $all, static fn ($x) => $x->installed_at === null && FirstInstalls::at((int) $x->license_id) === null) === null);

        return ['all' => $sel->isNotEmpty() && $back->count() === $sel->count(), 'titles' => $back->pluck('title')->values()->all()];
    }

    /**
     * 连带的也算：要等的那一项装不了，或组合里的核心项装不了。$pending 判断那一项是不是也还没装成功（装好以后才删的不算）。
     *
     * @param  iterable<object>  $all  订单全部行
     * @param  callable(object): bool  $pending
     * @return array{code: string, text: string, line_no: int}|null
     */
    public function why(object $line, iterable $all, callable $pending): ?array
    {
        if (! RefundPrep::ownsWholeLicense($line)) {
            return null;
        }
        if (($w = $this->own($line)) !== null) {
            return $w + ['line_no' => (int) $line->line_no];
        }
        $byNo = [];
        foreach ($all as $x) {
            $byNo[(int) $x->line_no] = $x;
        }
        $cause = [];
        for ($cur = $line; $cur !== null && $cur->depends_on_line_no !== null && ! isset($cause[(int) $cur->depends_on_line_no]);) {
            $cur = $byNo[(int) $cur->depends_on_line_no] ?? null;
            $cur !== null && $cause[(int) $cur->line_no] = $cur;
        }
        foreach ($byNo as $no => $x) {
            if ($line->bundle_group !== null && $x->bundle_group === $line->bundle_group && $x->is_core) {
                $cause[$no] = $x;
            }
        }
        unset($cause[(int) $line->line_no]);
        foreach ($cause as $no => $x) {
            if ($pending($x) && ($w = $this->own($x)) !== null) {
                return ['code' => $w['code'], 'text' => '要和「'.$x->title.'」一起用，而它现在装不了：'.$w['text'], 'line_no' => $no];
            }
        }

        return null;
    }
}
