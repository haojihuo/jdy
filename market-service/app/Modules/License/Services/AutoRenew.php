<?php

namespace App\Modules\License\Services;

use App\Modules\Core\Services\Features;
use App\Modules\Core\Services\Notifier;
use App\Modules\Trade\Services\Orders;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 自动续费（K15 / MH5，开关 auto_renew）。默认关闭；必须由有财务权限的人看过「每期最多扣多少」并勾选同意才会开（lic_auto_renewals 留人、时间、条款版本、金额上限）。
 *
 * 每个到期日一条扣款记录（lic_auto_renew_runs，license_id + period_end 唯一）：
 *   到期前 7 天提醒（REMINDED）→ 到期前 3 天、且提醒满 24 小时后扣款（CHARGING → CHARGED）
 *   余额不足 → FAILED，通知，隔天再试，共 3 次 → GAVE_UP（转人工续费）
 *   当期价格高于客户同意的上限、或换了付费周期 → 不扣，PRICE_CHANGED，同意状态变 NEEDS_CONSENT，等客户重新同意
 *   客户关掉 → CANCELLED；期间手动续过 → SKIPPED
 * 防重复扣款：抢占是条件更新（同一条记录只有一个进程能进 CHARGING）；没扣成的续费单当场关掉，关单时 billing 说已付就按已付处理；
 * 应答丢了 / 进程中断 / billing 不让关单的停在 CHARGING，每轮先按订单实际状态核对，那张单没有结果之前不会再建单、再扣。
 * 关闭开关后不再提醒、不再扣，但停在 CHARGING 的照常核对完；客户随时能关。
 */
final class AutoRenew
{
    private const LIVE = ['ACTIVE', 'GRACE'];

    public function __construct(
        private readonly Renewals $renewals,
        private readonly Licenses $licenses,
        private readonly Features $features,
        private readonly Notifier $notifier,
    ) {}

    /** 页面展示：当前状态、每期最多扣多少、下次提醒 / 扣款时间、最近记录 */
    public function info(object $l, bool $finance): array
    {
        $c = DB::table('lic_auto_renewals')->where('license_id', $l->id)->first();
        $on = $this->features->on('auto_renew');
        $can = $this->blockReason($l);
        $price = null;
        if ($can === null) {
            try {
                $price = $this->price($l);
            } catch (MarketException $e) {
                $can = $e->getMessage();
            }
        }
        $cfg = $this->cfg();
        $end = Clock::parse($l->expires_at);
        $run = $end !== null ? DB::table('lic_auto_renew_runs')->where('license_id', $l->id)->where('period_end', Clock::ts($end))->first() : null;
        $out = ['available' => $on && $can === null, 'reason' => ! $on ? '自动续费暂未开放' : $can, 'status' => $c->status ?? 'OFF', 'terms_version' => $cfg['terms_version'],
            'consent_at' => $c->consent_at ?? null, 'remind_days' => $cfg['remind_days'], 'charge_days' => $cfg['charge_days'], 'max_attempts' => $cfg['max_attempts'],
            'remind_at' => $end !== null ? Clock::ts($end->subDays($cfg['remind_days'])) : null,
            'charge_at' => $run->next_try_at ?? ($end !== null ? Clock::ts($end->subDays($cfg['charge_days'])) : null)];
        if ($finance) {
            $out += ['current_max_cents' => $price['max_cents'] ?? null, 'current_pay_cents' => $price['pay_cents'] ?? null, 'period_months' => $price['period_months'] ?? null,
                'agreed_max_cents' => $c !== null && $c->status !== 'OFF' ? (int) $c->max_cents : null,
                'runs' => DB::table('lic_auto_renew_runs')->where('license_id', $l->id)->orderByDesc('id')->limit(12)
                    ->get(['period_end', 'status', 'amount_cents', 'order_no', 'attempts', 'next_try_at', 'last_error', 'updated_at'])->all()];
        }

        return $out;
    }

