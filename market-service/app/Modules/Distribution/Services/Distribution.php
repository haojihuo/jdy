<?php

namespace App\Modules\Distribution\Services;

use App\Modules\Trade\Services\Settlement;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 官网 Q4 · 商品分销（product/29 J6）。只管「谁、哪件商品、多少比例、归给谁」，钱在 billing 算（J8）。
 *
 *   范围：伙伴商品里的官网主题 / 区块（TEMPLATE site_theme / site_section）、「官网建设」服务；平台官方商品永远不开商品分销。
 *   设置：卖家给自己的商品设 0–30% 整数比例 + 开关；改动只对之后的订单生效（下单时快照进订单行）。
 *   链接：(分销人, 商品) 一条，分销码带校验位（Signer）。
 *   归因：30 天、最后点击；登录用户点即记服务端（按买家企业 + 商品）；未登录发签名令牌，登录后 touch 换成服务端归因。
 *   下单（Orders::persist 挂点 OrderStamp）：伙伴行 + 在范围 + 卖家开着 + 归因有效 + 链接有效 + 分销人 ≠ 卖家 + 分销人企业 ≠ 买家企业 → 写分销人与比例快照。
 */
final class Distribution
{
    public static function enabled(): bool
    {
        return (bool) config('market_distribution.enabled', true);
    }

    public static function assertEnabled(): void
    {
        if (! self::enabled()) {
            throw MarketException::featureDisabled('distribution');
        }
    }

    // ---------------- 范围 ----------------

    public static function eligible(object $p): bool
    {
        if ((int) $p->owner_partner_id <= 0) {
            return false; // 平台官方商品只走推荐分佣
        }
        if (config('market_distribution.scope') === 'all') {
            return true;
        }
        $type = strtoupper((string) $p->product_type);
        if ($type === 'TEMPLATE') {
            return in_array(strtolower((string) $p->template_subtype), (array) config('market_distribution.template_subtypes', []), true);
        }
        if ($type !== 'SERVICE') {
            return false;
        }
        if (in_array((string) ($p->service_kind ?? ''), ['site_build'], true)) {
            return true; // Q3 官网代建服务（service_kind）
        }
        $codes = (array) config('market_distribution.service_categories', []);
        $name = (string) config('market_distribution.service_category_name', '官网建设');
        $cats = DB::table('mkt_categories')->where(function ($q) use ($p) {
            $q->whereIn('id', DB::table('mkt_product_categories')->where('product_id', $p->id)->select('category_id'));
            if ($p->back_category_id) {
                $q->orWhere('id', (int) $p->back_category_id);
            }
        })->get(['code', 'name']);
        foreach ($cats as $c) {
            if (in_array((string) $c->code, $codes, true) || (string) $c->name === $name) {
                return true;
            }
        }

        return false;
    }

    /** 下单时用的比例（bp），不开 / 没设 / 不在范围 → 0 */
    public static function rateBp(object $p): int
    {
        if (! self::eligible($p)) {
            return 0;
        }
        $s = DB::table('mkt_dist_settings')->where('product_id', $p->id)->first();
        if ($s === null || ! $s->enabled || (int) $s->owner_partner_id !== (int) $p->owner_partner_id) {
            return 0;
        }

        return max(0, min((int) config('market_distribution.max_rate_pct', 30), (int) $s->rate_pct)) * 100;
    }

    /** 预估（与 billing DistributionService 同一顺序与舍入）：P = round(B × commission_bp)，N = B − P，D = round(N × rate) */
    public static function estimate(int $basis, int $commissionBp, int $rateBp): int
    {
        $half = fn (int $a, int $bp) => $a > 0 && $bp > 0 ? intdiv($a * $bp * 2 + 10000, 20000) : 0;
        $net = max(0, $basis - $half($basis, max(0, min(10000, $commissionBp))));

        return $half($net, $rateBp);
    }

    // ---------------- 卖家设置 ----------------

