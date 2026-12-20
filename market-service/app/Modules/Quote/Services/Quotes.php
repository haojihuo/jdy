<?php

namespace App\Modules\Quote\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Core\Services\Features;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Sequence;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 询价报价（M1 §3.x「询价」，契约 §3 /market/quotes）。
 *   买家对在售商品提需求单（同企业未结 ≤ 20，有效 30 天）→ 商品主人报价（价格服务端存，有效 ≤ 30 天，一张需求单同时只留一份有效报价）
 *   → 买家接受：建一次性专属 SKU（只对该企业可见、到报价有效期失效），返回 sku_id，买家照常 quote / submit 下单（价格以专属 SKU 为准）。
 *   一份报价只能下一单（DealLocks）；伙伴 / 平台能撤回报价、婉拒需求；需求单所有动作都先锁需求单那一行，接受和撤回 / 改价同时来只有一个成功。
 *   K14：服务商品在 service_standalone 关着时不能单独报价（专属 SKU 本身就是单独购买）。
 */
final class Quotes
{
    public function __construct(private readonly Catalog $catalog, private readonly Sequence $seq, private readonly Notifier $notifier, private readonly Features $features) {}

    public function createRequest(int $companyId, int $userId, array $in): object
    {
        $p = $this->catalog->product((int) $in['product_id']) ?? throw MarketException::productNotFound();
        if (! in_array($p['status'], ProductStateMachine::BUYABLE, true)) {
            throw MarketException::productNotFound();
        }
        $this->assertK14($p);
        if ((int) $p['owner_company_id'] === $companyId && $companyId > 0) {
            throw MarketException::validation(['product_id' => ['不能对自己的商品询价']]);
        }
        $open = DB::table('mkq_requests')->where('company_id', $companyId)->whereIn('status', ['OPEN', 'QUOTED'])->count();
        if ($open >= (int) config('market_ms2.quote.max_open_per_company', 20)) {
            throw MarketException::validation(['product_id' => ['未结的询价太多（最多 '.config('market_ms2.quote.max_open_per_company', 20).' 个），请先处理已有的']]);
        }
        if (DB::table('mkq_requests')->where('company_id', $companyId)->where('product_id', $p['id'])->whereIn('status', ['OPEN', 'QUOTED'])->exists()) {
            throw MarketException::duplicate('这个商品已有未结的询价');
        }
        $id = DB::table('mkq_requests')->insertGetId(['request_no' => $this->seq->next('RQ'), 'company_id' => $companyId, 'user_id' => $userId, 'product_id' => (int) $p['id'],
            'owner_partner_id' => (int) $p['owner_partner_id'], 'qty' => max(1, (int) ($in['qty'] ?? 1)), 'budget_cents' => $in['budget_cents'] ?? null,
            'requirement' => mb_substr((string) $in['requirement'], 0, 5000), 'contact' => isset($in['contact']) ? mb_substr((string) $in['contact'], 0, 128) : null, 'status' => 'OPEN',
            'expires_at' => Clock::now()->addDays((int) config('market_ms2.quote.request_days', 30))->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now()]);
        $rq = $this->request($id);
        $this->notifySeller($rq, $p, '有新的询价', '「'.$p['title'].'」收到询价 '.$rq->request_no);

        return $rq;
    }