    /** 客户同意开启。$expectedMax = 页面上给客户看的每期上限，和服务端现在算的不一致就不开（价格刚变过，让客户重新看） */
    public function enable(object $l, int $userId, int $expectedMax, ?string $ip): void
    {
        $this->features->assert('auto_renew');
        if (($why = $this->blockReason($l)) !== null) {
            throw MarketException::stateConflict((string) $l->state, self::LIVE, $why);
        }
        $p = $this->price($l);
        if ($p['max_cents'] !== $expectedMax) {
            throw MarketException::priceChanged(['before' => $expectedMax, 'after' => $p['max_cents']]);
        }
        DB::transaction(function () use ($l, $userId, $p, $ip) {
            $row = ['company_id' => (int) $l->company_id, 'status' => 'ON', 'sku_id' => $p['sku_id'], 'period_months' => $p['period_months'], 'max_cents' => $p['max_cents'],
                'terms_version' => $this->cfg()['terms_version'], 'consent_by' => $userId, 'consent_at' => Clock::ts(), 'consent_ip' => $ip !== null ? mb_substr($ip, 0, 64) : null,
                'off_by' => null, 'off_at' => null, 'off_reason' => null, 'updated_at' => now()];
            DB::table('lic_auto_renewals')->insertOrIgnore($row + ['license_id' => (int) $l->id, 'created_at' => now()]);
            DB::table('lic_auto_renewals')->where('license_id', $l->id)->lockForUpdate()->first();
            DB::table('lic_auto_renewals')->where('license_id', $l->id)->update($row);
            // 之前因涨价 / 关闭停掉的本期：重新同意后从提醒开始重走一遍
            DB::table('lic_auto_renew_runs')->where('license_id', $l->id)->whereIn('status', ['PRICE_CHANGED', 'CANCELLED', 'GAVE_UP'])->where('period_end', (string) $l->expires_at)->delete();
            DB::table('lic_licenses')->where('id', $l->id)->update(['auto_renew' => true, 'updated_at' => now()]);
            $this->licenses->event((int) $l->id, 'AUTO_RENEW_ON', null, null, '同意自动续费，每期最多 ¥'.self::yuan($p['max_cents']).'（操作人 #'.$userId.'）');
        });
    }

    /** 关闭：随时可以（开关关了也能关）。正在扣的那一笔不会中断，之后不再扣 */
    public function disable(object $l, int $userId, string $reason = '客户关闭'): void
    {
        DB::transaction(function () use ($l, $userId, $reason) {
            $c = DB::table('lic_auto_renewals')->where('license_id', $l->id)->lockForUpdate()->first();
            if ($c !== null && $c->status !== 'OFF') {
                DB::table('lic_auto_renewals')->where('id', $c->id)->update(['status' => 'OFF', 'off_by' => $userId, 'off_at' => Clock::ts(), 'off_reason' => mb_substr($reason, 0, 255), 'updated_at' => now()]);
                $this->licenses->event((int) $l->id, 'AUTO_RENEW_OFF', null, null, $reason.'（操作人 #'.$userId.'）');
            }
            DB::table('lic_auto_renew_runs')->where('license_id', $l->id)->whereIn('status', ['REMINDED', 'FAILED'])->update(['status' => 'CANCELLED', 'next_try_at' => null, 'updated_at' => now()]);
            DB::table('lic_licenses')->where('id', $l->id)->update(['auto_renew' => false, 'updated_at' => now()]);
        });
    }