    /** @return array<string, mixed> */
    public function setRate(int $subject, int $productId, int $pct, bool $enabled, int $operator): array
    {
        $p = DB::table('mkt_products')->where('id', $productId)->first();
        if ($p === null || (int) $p->owner_partner_id !== $subject || $subject <= 0) {
            throw MarketException::productNotFound();
        }
        if (! self::eligible($p)) {
            throw new MarketException('DIST_NOT_ELIGIBLE', '这件商品不在分销范围内（目前只开放官网主题、区块和官网建设服务）', 409);
        }
        $max = (int) config('market_distribution.max_rate_pct', 30);
        if ($pct < 0 || $pct > $max) {
            throw MarketException::validation(['rate_pct' => ['分销比例要是 0–'.$max.' 的整数']]);
        }

        return DB::transaction(function () use ($p, $subject, $pct, $enabled, $operator) {
            $old = DB::table('mkt_dist_settings')->where('product_id', $p->id)->lockForUpdate()->first();
            $row = ['owner_partner_id' => $subject, 'rate_pct' => $pct, 'enabled' => $enabled, 'updated_by' => $operator, 'updated_at' => now()];
            if ($old === null) {
                DB::table('mkt_dist_settings')->insert($row + ['product_id' => $p->id, 'created_at' => now()]);
            } else {
                DB::table('mkt_dist_settings')->where('id', $old->id)->update($row);
            }
            if ($old === null || (int) $old->rate_pct !== $pct || (bool) $old->enabled !== $enabled) {
                DB::table('mkt_dist_setting_logs')->insert(['product_id' => $p->id, 'owner_partner_id' => $subject,
                    'from_pct' => $old?->rate_pct, 'from_enabled' => $old !== null ? (bool) $old->enabled : null,
                    'to_pct' => $pct, 'to_enabled' => $enabled, 'operator_id' => $operator, 'created_at' => now()]);
            }

            return ['before' => $old !== null ? ['rate_pct' => (int) $old->rate_pct, 'enabled' => (bool) $old->enabled] : null,
                'after' => $this->presentSetting($p, DB::table('mkt_dist_settings')->where('product_id', $p->id)->first())];
        });
    }

    /** @return array<string, mixed> */
    public function presentSetting(object $p, ?object $s): array
    {
        return ['product_id' => (int) $p->id, 'product_code' => (string) ($p->code ?? ''), 'title' => $p->title, 'product_type' => $p->product_type, 'template_subtype' => $p->template_subtype,
            'status' => $p->status, 'eligible' => self::eligible($p), 'rate_pct' => (int) ($s->rate_pct ?? 0), 'enabled' => (bool) ($s->enabled ?? false),
            'updated_at' => $s?->updated_at];
    }

    // ---------------- 链接 ----------------

    public static function url(string $code, int $productId): string
    {
        $base = (string) config('market_distribution.link_base', '');

        return $base.'/app-market/product/'.$productId.'?dist='.$code;
    }

    /** 选品库里的一件：在售、在范围、卖家开着且比例 > 0、不是自己的商品 */
    public static function catalogQuery(int $subject)
    {
        return DB::table('mkt_products as p')->join('mkt_dist_settings as s', 's.product_id', '=', 'p.id')
            ->where('p.status', 'ON_SALE')->where('p.owner_partner_id', '>', 0)->where('p.owner_partner_id', '<>', $subject)
            ->whereColumn('s.owner_partner_id', 'p.owner_partner_id')->where('s.enabled', true)->where('s.rate_pct', '>', 0)
            ->select('p.*', 's.rate_pct');
    }

    /** @return object 链接行（幂等：同一分销人同一商品只有一条） */
    public function link(int $subject, int $companyId, int $productId, int $operator): object
    {
        $p = DB::table('mkt_products')->where('id', $productId)->first();
        if ($p === null || $p->status !== 'ON_SALE') {
            throw MarketException::productNotFound();
        }
        if ((int) $p->owner_partner_id === $subject) {
            throw new MarketException('DIST_SELF', '不能分销自己的商品', 409);
        }
        if (self::rateBp($p) <= 0) {
            throw new MarketException('DIST_NOT_OPEN', '卖家没有给这件商品开分销', 409);
        }
        $existing = DB::table('mkt_dist_links')->where('distributor_partner_id', $subject)->where('product_id', $productId)->first();
        if ($existing !== null) {
            return $existing;
        }
        for ($i = 0; $i < 5; $i++) {
            try {
                DB::table('mkt_dist_links')->insert(['code' => Signer::newCode(), 'distributor_partner_id' => $subject, 'distributor_company_id' => $companyId,
                    'product_id' => $productId, 'status' => 'ACTIVE', 'created_by' => $operator, 'created_at' => now(), 'updated_at' => now()]);
                break;
            } catch (\Illuminate\Database\QueryException $e) {
                if (DB::table('mkt_dist_links')->where('distributor_partner_id', $subject)->where('product_id', $productId)->exists()) {
                    break; // 并发：另一请求已建
                }
            }
        }

        return DB::table('mkt_dist_links')->where('distributor_partner_id', $subject)->where('product_id', $productId)->first()
            ?? throw MarketException::upstream('market', '分销链接生成失败，请重试');
    }

    // ---------------- 点击与归因 ----------------

    /** 按分销码找有效链接（码校验不过 / 不存在 / 停用 → null） */
    public static function activeLink(string $code): ?object
    {
        if (! Signer::validCode($code)) {
            return null;
        }

        return DB::table('mkt_dist_links')->where('code', $code)->where('status', 'ACTIVE')->first();
    }

