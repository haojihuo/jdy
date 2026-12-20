<?php

namespace App\Http\Middleware;

use App\Modules\Core\Services\BillingClient;
use App\Modules\Core\Services\Features;
use App\Modules\Core\Services\SellerContext;
use App\Support\MarketException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * 契约 §4.1 market.context：放在 gateway.token 之后。
 *   1. 委托会话（带 X-Delegate-Id）访问 /api/v1/market/** 一律 403 DELEGATE_FORBIDDEN（MZ15：不能替客户买、装、退）；
 *   2. MARKET_ENABLED 关闭：企业 / 伙伴端整个市场 403 FEATURE_DISABLED {feature:'market'}；平台端照常（上线前要先建类目、上架自营商品）；
 *   3. 企业内权限、伙伴卖家上下文**懒加载**（用到才查）：MarketContext::isFinance / requireFinance / seller / requireSeller。
 */
class MarketContext
{
    public function __construct(private readonly Features $features) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->attributes->get('delegate_id')) {
            throw MarketException::delegateForbidden();
        }
        $isAdminPath = $request->is('api/v1/market/admin', 'api/v1/market/admin/*');
        if (! $isAdminPath && ! $this->features->on('market')) {
            throw MarketException::featureDisabled('market');
        }

        return $next($request);
    }

    public static function companyId(Request $r): int
    {
        return (int) $r->attributes->get('company_id', 0);
    }

    public static function userId(Request $r): int
    {
        return (int) ($r->attributes->get('real_user_id') ?: $r->attributes->get('user_id', 0));
    }

    public static function role(Request $r): string
    {
        return (string) $r->attributes->get('role', 'member');
    }

    public static function isSuper(Request $r): bool
    {
        return self::role($r) === 'super_admin';
    }

    /** 财务权限（10 D8）：超管一定有；企业管理员问 billing 的财务管理员名单（缓存 60 秒）；成员没有 */
    public static function isFinance(Request $r): bool
    {
        if ($r->attributes->has('market_finance')) {
            return (bool) $r->attributes->get('market_finance');
        }
        $role = self::role($r);
        $v = $role === 'super_admin';
        if (! $v && $role === 'admin') {
            $cid = self::companyId($r);
            $uid = self::userId($r);
            // billing 不存角色：把网关头 X-Company-Role 原样带过去（MH.md §6.1）
            $v = (bool) Cache::remember('mkt:fin:'.$cid.':'.$uid.':'.$role, (int) config('market.finance_cache_seconds', 60),
                fn () => app(BillingClient::class)->isFinance($cid, $uid, $role));
        }
        $r->attributes->set('market_finance', $v);

        return $v;
    }

    public static function requireFinance(Request $r): void
    {
        if (! self::isFinance($r)) {
            throw MarketException::staffForbidden('需要财务权限（企业超管或指定的财务管理员）才能下单、续费或申请售后；成员可以「申请采购」');
        }
    }

    public static function requireSuper(Request $r): void
    {
        if (! self::isSuper($r)) {
            throw MarketException::staffForbidden('只有企业超级管理员能做这个操作');
        }
    }

    /** 管理员及以上（安装到「该系统可设计的管理员」由 installer 预检再核） */
    public static function requireAdmin(Request $r): void
    {
        if (! in_array(self::role($r), ['super_admin', 'admin'], true)) {
            throw MarketException::staffForbidden('只有企业管理员能做这个操作');
        }
    }

    /**
     * 当前企业的卖家上下文（MB 的 partner 内部口 seller-context，缓存 60 秒）；不是伙伴为 null。
     * 伙伴身份只由 X-Company-Id 推导，**不收前端传的伙伴 id**（契约 §4.3）。
     */
    public static function seller(Request $r): ?array
    {
        if (! $r->attributes->has('market_seller')) {
            $r->attributes->set('market_seller', app(SellerContext::class)->forCompany(self::companyId($r), self::userId($r)));
        }

        return $r->attributes->get('market_seller');
    }

    /**
     * 伙伴端：必须是伙伴，且当前用户至少有其中一个团队角色（M2 §1.3：owner / partner_admin / product_ops / finance / sales / engineer；
     * owner 视为全部）。没有角色清单时只要求是伙伴。
     *
     * @return array<string, mixed>
     */
    public static function requireSeller(Request $r, string ...$roles): array
    {
        $s = self::seller($r);
        if (! is_array($s) || (int) ($s['subject_id'] ?? 0) <= 0) {
            throw new MarketException('PARTNER_NOT_FOUND', '当前企业不是合作伙伴', 404);
        }
        if ($roles !== []) {
            $have = array_map('strtolower', (array) ($s['team_roles'] ?? []));
            if (self::isSuper($r)) {
                $have[] = 'owner';
            }
            if (! in_array('owner', $have, true) && array_intersect(array_map('strtolower', $roles), $have) === []) {
                throw MarketException::staffForbidden('伙伴团队角色不够');
            }
        }

        return $s;
    }
}
