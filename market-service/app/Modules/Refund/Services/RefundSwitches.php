<?php

namespace App\Modules\Refund\Services;

use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 每类退款的开关（契约 69 §4），存 mkt_settings 的 refund_switch.<分类>；没有、认不出、读不到都按下面的默认值。
 * 只管「新申请」：退款单、售后单建好以后不再看开关。规则生效前付款的订单照旧规则。
 */
final class RefundSwitches
{
    /** 分类 => [默认, 名称, 关了以后怎么办] */
    public const CATEGORIES = [
        'install_failed' => [true, '安装失败', 'support'],
        'unavailable' => [true, '没装成过，商品已不能安装', 'support'],
        'unused' => [false, '没安装', 'support'],
        'bundle_partial' => [false, '组合里退一部分', 'support'],
        'managed_no_reason' => [false, '装后 7 天无理由', 'repair'],
        'quality' => [false, '质量问题退款', 'repair'],
        'sub_cancel' => [false, '年付中途退订', 'support'],
        'aftersale_timeout_agree' => [false, '48 小时没人理就算同意', 'support'],
        'service_not_started' => [true, '人工服务没开工', 'support'],
        'service_terminate' => [false, '人工服务开工后终止退款', 'support'],
        'service_manday' => [true, '人天用少了退差额', 'support'],
        'promo_late' => [true, '推广费付晚了', 'support'],
        'promo_reject' => [true, '平台驳回推广', 'support'],
        'compensation' => [false, '先行赔付', 'support'],
    ];

    public const LOCKED = ['install_failed', 'unavailable'];

    /** 售后类型 => 分类 */
    public const KINDS = ['INSTALL_FAILED' => 'install_failed', 'UNAVAILABLE' => 'unavailable', 'UNUSED_REFUND' => 'unused', 'BUNDLE_PARTIAL' => 'bundle_partial', 'MANAGED_NO_REASON' => 'managed_no_reason',
        'QUALITY' => 'quality', 'SUB_CANCEL' => 'sub_cancel'];

    /** 不受开关管，但也要写明分类的 */
    public const ALWAYS = ['special'];

    public static function on(string $category): bool
    {
        $def = self::CATEGORIES[$category] ?? throw new \LogicException('没有这个退款分类：'.$category);
        if (in_array($category, self::LOCKED, true)) {
            return true;
        }

        return match (DB::table('mkt_settings')->where('key', 'refund_switch.'.$category)->value('value')) {
            'on' => true, 'off' => false, default => $def[0],
        };
    }

    /** $since：这张订单的付款时间，或售后单 / 工单的建立时间；在规则生效之前的按旧规则（= 都能退） */
    public static function allowed(string $category, ?string $since = null): bool
    {
        return self::on($category) || self::isOld($since);
    }

    public static function isOld(?string $since): bool
    {
        $at = $since !== null ? DB::table('mkt_settings')->where('key', 'refund_rules.effective_at')->value('value') : null;
        $a = Clock::parse($at ?: null);
        $s = Clock::parse($since);

        return $a !== null && $s !== null && $s < $a;
    }

    public static function assert(string $category, ?string $since = null, ?string $message = null): void
    {
        if (! self::allowed($category, $since)) {
            throw self::closed($category, $message);
        }
    }

    public static function closed(string $category, ?string $message = null): MarketException
    {
        return new MarketException('REFUND_CLOSED', $message ?? '这类退款暂未开放，可以报修或联系平台客服', 403, ['category' => $category, 'next' => self::CATEGORIES[$category][2] ?? 'support']);
    }

    /** 防止以后新加的退款入口忘了接开关 */
    public static function assertKnown(string $category): void
    {
        if (! isset(self::CATEGORIES[$category]) && ! in_array($category, self::ALWAYS, true)) {
            throw new \LogicException('退款必须写明分类：'.$category);
        }
    }

    public static function all(): array
    {
        $rows = DB::table('mkt_settings')->where('key', 'like', 'refund_switch.%')->get()->keyBy('key');
        $out = [];
        foreach (self::CATEGORIES as $k => [$def, $name, $next]) {
            $out[] = ['category' => $k, 'name' => $name, 'on' => self::on($k), 'default' => $def, 'locked' => in_array($k, self::LOCKED, true), 'next' => $next, 'updated_at' => $rows['refund_switch.'.$k]->updated_at ?? null];
        }

        return $out;
    }

    /** 双人审批通过后执行。$from = 发起时的值，和现在不一样就不改 */
    public static function apply(string $category, bool $from, bool $to): array
    {
        if (! isset(self::CATEGORIES[$category]) || in_array($category, self::LOCKED, true)) {
            throw MarketException::validation(['category' => ['这个开关不能改']]);
        }

        return DB::transaction(static function () use ($category, $from, $to): array {
            DB::table('mkt_settings')->insertOrIgnore(['key' => 'refund_switch.'.$category, 'value' => null, 'updated_at' => now()]);
            DB::table('mkt_settings')->where('key', 'refund_switch.'.$category)->lockForUpdate()->first();
            if (self::on($category) !== $from) {
                throw MarketException::stateConflict('CHANGED', [], '发起以后开关已经被改过，请驳回后重新发起');
            }
            DB::table('mkt_settings')->where('key', 'refund_switch.'.$category)->update(['value' => $to ? 'on' : 'off', 'updated_at' => now()]);

            return ['category' => $category, 'on' => $to];
        });
    }
}