    public function click(object $link, int $companyId, int $userId, string $visitor): void
    {
        $hash = hash('sha256', $companyId > 0 ? 'c:'.$companyId.':'.$userId : 'v:'.$visitor);
        $since = Clock::now()->subMinutes((int) config('market_distribution.click_dedupe_minutes', 10))->format('Y-m-d H:i:s');
        if (DB::table('mkt_dist_clicks')->where('link_id', $link->id)->where('visitor_hash', $hash)->where('created_at', '>=', $since)->exists()) {
            return;
        }
        DB::table('mkt_dist_clicks')->insert(['link_id' => $link->id, 'company_id' => $companyId ?: null, 'user_id' => $userId ?: null, 'visitor_hash' => $hash, 'created_at' => Clock::ts()]);
        DB::table('mkt_dist_links')->where('id', $link->id)->update(['clicks' => DB::raw('clicks + 1'), 'last_click_at' => Clock::ts(), 'updated_at' => now()]);
    }

    /**
     * 记归因（买家企业 + 商品，最后点击覆盖；不比已有的更新就不覆盖）。分销人自己的企业点自己的链接不记；卖家企业点自己商品的链接不记。
     *
     * @return array{attributed:bool, reason?:string}
     */
    public function attribute(object $link, int $companyId, int $userId, int $clickedTs, string $via): array
    {
        if ($companyId <= 0) {
            return ['attributed' => false, 'reason' => 'login_required'];
        }
        if ((int) $link->distributor_company_id === $companyId) {
            return ['attributed' => false, 'reason' => 'self'];
        }
        $owner = DB::table('mkt_products')->where('id', $link->product_id)->first(['owner_company_id']);
        if ($owner === null) {
            return ['attributed' => false, 'reason' => 'product_missing'];
        }
        // F3（E07 P2-13）：卖家企业经别人的分销链接买自己的商品不归因（刷单 + 佣金对倒）
        if ((int) $owner->owner_company_id > 0 && (int) $owner->owner_company_id === $companyId) {
            return ['attributed' => false, 'reason' => 'own_product'];
        }
        $clicked = Clock::now()->setTimestamp($clickedTs);
        $expires = $clicked->addDays((int) config('market_distribution.attribution_days', 30));
        $row = ['link_id' => $link->id, 'distributor_partner_id' => (int) $link->distributor_partner_id, 'user_id' => $userId, 'via' => $via,
            'clicked_at' => $clicked->format('Y-m-d H:i:s'), 'expires_at' => $expires->format('Y-m-d H:i:s'), 'updated_at' => now()];
        DB::transaction(function () use ($companyId, $link, $row) {
            $cur = DB::table('mkt_dist_attributions')->where('company_id', $companyId)->where('product_id', $link->product_id)->lockForUpdate()->first();
            if ($cur === null) {
                DB::table('mkt_dist_attributions')->insertOrIgnore($row + ['company_id' => $companyId, 'product_id' => (int) $link->product_id, 'created_at' => now()]);
            } elseif ((string) $cur->clicked_at <= $row['clicked_at']) {
                DB::table('mkt_dist_attributions')->where('id', $cur->id)->update($row);
            }
        });

        return ['attributed' => true];
    }

    /** 下单时：这家企业这件商品当前有效的归因 + 链接 */
    public static function currentAttribution(int $companyId, int $productId): ?array
    {
        $a = DB::table('mkt_dist_attributions')->where('company_id', $companyId)->where('product_id', $productId)->where('expires_at', '>', Clock::ts())->first();
        if ($a === null) {
            return null;
        }
        $link = DB::table('mkt_dist_links')->where('id', $a->link_id)->where('status', 'ACTIVE')->first();

        return $link === null ? null : ['attribution' => $a, 'link' => $link];
    }

    // ---------------- 下单快照 ----------------

