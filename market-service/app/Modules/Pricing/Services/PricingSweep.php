<?php

namespace App\Modules\Pricing\Services;

use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Core\Services\Notifier;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 规则生效与越界处理（M2 §2.5、§4.3）：
 *   1. SCHEDULED 到点 → ACTIVE（同 code 旧版本 RETIRED）；ACTIVE 过了 effective_to → RETIRED；
 *   2. 扫伙伴在售 / 暂停商品：SKU 价格不再符合当前规则 → price_status = NEEDS_ADJUST 并通知主人（宽限 grace_days，默认 14）；
 *      宽限期满仍未改 → PAUSED（可见不可买，经 ProductStateMachine）；改好了 → OK，因价格暂停的恢复 ON_SALE。
 * price_status 是 MA 为 MB 预留的列（不是状态机管的 status），这里直接写。
 */
final class PricingSweep
{
    public const DEFAULT_GRACE_DAYS = 14;

    public function __construct(private readonly RuleStore $rules, private readonly PricingEngine $engine, private readonly PolicyResolver $resolver,
        private readonly ProductStateMachine $sm, private readonly Notifier $notifier) {}

    public function run(): array
    {
        PolicyResolver::flush();
        $switched = $this->rules->activateDue();
        $stats = ['rules_switched' => $switched, 'flagged' => 0, 'paused' => 0, 'restored' => 0];
        $grace = $this->graceDays();
        foreach (DB::table('mkt_products')->where('owner_partner_id', '>', 0)->whereIn('status', ['ON_SALE', 'PAUSED'])->orderBy('id')->cursor() as $p) {
            try {
                $errors = $this->errorsFor((array) $p);
            } catch (MarketException $e) {
                Log::info('pricing_sweep.skip', ['product_id' => $p->id, 'error' => $e->getMessage()]);

                continue;
            }
            $state = DB::table('mkp_adjust_states')->where('product_id', $p->id)->first();
            if ($errors !== []) {
                if ($state === null) {
                    DB::table('mkp_adjust_states')->insert(['product_id' => $p->id, 'since' => Clock::ts(), 'grace_days' => $grace, 'errors' => Clock::json($errors), 'created_at' => now(), 'updated_at' => now()]);
                    DB::table('mkt_products')->where('id', $p->id)->update(['price_status' => 'NEEDS_ADJUST', 'updated_at' => now()]);
                    $this->notifier->notify('market.price.needs_adjust', [['company_id' => (int) $p->owner_company_id, 'role' => 'SUPER_ADMIN']], [
                        'title' => '定价规则变更：「'.$p->title.'」价格需要调整', 'content' => '请在 '.$grace.' 天内按新规则调整价格，逾期将暂停销售',
                        'link' => '/partner-center/pricing', 'ref' => 'pna:'.$p->id]);
                    $stats['flagged']++;
                } elseif ($p->status === 'ON_SALE' && Clock::parse((string) $state->since)?->addDays((int) $state->grace_days) <= Clock::now()) {
                    if (! $this->move((int) $p->id, 'PAUSED', '价格不符合定价规则，宽限期已满')) {
                        continue;
                    }
                    DB::table('mkp_adjust_states')->where('product_id', $p->id)->update(['paused_by_price' => true, 'updated_at' => now()]);
                    $stats['paused']++;
                }

                continue;
            }
            if ($state !== null || $p->price_status !== 'OK') {
                DB::table('mkt_products')->where('id', $p->id)->update(['price_status' => 'OK', 'updated_at' => now()]);
                if ($state !== null && $state->paused_by_price && $p->status === 'PAUSED') {
                    if (! $this->move((int) $p->id, 'ON_SALE', '价格已调整到规则范围内')) {
                        continue; // 平台限制销售等原因上不去：留着 mkp_adjust_states，下一轮再试（契约 61 §1.3）
                    }
                    $stats['restored']++;
                }
                DB::table('mkp_adjust_states')->where('product_id', $p->id)->delete();
            }
        }

        return $stats;
    }

    /** 一个商品转不动不能中断整批 */
    private function move(int $id, string $to, string $why): bool
    {
        try {
            $this->sm->transition($id, $to, $why, null, ['price' => true]);

            return true;
        } catch (MarketException $e) {
            Log::info('pricing_sweep.move_skip', ['product_id' => $id, 'to' => $to, 'code' => $e->errorCode, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** @return list<array> */
    public function errorsFor(array $p): array
    {
        $policy = $this->resolver->resolve($this->engine->contextFor($p, null, false))['policy'];
        $errors = [];
        foreach (DB::table('mkt_skus')->where('product_id', $p['id'])->where('status', 'ACTIVE')->whereNull('private_company_id')->get() as $s) {
            foreach ($this->engine->skuErrors((array) $s, $policy, (string) $p['product_type']) as $e) {
                $errors[] = $e + ['sku_id' => (int) $s->id];
            }
        }

        return $errors;
    }

    private function graceDays(): int
    {
        $g = DB::table('mkp_price_rules')->where('status', 'ACTIVE')->whereNotNull('grace_days')->min('grace_days');

        return $g !== null ? (int) $g : self::DEFAULT_GRACE_DAYS;
    }
}