    /** 定时（license:sweep，每 5 分钟） */
    public function sweep(int $limit = 100): array
    {
        $out = ['settled' => 0, 'reminded' => 0, 'charged' => 0, 'failed' => 0, 'blocked' => 0, 'errors' => 0];
        $stale = Clock::ts(Clock::now()->subMinutes(2));
        foreach (DB::table('lic_auto_renew_runs')->where('status', 'CHARGING')->where('charging_at', '<=', $stale)->orderBy('updated_at')->orderBy('id')->limit($limit)->get() as $run) {
            $this->guard($out, function () use ($run, &$out) {
                $this->finish($run) === null || $out['settled']++;
            });
        }
        if (! $this->features->on('auto_renew')) {
            return $out;
        }
        $cfg = $this->cfg();
        $until = Clock::ts(Clock::now()->addDays($cfg['remind_days']));
        $due = DB::table('lic_auto_renewals as c')->join('lic_licenses as l', 'l.id', '=', 'c.license_id')->where('c.status', 'ON')->whereIn('l.state', self::LIVE)
            ->whereNotNull('l.expires_at')->where('l.expires_at', '<=', $until)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('lic_auto_renew_runs as r')->whereColumn('r.license_id', 'l.id')->whereColumn('r.period_end', 'l.expires_at'))
            ->orderBy('l.expires_at')->limit($limit)->get(['l.*', 'c.max_cents', 'c.period_months as agreed_period']);
        foreach ($due as $l) {
            $this->guard($out, function () use ($l, &$out) {
                $out[$this->remind($l)]++;
            });
        }
        foreach (DB::table('lic_auto_renew_runs')->whereIn('status', ['REMINDED', 'FAILED'])->where('next_try_at', '<=', Clock::ts())->orderBy('next_try_at')->limit($limit)->get() as $run) {
            $this->guard($out, function () use ($run, &$out) {
                $k = $this->charge($run);
                $k === null || $out[$k]++;
            });
        }

