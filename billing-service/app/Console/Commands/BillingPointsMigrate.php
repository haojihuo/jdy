<?php

namespace App\Console\Commands;

use App\Billing\Points\PointsMode;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 切换到统一点数时的一次性迁移（product/44 §4，按「对客户有利」折算）。默认只看不改，加 --apply 才写库；可以重复跑（已折过的跳过）。
 *
 *  1. 还没用完的老资源包（算力点、短信、页面助手、语音……这些改成扣点的计量项）：按「剩余价值 ÷ 0.07 元」折成点数包（12 个月有效，
 *     老包原来的到期日更晚就用原来的），老包标成用完。剩余价值：买的包 = 实付 × 剩余 / 总量；送的包 = 剩余 × 同款包单价（没有同款按计量项超额单价）。
 *  2. 打开过「余额续用」的企业：自动打开「自动续点」。
 *  3. 老的算力点包、短信包、页面助手包、语音包下架（已买的不受影响，第 1 步已折算）。
 * 当月套餐额度不用迁：点数模式下按新套餐直接给整月的月送点数，不扣当月已经用掉的老额度。
 */
class BillingPointsMigrate extends Command
{
    protected $signature = 'billing:points-migrate {--apply : 真的写库（默认只打印要做什么）}';

    protected $description = '统一点数：老资源包折成点数、余额续用改自动续点、老包下架';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $meters = array_values(array_unique(array_merge(array_keys((array) config('points.translate', [])), (array) config('points.cost_only', []))));
        $centsPerPoint = max(1, (int) config('points.migrate_cents_per_point', 7));
        $packs = DB::table('packs')->get()->keyBy('code');
        $meterRows = DB::table('meters')->get()->keyBy('key');
        $now = now();

        $rows = DB::table('pack_instances')->whereIn('meter_key', $meters)->whereColumn('used', '<', 'total')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))->orderBy('id')->get();
        $converted = 0;
        $points = 0;
        foreach ($rows as $p) {
            $tag = '#mig'.$p->id;
            if (DB::table('pack_instances')->where('company_id', $p->company_id)->where('meter_key', PointsMode::METER)->where('remark', 'like', '%'.$tag.'%')->exists()) {
                continue;
            }
            $remain = (int) $p->total - (int) $p->used;
            $valueCents = 0;
            if ($p->source === 'ORDER' && $p->order_no) {
                $paid = (int) (DB::table('orders')->where('order_no', $p->order_no)->value(DB::raw('paid_gift_cents + paid_cash_cents + paid_typed_cents')) ?? 0);
                $valueCents = (int) floor($paid * $remain / max(1, (int) $p->total));
            }
            if ($valueCents <= 0) {
                $same = $p->pack_code ? ($packs[$p->pack_code] ?? null) : $packs->first(fn ($x) => $x->meter_key === $p->meter_key && (int) $x->status === 1);
                $valueCents = $same !== null && (int) $same->amount > 0
                    ? (int) floor((int) $same->price_cents * $remain / (int) $same->amount)
                    : (int) floor($remain * (int) ($meterRows[$p->meter_key]->unit_price_micros ?? 0) / 10000);
            }
            $pts = intdiv($valueCents, $centsPerPoint);
            $name = $p->pack_code ? ($packs[$p->pack_code]->name ?? $p->pack_code) : (($meterRows[$p->meter_key]->name ?? $p->meter_key).'赠送');
            $this->line(sprintf('企业 %d：%s 剩 %d → 价值 %.2f 元 → %d 点%s', $p->company_id, $name, $remain, $valueCents / 100, $pts, $apply ? '' : '（预演）'));
            if (! $apply || $pts <= 0) {
                $converted++;
                $points += $pts;

                continue;
            }
            DB::transaction(function () use ($p, $pts, $name, $remain, $tag, $now): void {
                $expires = $p->expires_at !== null && Carbon::parse($p->expires_at)->gt($now->copy()->addMonthsNoOverflow(12))
                    ? Carbon::parse($p->expires_at) : $now->copy()->addMonthsNoOverflow(12);
                DB::table('pack_instances')->insert([
                    'company_id' => $p->company_id, 'pack_code' => null, 'meter_key' => PointsMode::METER, 'total' => $pts, 'used' => 0,
                    'source' => 'MIGRATE', 'order_no' => $p->order_no, 'starts_at' => $now, 'expires_at' => $expires,
                    'remark' => mb_substr('老资源包「'.$name.'」剩 '.$remain.' 折算成点数 '.$tag, 0, 255), 'created_by' => 0,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('pack_instances')->where('id', $p->id)->update([
                    'used' => $p->total, 'remark' => mb_substr(trim(($p->remark ?? '').' 已折算成点数'), 0, 255), 'updated_at' => $now,
                ]);
            });
            $converted++;
            $points += $pts;
        }

        $balance = DB::table('company_settings')->where('overage_mode', 'BALANCE')->pluck('company_id');
        $topups = 0;
        foreach ($balance as $cid) {
            if (DB::table('point_settings')->where('company_id', $cid)->exists()) {
                continue;
            }
            $topups++;
            if ($apply) {
                DB::table('point_settings')->insert(['company_id' => $cid, 'auto_topup' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        $old = DB::table('packs')->whereIn('meter_key', $meters)->where('status', 1)->pluck('code')->all();
        if ($apply && $old !== []) {
            DB::table('packs')->whereIn('code', $old)->update(['status' => 0, 'updated_at' => $now]);
        }

        $this->info(sprintf('%s老资源包 %d 个折成 %d 点；余额续用 → 自动续点 %d 家；下架老包 %s。',
            $apply ? '' : '【预演，没写库】', $converted, $points, $topups, $old === [] ? '无' : implode('、', $old)));

        return self::SUCCESS;
    }
}
