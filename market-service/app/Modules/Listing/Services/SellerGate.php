<?php

namespace App\Modules\Listing\Services;

use App\Modules\Core\Contracts\ListingGate;
use App\Modules\Core\Services\Features;
use App\Modules\Core\Services\SellerContext;
use App\Support\MarketException;

/**
 * 上架四道闸门（M2 §1.1，契约 §4.2 ListingGate 的 MB 实现）。数据全部来自 partner P1 seller-context，market 只做判断。
 *   action：create（新建草稿）/ edit（改资料、打包）/ submit（提审）/ publish（上架、重新上架）/ maintain（维护已上架：下架、回复评价）
 *   ① 状态：要有 ACTIVE 身份且没有 PLATFORM_FROZEN / ARREARS / EXPELLED / QUALIFICATION_EXPIRED；只有 GRACE 身份时只能 maintain / edit
 *   ② 能力：软件类要 CAP_LIST_SOFTWARE；服务要 CAP_LIST_SERVICE（且开关 service_products 开）
 *   K1：在白名单里；K13：标准档（年费 0）不能提审 / 上架
 *   ④ 保证金：shortfall 时不能提审 / 上架（草稿不受限）；类目与按商品类型的保证金下限在提审时由 Listings 按规则再判
 * 返回 {ok, code?, data:{reason, subject_id, membership_id, level}}；平台企业直接放行（自营）。
 */
final class SellerGate implements ListingGate
{
    public const RESTRICT = ['PLATFORM_FROZEN', 'ARREARS', 'EXPELLED', 'QUALIFICATION_EXPIRED'];

    public const SOFTWARE = ['APP_SYSTEM', 'TEMPLATE', 'AI_TOOL', 'ADDON', 'BUNDLE'];

    public function __construct(private readonly SellerContext $sellers, private readonly Whitelist $whitelist, private readonly Features $features) {}

    public function check(int $companyId, int $userId, string $productType, string $action): array
    {
        if (in_array($companyId, (array) config('market.platform_company_ids', []), true)) {
            return ['ok' => true, 'data' => ['subject_id' => 0, 'platform' => true]];
        }
        if (! $this->features->on('partner_listing')) {
            return ['ok' => false, 'code' => 'FEATURE_DISABLED', 'data' => ['feature' => Features::key('partner_listing')]];
        }
        $s = $this->sellers->forCompany($companyId, $userId);
        if ($s === null) {
            return self::deny('PARTNER_NOT_ACTIVE', ['detail' => 'NOT_PARTNER']);
        }

        return $this->checkSeller($s, $productType, $action);
    }

    public function checkSeller(array $s, string $productType, string $action): array
    {
        $sid = (int) $s['subject_id'];
        if (! $this->whitelist->contains($sid)) {
            return self::deny('NOT_WHITELISTED', ['subject_id' => $sid]);
        }
        $caps = $productType === 'SERVICE' ? ['CAP_LIST_SERVICE'] : ['CAP_LIST_SOFTWARE'];
        $live = [];
        $restricted = [];
        foreach ((array) ($s['memberships'] ?? []) as $m) {
            $mcaps = (array) ($m['capabilities'] ?? $m['effective_capabilities'] ?? []);
            if (array_intersect($caps, $mcaps) === []) {
                continue;
            }
            $flags = array_values(array_intersect((array) ($m['flags'] ?? []), self::RESTRICT));
            if ($flags !== []) {
                $restricted = array_merge($restricted, $flags);

                continue;
            }
            if (in_array($m['status'] ?? '', ['ACTIVE', 'GRACE'], true)) {
                $live[] = $m;
            }
        }
        if ($live === []) {
            $hasCap = false;
            foreach ((array) ($s['memberships'] ?? []) as $m) {
                $hasCap = $hasCap || array_intersect($caps, (array) ($m['capabilities'] ?? $m['effective_capabilities'] ?? [])) !== [];
            }
            if (! $hasCap) {
                return self::deny('CAPABILITY_MISSING', ['required' => $caps]);
            }

            return $restricted !== [] ? self::deny('PARTNER_RESTRICTED', ['flags' => array_values(array_unique($restricted))]) : self::deny('PARTNER_NOT_ACTIVE', []);
        }
        if ($productType === 'SERVICE' && ! $this->features->on('service_products')) {
            return ['ok' => false, 'code' => 'FEATURE_DISABLED', 'data' => ['feature' => Features::key('service_products')]];
        }
        usort($live, fn ($a, $b) => [($b['status'] ?? '') === 'ACTIVE', (int) ($b['tier_rank'] ?? 0)] <=> [($a['status'] ?? '') === 'ACTIVE', (int) ($a['tier_rank'] ?? 0)]);
        $m = $live[0];
        if (($m['status'] ?? '') !== 'ACTIVE' && ! in_array($action, ['maintain', 'edit'], true)) {
            return self::deny('PARTNER_NOT_ACTIVE', ['detail' => 'GRACE_MAINTAIN_ONLY']);
        }
        $level = (string) ($m['level'] ?? '');
        if (in_array($action, ['submit', 'publish'], true) && ((int) ($m['tier_rank'] ?? 0) < 2 || $level === 'STANDARD')) {
            return self::deny('PARTNER_NOT_ACTIVE', ['detail' => 'LEVEL_TOO_LOW', 'level' => $level]); // K13：认证档起
        }
        if (in_array($action, ['submit', 'publish'], true) && ! empty($s['deposit']['shortfall'])) {
            return self::deny('DEPOSIT_SHORTFALL', ['deposit' => $s['deposit']]);
        }

        return ['ok' => true, 'data' => ['subject_id' => $sid, 'membership_id' => (int) $m['id'], 'level' => $level, 'tier_rank' => (int) ($m['tier_rank'] ?? 0)]];
    }

    /** 不通过就抛 LISTING_FORBIDDEN / FEATURE_DISABLED */
    public static function assert(array $res): array
    {
        if (! $res['ok']) {
            $code = $res['code'] ?? 'LISTING_FORBIDDEN';
            if ($code === 'FEATURE_DISABLED') {
                throw MarketException::featureDisabled((string) ($res['data']['feature'] ?? ''));
            }
            throw new MarketException($code, self::message((string) ($res['data']['reason'] ?? '')), 403, $res['data'] ?? null);
        }

        return $res['data'] ?? [];
    }

    private static function deny(string $reason, array $data): array
    {
        return ['ok' => false, 'code' => 'LISTING_FORBIDDEN', 'data' => ['reason' => $reason] + $data];
    }

    private static function message(string $reason): string
    {
        return match ($reason) {
            'NOT_WHITELISTED' => '应用市场目前是邀请制，贵企业还不在上架白名单里',
            'PARTNER_RESTRICTED' => '伙伴身份有限制标记（冻结 / 欠款 / 清退 / 资质过期），暂时不能上架',
            'CAPABILITY_MISSING' => '当前伙伴身份没有上架这类商品的能力',
            'CATEGORY_NOT_AUTHORIZED' => '类目不在贵企业的主营类目白名单里',
            'DEPOSIT_SHORTFALL' => '保证金不足，可以保存草稿，补足后才能提审 / 上架',
            default => '当前伙伴身份不能做这个操作（需要认证档及以上的正常身份）',
        };
    }
}
