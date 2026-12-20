<?php

namespace App\Modules\Core;

use App\Modules\Core\Contracts\DefaultListingGate;
use App\Modules\Core\Contracts\ListingGate;
use App\Modules\Core\Contracts\ListPricePricingResolver;
use App\Modules\Core\Contracts\NullPromotedListings;
use App\Modules\Core\Contracts\NullSellerWhitelist;
use App\Modules\Core\Contracts\NullSplitGateway;
use App\Modules\Core\Contracts\PricingResolver;
use App\Modules\Core\Contracts\PromotedListings;
use App\Modules\Core\Contracts\SellerWhitelist;
use App\Modules\Core\Contracts\SplitGateway;
use App\Modules\Core\Services\BillingClient;
use App\Modules\Core\Services\Features;
use App\Modules\Core\Services\GatewayClient;
use App\Modules\Core\Services\InstallerClient;
use App\Modules\Core\Services\Outbox;
use App\Modules\Core\Services\PartnerClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

/**
 * Core（MA）：契约 §4.2 默认实现用 bindIf 挂（MB / MS2 在自己的 ServiceProvider 里 bind 覆盖，模块按名字排序在 Core 之后注册）；
 * 注册 Outbox 外发处理器（各 kind 的 payload 形状见交接单）。
 */
final class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Features::class);
        $this->app->bindIf(PricingResolver::class, ListPricePricingResolver::class);
        $this->app->bindIf(ListingGate::class, DefaultListingGate::class);
        $this->app->bindIf(SellerWhitelist::class, NullSellerWhitelist::class);
        $this->app->bindIf(PromotedListings::class, NullPromotedListings::class);
        $this->app->bindIf(SplitGateway::class, NullSplitGateway::class);
    }

    public function boot(): void
    {
        // partner 评分 / 事件：{event_uid, type, payload}
        Outbox::handler('PARTNER_EVENT', static fn (array $p) => app(PartnerClient::class)->events([['event_uid' => $p['event_uid'], 'type' => $p['type'],
            'source' => 'market-service', 'occurred_at' => $p['occurred_at'] ?? now()->toIso8601String(), 'payload' => $p['payload'] ?? []]]));
        // P7 售后义务：{op: register, line_id, body} / {op: resolve, line_id, note}
        // F3（E07 P2-14）：partner 的退出义务只在身份「退出中（EXITING）」时才收登记（否则 409 STATE_CONFLICT「身份不在退出中」），
        // 原来每笔伙伴成交都去登记 → 每笔都失败重试 48 次，resolve 也跟着「义务还没登记成功」重试。现在：
        //   - register 遇到 409 STATE_CONFLICT = 身份正常、不需要登记，算处理完（不重试）；
        //   - resolve 时没有义务号：还有排队中的 register 就等它（重试），否则说明本来就没登记，算处理完；
        //   - 身份进入退出中时（partner 投 membership.paused），TradeListeners::partnerPaused 把还在售后期内的行补登记。
        Outbox::handler('PARTNER_OBLIGATION', static function (array $p) {
            $client = app(PartnerClient::class);
            if ($p['op'] === 'register') {
                try {
                    $res = $client->registerObligation($p['body']);
                } catch (\App\Support\MarketException $e) {
                    if ($e->status === 409 && $e->errorCode === 'STATE_CONFLICT') {
                        return;
                    }
                    throw $e;
                }
                if (! empty($res['id'])) {
                    DB::table('mkt_order_lines')->where('id', (int) $p['line_id'])->update(['obligation_id' => (int) $res['id'], 'updated_at' => now()]);
                    // 登记成功前行已经结束（售后期满 / 全额退款）→ 立即结清，免得卡住退出
                    $l = DB::table('mkt_order_lines')->where('id', (int) $p['line_id'])->first(['status']);
                    if ($l !== null && in_array($l->status, ['COMPLETED', 'REFUNDED', 'CLOSED'], true)) {
                        $client->resolveObligation((int) $res['id'], $l->status === 'REFUNDED' ? '已全额退款' : '售后期满');
                    }
                }

                return;
            }
            $l = DB::table('mkt_order_lines')->where('id', (int) $p['line_id'])->first(['obligation_id', 'order_no', 'line_no']);
            $oid = (int) ($l->obligation_id ?? 0);
            if ($oid <= 0) {
                $pendingRegister = $l !== null && DB::table('mkt_outbox')->where('kind', 'PARTNER_OBLIGATION')->where('status', 'PENDING')
                    ->where(fn ($q) => $q->where('dedupe_key', 'obl:'.$l->order_no.':'.$l->line_no)->orWhere('dedupe_key', 'like', 'oblx:%:'.$p['line_id']))->exists();
                if ($pendingRegister) {
                    throw new \RuntimeException('义务还没登记成功，稍后重试');
                }

                return; // 从没登记过（身份当时不在退出中），无需结清
            }
            $client->resolveObligation($oid, (string) ($p['note'] ?? ''));
        });
        // billing 结算明细：{op: items|hold|release|reverse, ...}
        Outbox::handler('BILLING_SETTLEMENT', static function (array $p) {
            $b = app(BillingClient::class);
            match ($p['op']) {
                'items' => $b->settlementItems($p['items']),
                'hold' => $b->settlementHold($p['body']),
                'release' => $b->settlementRelease($p['body']),
                'reverse' => $b->settlementReverse($p['body']),
                'compensation_recover' => $b->compensationRecover($p['body']),
                default => throw new \RuntimeException('未知结算操作 '.$p['op']),
            };
        });
        Outbox::handler('GATEWAY_CACHE_BUST', static fn (array $p) => app(GatewayClient::class)->cacheBust((int) $p['company_id']));
        // installer 任务（license_enforce / uninstall 等）：payload = createTask body
        Outbox::handler('INSTALLER_TASK', static fn (array $p) => app(InstallerClient::class)->createTask($p));
    }
}
