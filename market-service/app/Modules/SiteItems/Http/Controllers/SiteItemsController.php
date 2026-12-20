<?php

namespace App\Modules\SiteItems\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\SiteItems\Services\KitClient;
use App\Modules\SiteItems\Services\SiteLicenses;
use App\Modules\SiteItems\Services\SitePackages;
use App\Modules\SiteItems\Support\SiteTypes;
use App\Support\Api;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * 企业端（客户端市场）官网素材商品详情补充（契约 29 §1 Q1「商品详情页对这两类显示在线预览与适用于你的官网」）：
 *   GET site-items/{code}              素材元数据（主题 / 区块、适配主题、变体、截图数）+ 本企业授权状态（适用判断由前端结合 GET /api/v1/website/site 的当前主题做）
 *   GET site-items/{code}/shots/{n}    截图（只出当前上架版本、manifest 清单里的图片，按文件头定类型）
 *   GET site-items/{code}/preview      fixture × 适配的官方主题 × 电脑 / 手机 预览（Q2 渲染，按包 sha 缓存 10 分钟）
 * 只对买家可见的商品（ON_SALE / PAUSED）开放，其余一律 404。
 */
final class SiteItemsController extends Controller
{
    public function __construct(private readonly Catalog $catalog, private readonly SitePackages $packages, private readonly SiteLicenses $licenses, private readonly KitClient $kit) {}

    public function show(Request $r, string $code): JsonResponse
    {
        [$p, $row] = $this->visible($code);
        $lic = $this->licenses->forCompany(Ctx::companyId($r), (string) $p['code'])['items'][0] ?? null;
        $official = (int) $p['owner_partner_id'] === 0;
        $free = $official && collect($this->catalog->skus((int) $p['id'], null, true))->every(fn ($s) => (int) $s['list_price_cents'] === 0);

        return Api::ok(['product' => ['id' => (int) $p['id'], 'code' => $p['code'], 'title' => $p['title'], 'subtype' => $p['template_subtype'], 'kind' => SiteTypes::kindOf((string) $p['template_subtype']),
            'owner' => SiteTypes::owner((int) $p['owner_partner_id'])], 'package' => $row ? $this->packages->shape((int) $row->id, false) : null,
            'license' => $lic ? array_intersect_key($lic, array_flip(['license_id', 'license_no', 'type', 'state', 'valid', 'expires_at', 'latest_version'])) : null,
            'official_free' => $free, 'needs_feature' => 'f_website']);
    }

    public function shot(string $code, int $n): Response
    {
        [, $row] = $this->visible($code);
        if ($row === null) {
            throw MarketException::notFound('截图不存在');
        }
        [$mime, $data] = $this->packages->screenshot($row, $n);

        return self::image($mime, $data);
    }

    public function preview(Request $r, string $code): JsonResponse
    {
        [$p, $row] = $this->visible($code);
        if ($row === null || $row->builtin === '1') {
            return Api::ok(['builtin' => $row !== null, 'theme_key' => $row?->site_key, 'source' => 'builtin', 'items' => []]);
        }

        return Api::ok(self::cachedPreview($this->packages, $this->kit, $row, $r->query('device')));
    }

    /** 预览：适配主题里的官方主题（* = 三套全部）× 电脑 / 手机；按 sha 缓存（同一个包结果不变） */
    public static function cachedPreview(SitePackages $packages, KitClient $kit, object $row, mixed $device = null): array
    {
        $official = (array) config('market_site_items.official_themes', []);
        $themes = Clock::decode($row->themes);
        $use = $row->kind === 'theme' ? [$row->site_key] : (in_array('*', $themes, true) ? $official : (array_values(array_intersect($official, $themes)) ?: $official));
        $devices = in_array($device, ['desktop', 'mobile'], true) ? [$device] : ['desktop', 'mobile'];
        $key = 'mks:pv:'.$row->sha256.':'.md5(implode(',', $use).'|'.implode(',', $devices));
        $res = Cache::get($key);
        if (! is_array($res)) {
            // 主题包的预览：Q2 按包本身渲染（themes 传包自己的 site_key 仅作标注）；区块包：在官方主题下各渲染一次
            $res = $kit->preview((string) $row->kind, $packages->bytes($row), $use, $devices);
            if ($res['source'] === 'remote') {
                Cache::put($key, $res, (int) config('market_site_items.preview_cache_seconds', 600));
            }
        }

        return ['builtin' => false, 'source' => $res['source'], 'items' => $res['items'], 'themes' => $use];
    }

    public static function image(string $mime, string $data): Response
    {
        return response($data, 200, ['Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=600', 'Content-Disposition' => 'inline']);
    }

    /** @return array{0: array, 1: ?object} */
    private function visible(string $code): array
    {
        $id = \Illuminate\Support\Facades\DB::table('mkt_products')->where('code', $code)->value('id');
        $p = $id ? $this->catalog->product((int) $id) : null;
        if ($p === null || ! SiteTypes::handles($p) || ! in_array($p['status'], ProductStateMachine::VISIBLE, true)) {
            throw MarketException::productNotFound();
        }

        return [$p, $this->packages->current($p)];
    }
}