    /** Orders::persist 挂点（同一事务）：下单请求体带 dist_token 时先换成归因，再写快照；出错不影响下单 */
    public function stampOrder(int $orderId, int $companyId, int $userId, string $kind): int
    {
        if (! self::enabled() || $kind !== 'NEW') {
            return 0;
        }
        try {
            if (! app()->runningInConsole() || app()->runningUnitTests()) {
                $token = (string) (request()->input('dist_token') ?? '');
                if ($token !== '') {
                    \App\Modules\Distribution\Http\Controllers\BuyerController::touchToken($this, $token, $companyId, $userId);
                }
            }

            return $this->stamp($orderId, $companyId, $kind);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('market.distribution.stamp_failed', ['order_id' => $orderId, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return 0;
        }
    }

    /** 只对普通购买（kind = NEW）生效；续费 / 加购 / 赠送 / 平台代建不归因 */
    public function stamp(int $orderId, int $companyId, string $kind): int
    {
        if (! self::enabled() || $kind !== 'NEW') {
            return 0;
        }
        $n = 0;
        foreach (DB::table('mkt_order_lines')->where('order_id', $orderId)->orderBy('line_no')->get() as $l) {
            if (! Settlement::isPartnerLine($l) || Settlement::basis($l) <= 0) {
                continue;
            }
            $cur = self::currentAttribution($companyId, (int) $l->product_id);
            if ($cur === null) {
                continue;
            }
            $link = $cur['link'];
            $dist = (int) $link->distributor_partner_id;
            if ($dist === (int) $l->owner_partner_id || (int) $link->distributor_company_id === $companyId) {
                continue; // 不能分销自己的商品；分销人自己买不返
            }
            $p = DB::table('mkt_products')->where('id', $l->product_id)->first();
            if ($p !== null && (int) $p->owner_company_id > 0 && (int) $p->owner_company_id === $companyId) {
                continue; // 卖家企业买自己的商品：不论经谁的链接都不返（F3，E07 P2-13）
            }
            $rate = $p !== null ? self::rateBp($p) : 0;
            if ($rate <= 0) {
                continue;
            }
            $n += DB::table('mkt_order_lines')->where('id', $l->id)->whereNull('distributor_partner_id')->update([
                'distributor_partner_id' => $dist, 'distributor_company_id' => (int) $link->distributor_company_id ?: null, 'dist_rate_bp' => $rate,
                'dist_link_id' => (int) $link->id, 'dist_clicked_at' => $cur['attribution']->clicked_at, 'updated_at' => now(),
            ]);
        }

        return $n;
    }

    /** Orders::billingBody 挂点：只在有值时带（MH1 追加字段，billing 再校验） */
    public static function billingFields(object $l): array
    {
        $out = [];
        $p = DB::table('mkt_products')->where('id', $l->product_id)->first(['product_type', 'template_subtype']);
        if ($p !== null) {
            $out['product_kind'] = strtoupper((string) $p->product_type).($p->template_subtype ? ':'.strtolower((string) $p->template_subtype) : '');
        }
        if ((int) ($l->distributor_partner_id ?? 0) > 0 && (int) ($l->dist_rate_bp ?? 0) > 0) {
            $out += ['distributor_partner_id' => (int) $l->distributor_partner_id, 'distributor_company_id' => $l->distributor_company_id !== null ? (int) $l->distributor_company_id : null,
                'dist_rate_bp' => (int) $l->dist_rate_bp];
        }

        return $out;
    }

    // ---------------- 统计 ----------------

    /** 已付款（不含待付 / 关闭）的分销订单行 */
    public static function paidLines()
    {
        return DB::table('mkt_order_lines as l')->join('mkt_orders as o', 'o.id', '=', 'l.order_id')
            ->whereNotNull('l.distributor_partner_id')->whereNotIn('o.status', ['PENDING_PAY', 'TRANSFER_REVIEW', 'CLOSED']);
    }

    /** @return array<string, int> */
    public static function stats(?int $subject = null, ?int $linkId = null, ?int $productId = null, ?string $from = null, ?string $to = null): array
    {
        $links = DB::table('mkt_dist_links')->when($subject, fn ($q) => $q->where('distributor_partner_id', $subject))->when($linkId, fn ($q) => $q->where('id', $linkId))
            ->when($productId, fn ($q) => $q->where('product_id', $productId))->pluck('id')->all();
        $clicks = DB::table('mkt_dist_clicks')->whereIn('link_id', $links ?: [0])
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))->when($to, fn ($q) => $q->where('created_at', '<', $to.' 23:59:59'))->count();
        $attr = DB::table('mkt_dist_attributions')->whereIn('link_id', $links ?: [0])
            ->when($from, fn ($q) => $q->where('clicked_at', '>=', $from))->when($to, fn ($q) => $q->where('clicked_at', '<', $to.' 23:59:59'))->count();
        $rows = self::paidLines()->whereIn('l.dist_link_id', $links ?: [0])
            ->when($from, fn ($q) => $q->where('o.paid_at', '>=', $from))->when($to, fn ($q) => $q->where('o.paid_at', '<', $to.' 23:59:59'))
            ->get(['l.pay_cents', 'l.platform_borne_cents', 'l.owner_partner_id', 'l.commission_bp', 'l.dist_rate_bp', 'l.refunded_cents', 'l.order_no']);
        $est = 0;
        foreach ($rows as $r) {
            $est += self::estimate(Settlement::basis($r), (int) $r->commission_bp, (int) $r->dist_rate_bp);
        }

        return ['clicks' => $clicks, 'attributions' => $attr, 'orders' => $rows->pluck('order_no')->unique()->count(), 'lines' => $rows->count(),
            'paid_cents' => (int) $rows->sum('pay_cents'), 'refunded_cents' => (int) $rows->sum('refunded_cents'), 'est_commission_cents' => $est];
    }
}