    /** 报价（伙伴：商品主人；平台：自营商品）。重报会作废上一份有效报价 */
    public function sendQuote(object $rq, int $userId, array $in): object
    {
        if (! in_array($rq->status, ['OPEN', 'QUOTED'], true) || $rq->expires_at <= Clock::ts()) {
            throw MarketException::stateConflict((string) $rq->status, ['OPEN', 'QUOTED'], '需求单已结束');
        }
        $p = $this->catalog->product((int) $rq->product_id) ?? throw MarketException::productNotFound();
        $this->assertK14($p);
        $base = null;
        if (! empty($in['base_sku_id'])) {
            $base = $this->catalog->sku((int) $in['base_sku_id']);
            if ($base === null || (int) $base['product_id'] !== (int) $p['id'] || $base['private_company_id'] !== null) {
                throw MarketException::validation(['base_sku_id' => ['不是这个商品的公开规格']]);
            }
        }
        $days = (int) ($in['valid_days'] ?? 7);
        if ($days < 1 || $days > (int) config('market_ms2.quote.max_valid_days', 30)) {
            throw MarketException::validation(['valid_days' => ['报价有效期 1～'.config('market_ms2.quote.max_valid_days', 30).' 天']]);
        }
        if (! empty($in['milestones']) && abs(array_sum(array_map(static fn ($m) => (float) $m['pct'], $in['milestones'])) - 100) > 0.01) {
            throw MarketException::validation(['milestones' => ['各里程碑的比例合计要等于 100%']]);
        }
        $spec = array_filter(['name' => $in['name'] ?? ($base['name'] ?? '专属报价'), 'period_months' => $in['period_months'] ?? ($base['period_months'] ?? null),
            'seats' => $in['seats'] ?? ($base['seats'] ?? null), 'qty' => max(1, (int) ($in['qty'] ?? $rq->qty)), 'milestones' => $in['milestones'] ?? null,
            'base_sku_id' => $base['id'] ?? null], fn ($v) => $v !== null);

        return DB::transaction(function () use ($rq, $userId, $in, $p, $spec, $days) {
            $this->lock((int) $rq->id, ['OPEN', 'QUOTED']);
            DB::table('mkq_quotes')->where('request_id', $rq->id)->where('status', 'SENT')->update(['status' => 'WITHDRAWN', 'updated_at' => now()]);
            $id = DB::table('mkq_quotes')->insertGetId(['quote_no' => $this->seq->next('QT'), 'request_id' => $rq->id, 'product_id' => (int) $p['id'],
                'base_sku_id' => $spec['base_sku_id'] ?? null, 'price_cents' => (int) $in['price_cents'], 'qty' => (int) $spec['qty'], 'spec' => json_encode($spec, JSON_UNESCAPED_UNICODE),
                'note' => isset($in['note']) ? mb_substr((string) $in['note'], 0, 2000) : null, 'valid_until' => Clock::now()->addDays($days)->format('Y-m-d H:i:s'),
                'status' => 'SENT', 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('mkq_requests')->where('id', $rq->id)->update(['status' => 'QUOTED', 'updated_at' => now()]);
            $q = DB::table('mkq_quotes')->where('id', $id)->first();
            $this->notifier->notify('market.quote.sent', [['company_id' => (int) $rq->company_id, 'role' => 'SUPER_ADMIN']], ['title' => '您的询价有报价了',
                'content' => '「'.$p['title'].'」报价 ¥'.number_format($q->price_cents / 100, 2).'，有效至 '.substr((string) $q->valid_until, 0, 10), 'link' => '/app-market/quotes?no='.$rq->request_no, 'ref' => 'qs:'.$q->quote_no]);

            return $q;
        });
    }

    /** 买家接受报价 → 专属 SKU（幂等：同一报价只建一个） */
    public function accept(object $rq, string $quoteNo): array
    {
        return DB::transaction(function () use ($rq, $quoteNo) {
            $cur = $this->lock((int) $rq->id, null);
            $q = DB::table('mkq_quotes')->where('quote_no', $quoteNo)->where('request_id', $rq->id)->lockForUpdate()->first() ?? throw MarketException::notFound('报价不存在');
            if ($q->status === 'ACCEPTED' && $q->private_sku_id) {
                return ['quote' => $q, 'sku_id' => (int) $q->private_sku_id];
            }
            if ($cur->status !== 'QUOTED' || $q->status !== 'SENT' || $q->valid_until <= Clock::ts()) {
                throw MarketException::stateConflict($q->status === 'SENT' ? 'EXPIRED' : (string) $q->status, ['SENT'], '报价已失效（过期、被撤回或已改价），请刷新后看最新报价');
            }
            $p = $this->catalog->product((int) $q->product_id) ?? throw MarketException::productNotFound();
            if (! in_array($p['status'], ProductStateMachine::BUYABLE, true)) {
                throw MarketException::stateConflict((string) $p['status'], ['ON_SALE'], '商品已暂停销售');
            }
            $this->assertK14($p);
            $skuId = $this->catalog->createPrivateSku((int) $q->product_id, (int) $rq->company_id, Clock::decode($q->spec), (int) $q->price_cents, 'quote:'.$q->quote_no, (string) $q->valid_until);
            DB::table('mkq_quotes')->where('id', $q->id)->update(['status' => 'ACCEPTED', 'private_sku_id' => $skuId, 'updated_at' => now()]);
            DB::table('mkq_requests')->where('id', $rq->id)->update(['status' => 'ACCEPTED', 'updated_at' => now()]);
            $this->notifySeller($cur, $p, '报价已被接受', '「'.$p['title'].'」询价 '.$cur->request_no.' 的报价 ¥'.number_format((int) $q->price_cents / 100, 2).' 已被客户接受，等待下单付款', 'qa:'.$q->quote_no);

            return ['quote' => DB::table('mkq_quotes')->where('id', $q->id)->first(), 'sku_id' => $skuId];
        });
    }

    /** 买家不接受这份报价（需求单还开着，可以等新报价） */
    public function decline(object $rq, string $quoteNo): object
    {
        return $this->dropQuote($rq, $quoteNo, 'DECLINED');
    }

    /** 卖家撤回已发出、还没被接受的报价 */
    public function withdraw(object $rq, string $quoteNo): object
    {
        return $this->dropQuote($rq, $quoteNo, 'WITHDRAWN');
    }

    /** 买家关闭 / 卖家婉拒 / 平台关闭需求单 */
    public function close(object $rq, string $to = 'CLOSED', ?string $reason = null): object
    {
        DB::transaction(function () use ($rq, $to, $reason) {
            $this->lock((int) $rq->id, ['OPEN', 'QUOTED']);
            DB::table('mkq_quotes')->where('request_id', $rq->id)->where('status', 'SENT')->update(['status' => 'WITHDRAWN', 'updated_at' => now()]);
            DB::table('mkq_requests')->where('id', $rq->id)->update(['status' => $to, 'close_reason' => $reason !== null ? mb_substr($reason, 0, 500) : null, 'updated_at' => now()]);
            if ($reason !== null) {
                $this->notifyBuyer($rq, $to === 'DECLINED' ? '服务商没有接这个询价' : '平台关闭了您的询价', '询价 '.$rq->request_no.'：'.$reason, 'qc:'.$rq->request_no);
            }
        });

        return $this->request((int) $rq->id);
    }

    private function dropQuote(object $rq, string $quoteNo, string $to): object
    {
        DB::transaction(function () use ($rq, $quoteNo, $to) {
            $this->lock((int) $rq->id, null);
            $n = DB::table('mkq_quotes')->where('quote_no', $quoteNo)->where('request_id', $rq->id)->where('status', 'SENT')->update(['status' => $to, 'updated_at' => now()]);
            if ($n !== 1) {
                throw MarketException::stateConflict('NOT_SENT', ['SENT'], '报价已不在待答复状态');
            }
            DB::table('mkq_requests')->where('id', $rq->id)->where('status', 'QUOTED')->update(['status' => 'OPEN', 'updated_at' => now()]);
            $to === 'WITHDRAWN' && $this->notifyBuyer($rq, '服务商撤回了报价', '询价 '.$rq->request_no.' 的报价已撤回，可以等新的报价或关闭询价', 'qw:'.$quoteNo);
        });

        return $this->request((int) $rq->id);
    }

    /** 锁需求单并核对状态（接受、改价、撤回、关闭都先过这里） */
    private function lock(int $id, ?array $allowed): object
    {
        $cur = DB::table('mkq_requests')->where('id', $id)->lockForUpdate()->first() ?? throw MarketException::notFound('需求单不存在');
        if ($allowed !== null && ! in_array($cur->status, $allowed, true)) {
            throw MarketException::stateConflict((string) $cur->status, $allowed, '需求单已结束');
        }

        return $cur;
    }

    public function sweep(): array
    {
        $now = Clock::ts();
        $q = DB::table('mkq_quotes')->where('status', 'SENT')->where('valid_until', '<=', $now)->update(['status' => 'EXPIRED', 'updated_at' => now()]);
        $r = DB::table('mkq_requests')->whereIn('status', ['OPEN', 'QUOTED'])->where('expires_at', '<=', $now)->update(['status' => 'EXPIRED', 'updated_at' => now()]);

        // 报价过期后需求单回到「等报价」，服务商能重新报；接受了但有效期内没下单的，整张结束
        DB::table('mkq_requests')->where('status', 'QUOTED')->whereNotExists(fn ($x) => $x->selectRaw('1')->from('mkq_quotes')->whereColumn('mkq_quotes.request_id', 'mkq_requests.id')->where('mkq_quotes.status', 'SENT'))
            ->update(['status' => 'OPEN', 'updated_at' => now()]);
        foreach (DB::table('mkq_quotes')->where('status', 'ACCEPTED')->whereNull('order_no')->where('valid_until', '<=', $now)->limit(500)->get(['id', 'request_id']) as $x) {
            if (DB::table('mkq_quotes')->where('id', $x->id)->where('status', 'ACCEPTED')->whereNull('order_no')->update(['status' => 'EXPIRED', 'updated_at' => now()]) === 1) {
                DB::table('mkq_requests')->where('id', $x->request_id)->where('status', 'ACCEPTED')->update(['status' => 'EXPIRED', 'updated_at' => now()]);
                $q++;
            }
        }

        return ['quotes_expired' => $q, 'requests_expired' => $r];
    }

    public function request(int $id): object
    {
        return DB::table('mkq_requests')->where('id', $id)->first() ?? throw MarketException::notFound('需求单不存在');
    }

    public function byNo(string $no): object
    {
        return DB::table('mkq_requests')->where('request_no', $no)->first() ?? throw MarketException::notFound('需求单不存在');
    }

    /**
     * $for：buyer / partner / admin。服务商在客户接受报价之前看不到是哪家企业、谁经手、联系方式（防止绕开平台私下成交）；买家看不到报价人的账号。
     */
    public function shape(object $rq, bool $full = true, string $for = 'buyer'): array
    {
        $a = (array) $rq;
        $a['product_title'] = DB::table('mkt_products')->where('id', $rq->product_id)->value('title');
        $a['product_code'] = DB::table('mkt_products')->where('id', $rq->product_id)->value('code');
        $won = DB::table('mkq_quotes')->where('request_id', $rq->id)->whereIn('status', ['ACCEPTED', 'ORDERED'])->orderByDesc('id')->first();
        $a['order_no'] = $won->order_no ?? null;
        $last = $won ?? DB::table('mkq_quotes')->where('request_id', $rq->id)->where('status', 'SENT')->orderByDesc('id')->first();
        $a['offer_cents'] = $last !== null ? (int) $last->price_cents : null;
        $a['offer_valid_until'] = $last->valid_until ?? null;
        $a['offer_count'] = DB::table('mkq_quotes')->where('request_id', $rq->id)->count();
        if ($full) {
            $a['quotes'] = DB::table('mkq_quotes')->where('request_id', $rq->id)->orderByDesc('id')->get()->map(function ($q) use ($for) {
                $x = (array) $q;
                $x['spec'] = Clock::decode($q->spec);
                if ($for === 'buyer') {
                    unset($x['created_by']);
                }

                return $x;
            })->all();
        }
        if ($for === 'buyer') {
            // 接受了还没下单：页面用它继续去下单
            $a['sku_id'] = $won !== null && $won->status === 'ACCEPTED' && $won->order_no === null && $won->valid_until > Clock::ts() ? (int) $won->private_sku_id : null;
        } elseif ($for === 'partner') {
            $hidden = ! in_array($rq->status, ['ACCEPTED', 'ORDERED'], true);
            $a['buyer_hidden'] = $hidden;
            unset($a['user_id']);
            if ($hidden) {
                unset($a['company_id'], $a['contact']);
            }
        }

        return $a;
    }

    private function assertK14(array $p): void
    {
        if ($p['product_type'] === 'SERVICE' && ! $this->features->on('service_standalone')) {
            throw MarketException::serviceStandaloneDisabled();
        }
    }

    private function notifySeller(object $rq, array $p, string $title, string $content, ?string $ref = null): void
    {
        $to = (int) $p['owner_partner_id'] > 0 ? [['company_id' => (int) $p['owner_company_id'], 'role' => 'SUPER_ADMIN']] : [['company_id' => 0, 'role' => 'PLATFORM_ADMIN']];
        $link = (int) $p['owner_partner_id'] > 0 ? '/partner-center/market-quotes?no=' : '/platform-manage/market-quotes?no=';
        $this->notifier->notify('market.quote.request', $to, ['title' => $title, 'content' => $content, 'link' => $link.$rq->request_no, 'ref' => $ref ?? 'qr:'.$rq->request_no]);
    }

    private function notifyBuyer(object $rq, string $title, string $content, string $ref): void
    {
        $this->notifier->notify('market.quote.update', [['company_id' => (int) $rq->company_id, 'role' => 'SUPER_ADMIN']], ['title' => $title, 'content' => $content, 'link' => '/app-market/quotes?no='.$rq->request_no, 'ref' => $ref]);
    }
}