        return $out;
    }

    /** 扣款前提醒：写清哪个应用、大概扣多少、什么时候扣、怎么关 */
    private function remind(object $l): string
    {
        if (\App\Release\CompanyFrozen::why((int) $l->company_id) !== null) { // jdy2-freeze: remind —— 先不提醒；续费以后照常提醒，提醒满 24 小时才会扣
            return 'blocked';
        }
        $cfg = $this->cfg();
        $end = Clock::parse($l->expires_at);
        $why = $this->blockReason($l);
        $p = null;
        if ($why === null) {
            try {
                $p = $this->price($l);
            } catch (MarketException $e) {
                if ($e->errorCode === 'UPSTREAM_UNAVAILABLE') {
                    throw $e; // 下一轮再来
                }
                $why = $e->getMessage();
            }
        }
        $over = $p !== null && ($p['pay_cents'] > (int) $l->max_cents || $p['period_months'] !== (int) $l->agreed_period);
        $at = $end->subDays($cfg['charge_days']);
        $min = Clock::now()->addHours($cfg['min_notice_hours']);
        $at = $at->lessThan($min) ? $min : $at;
        $n = DB::table('lic_auto_renew_runs')->insertOrIgnore(['license_id' => (int) $l->id, 'company_id' => (int) $l->company_id, 'period_end' => Clock::ts($end),
            'status' => $why !== null ? 'GAVE_UP' : ($over ? 'PRICE_CHANGED' : 'REMINDED'), 'amount_cents' => $p['pay_cents'] ?? 0, 'next_try_at' => $why === null && ! $over ? Clock::ts($at) : null,
            'last_error' => $why, 'created_at' => now(), 'updated_at' => now()]);
        if ($n !== 1) {
            return 'blocked'; // 别的进程刚建过
        }
        if ($why !== null) {
            $this->tell($l, 'blocked', '不能自动续费，请手动处理', $why);

            return 'blocked';
        }
        if ($over) {
            $this->needConsent($l, $p);

            return 'blocked';
        }
        $this->tell($l, 'remind', '将于 '.$at->format('Y-m-d').' 自动续费', '预计从企业余额扣 ¥'.self::yuan($p['pay_cents']).'，续 '.$p['period_months'].' 个月。不想续费请在这之前到「我的应用」关闭自动续费；余额不够请先充值');

        return 'reminded';
    }

    /** 扣一次。返回统计键；null = 这一轮不动 */
    private function charge(object $run): ?string
    {
        $l = DB::table('lic_licenses')->where('id', $run->license_id)->first();
        if ($l === null || (string) $l->expires_at !== $run->period_end || ! in_array($l->state, self::LIVE, true)) {
            // 已经手动续过（到期日变了），或授权已停
            $this->close($run, 'SKIPPED', $l !== null && (string) $l->expires_at !== $run->period_end ? '本期已经续过' : '授权不在生效中');

            return null;
        }
        if (DB::table('mkt_orders')->where('renew_license_id', $l->id)->where('kind', 'RENEW')->whereIn('status', ['PENDING_PAY', 'TRANSFER_REVIEW'])->exists()) {
            return null; // 有人正在手动续费，等那张单有结果
        }
        if (($frozen = \App\Release\CompanyFrozen::why((int) $l->company_id)) !== null) { // jdy2-freeze: charge —— 不扣款，也不算一次扣款；6 小时后再看
            DB::table('lic_auto_renew_runs')->where('id', $run->id)->whereIn('status', ['REMINDED', 'FAILED'])
                ->update(['last_error' => $frozen, 'next_try_at' => Clock::ts(Clock::now()->addHours(6)), 'updated_at' => now()]);

            return 'blocked';
        }
        $why = $this->blockReason($l);
        $quote = null;
        if ($why === null) {
            try {
                $quote = $this->renewals->renew($l, 0);
            } catch (MarketException $e) {
                if ($e->errorCode === 'UPSTREAM_UNAVAILABLE') {
                    throw $e; // 下一轮再来，不算一次尝试
                }
                $why = $e->getMessage();
            }
        }
        if ($why !== null) {
            $this->close($run, 'GAVE_UP', $why);
            $this->tell($l, 'blocked', '不能自动续费，请手动处理', $why);

            return 'blocked';
        }
        $p = $this->priceOf($quote);
        $state = DB::transaction(function () use ($run, $p) {
            $c = DB::table('lic_auto_renewals')->where('license_id', $run->license_id)->lockForUpdate()->first();
            if ($c === null || $c->status !== 'ON') {
                return 'OFF';
            }
            if ($p['pay_cents'] > (int) $c->max_cents || $p['period_months'] !== (int) $c->period_months) {
                return 'PRICE';
            }
            $won = DB::table('lic_auto_renew_runs')->where('id', $run->id)->where('status', $run->status)->where('attempts', $run->attempts)
                ->update(['status' => 'CHARGING', 'amount_cents' => $p['pay_cents'], 'attempts' => (int) $run->attempts + 1, 'charging_at' => Clock::ts(), 'order_no' => null, 'next_try_at' => null, 'updated_at' => now()]);

            return $won === 1 ? 'GO' : 'LOST';
        });
        if ($state === 'LOST') {
            return null;
        }
        if ($state === 'OFF') {
            $this->close($run, 'CANCELLED', null);

            return null;
        }
        if ($state === 'PRICE') {
            $this->close($run, 'PRICE_CHANGED', null);
            $this->needConsent($l, $p);

            return 'blocked';
        }
        try {
            app(Orders::class)->createFromQuote((int) $l->company_id, 0, $quote, 'RENEW', ['renew_license_id' => (int) $l->id], true);
        } catch (Throwable $e) {
            report($e); // 可能已经建了单甚至扣了款：一律按订单实际状态核对，不在这里下结论
        }

        return $this->finish(DB::table('lic_auto_renew_runs')->where('id', $run->id)->first());
    }

    /** 核对这次扣款的结果：付了 → CHARGED；没付 → 关掉那张单再记失败；关不掉（billing 拒绝或问不到）→ 订单照旧保留，留在 CHARGING 等下一轮 */
    private function finish(object $run): ?string
    {
        $o = DB::table('mkt_orders')->where('renew_license_id', $run->license_id)->where('kind', 'RENEW')->where('user_id', 0)->where('created_at', '>=', (string) $run->charging_at)->orderByDesc('id')->first();
        if ($o !== null && in_array($o->status, ['PENDING_PAY', 'TRANSFER_REVIEW'], true)) {
            try {
                if (! $o->billing_order_no) {
                    $o = $this->findBillingOrder($o);
                }
                app(Orders::class)->close($o, '自动续费没有扣款成功，关闭');
            } catch (Throwable $e) {
                report($e);

                return $this->waiting($run, $o);
            }
            $o = DB::table('mkt_orders')->where('id', $o->id)->first();
            if (in_array($o->status, ['PENDING_PAY', 'TRANSFER_REVIEW'], true)) {
                return $this->waiting($run, $o); // 没抛错但也没有结果（例如到账金额不够）：不能当成已扣，也不能当成已关
            }
        }
        $l = DB::table('lic_licenses')->where('id', $run->license_id)->first();
        if ($o !== null && $o->status !== 'CLOSED') {
            if (DB::table('lic_auto_renew_runs')->where('id', $run->id)->where('status', 'CHARGING')->update(['status' => 'CHARGED', 'order_no' => $o->order_no, 'last_error' => null, 'updated_at' => now()]) === 1) {
                $this->licenses->event((int) $l->id, 'AUTO_RENEW', null, null, '自动续费成功，订单 '.$o->order_no);
                $this->tell($l, 'charged', '已自动续费', '从企业余额扣 ¥'.self::yuan((int) $o->pay_cents).'，订单 '.$o->order_no.'，现在有效期至 '.substr((string) $l->expires_at, 0, 10));
            }

            return 'charged';
        }
        $cfg = $this->cfg();
        $last = (int) $run->attempts >= $cfg['max_attempts'];
        $next = Clock::now()->addHours($cfg['retry_hours']);
        $n = DB::table('lic_auto_renew_runs')->where('id', $run->id)->where('status', 'CHARGING')->update(['status' => $last ? 'GAVE_UP' : 'FAILED', 'order_no' => $o->order_no ?? null,
            'next_try_at' => $last ? null : Clock::ts($next), 'last_error' => $o === null ? '续费单没有建成' : '企业余额不足或扣款没有成功', 'updated_at' => now()]);
        if ($n === 1) {
            // 客户在扣款途中关掉了：不再重试
            if (DB::table('lic_auto_renewals')->where('license_id', $run->license_id)->value('status') !== 'ON') {
                $this->close($run, 'CANCELLED', null, ['FAILED', 'GAVE_UP']);
            } elseif ($last) {
                $this->tell($l, 'gave_up', '自动续费没有成功，请手动续费', '已试 '.$run->attempts.' 次，没有扣到 ¥'.self::yuan((int) $run->amount_cents).'。请充值后到「我的应用」手动续费，到期后有 7 天宽限期');
            } else {
                $this->tell($l, 'failed', '自动续费没有扣款成功', '要扣 ¥'.self::yuan((int) $run->amount_cents).'，企业余额可能不够。请先充值，'.$next->format('m-d H:i').' 会再试一次');
            }
        }

        return 'failed';
    }

    /** 建单应答丢了时本地没有 billing 单号，billing 那边却可能已经有单：按幂等键再取一次。billing 明确拒绝建单 = 没有这张单，可以只关本地 */
    private function findBillingOrder(object $o): object
    {
        try {
            app(Orders::class)->pay($o);
        } catch (MarketException $e) {
            if (! in_array($e->status, [400, 402, 422], true)) {
                throw $e; // 连不上、限流、冲突等：说不准 billing 有没有这张单，下一轮再问
            }
        }

        return DB::table('mkt_orders')->where('id', $o->id)->first();
    }

    /** 这张续费单还没有结果：什么都不释放，下一轮再核对；第一次时告诉客户一声 */
    private function waiting(object $run, object $o): ?string
    {
        $n = DB::table('lic_auto_renew_runs')->where('id', $run->id)->where('status', 'CHARGING')->whereNull('order_no')
            ->update(['order_no' => $o->order_no, 'last_error' => '扣款结果还在确认，不会重复扣款', 'updated_at' => now()]);
        if ($n === 1) {
            $this->tell(DB::table('lic_licenses')->where('id', $run->license_id)->first(), 'waiting', '自动续费结果还在确认',
                '续费订单 '.$o->order_no.' 的扣款结果还没确认，系统会继续核对，不会重复扣款，有结果会再通知您');
        } else {
            DB::table('lic_auto_renew_runs')->where('id', $run->id)->where('status', 'CHARGING')->update(['updated_at' => now()]); // 排到队尾，不挡住别的
        }

        return null;
    }

    private function needConsent(object $l, array $p): void
    {
        DB::table('lic_auto_renewals')->where('license_id', $l->id)->where('status', 'ON')->update(['status' => 'NEEDS_CONSENT', 'updated_at' => now()]);
        DB::table('lic_licenses')->where('id', $l->id)->update(['auto_renew' => false, 'updated_at' => now()]);
        $this->licenses->event((int) $l->id, 'AUTO_RENEW_PRICE', null, null, '续费价格或周期有变化，等客户重新同意');
        $this->tell($l, 'price', '续费价格有变化，需要您重新确认', '现在续 '.$p['period_months'].' 个月要 ¥'.self::yuan($p['pay_cents']).'，和您同意时不一样，没有扣款。请到「我的应用」重新同意自动续费，或手动续费');
    }

    /** 不能自动续费的原因；null = 可以 */
    private function blockReason(object $l): ?string
    {
        if ($l->type !== 'SUBSCRIPTION' || $l->expires_at === null || $l->parent_license_id !== null) {
            return '只有按期付费的订阅能自动续费';
        }
        if (! in_array($l->state, self::LIVE, true)) {
            return '订阅不在生效中，请先手动续费';
        }
        $status = DB::table('mkt_products')->where('id', $l->product_id)->value('status');

        return $status === 'LOCKED' ? '服务商已退出，这个应用不能自动续费' : null;
    }

    private function price(object $l): array
    {
        return $this->priceOf($this->renewals->renew($l, 0));
    }

    /** @return array{sku_id:int, period_months:int, max_cents:int, pay_cents:int} 上限取标价（不含限时优惠），优惠结束恢复原价不算涨价 */
    private function priceOf(array $q): array
    {
        $line = $q['lines'][0];

        return ['sku_id' => (int) $line['sku_id'], 'period_months' => max(1, (int) ($line['period_months'] ?? 12)),
            'max_cents' => max((int) $line['list_price_cents'] * (int) $line['qty'], (int) $q['totals']['pay_cents']), 'pay_cents' => (int) $q['totals']['pay_cents']];
    }

    private function close(object $run, string $status, ?string $error, array $from = ['REMINDED', 'FAILED']): void
    {
        DB::table('lic_auto_renew_runs')->where('id', $run->id)->whereIn('status', $from)->update(['status' => $status, 'next_try_at' => null, 'last_error' => $error, 'updated_at' => now()]);
    }

    private function tell(object $l, string $tag, string $title, string $content): void
    {
        $name = (string) (DB::table('mkt_products')->where('id', $l->product_id)->value('title') ?? '应用');
        $this->notifier->notify('market.license.auto_renew', [['company_id' => (int) $l->company_id, 'role' => 'SUPER_ADMIN'], ['company_id' => (int) $l->company_id, 'role' => 'FINANCE']],
            ['title' => '「'.$name.'」'.$title, 'content' => $content, 'link' => '/app-market/my-apps', 'ref' => 'ar:'.$l->id.':'.$tag]);
    }

    private function guard(array &$out, callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            $out['errors']++;
            report($e);
        }
    }

    /** @return array{remind_days:int, charge_days:int, min_notice_hours:int, retry_hours:int, max_attempts:int, terms_version:string} */
    private function cfg(): array
    {
        return ((array) config('market.license.auto_renew', [])) + ['remind_days' => 7, 'charge_days' => 3, 'min_notice_hours' => 24, 'retry_hours' => 24, 'max_attempts' => 3, 'terms_version' => '2026-12'];
    }

    private static function yuan(int $cents): string
    {
        return number_format($cents / 100, 2);
    }
}
