<?php

namespace App\Modules\SiteItems\Http\Controllers;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\SiteItems\Services\KitSubmissions;
use App\Modules\SiteItems\Services\KitSync;
use App\Modules\SiteItems\Services\SiteCatalog;
use App\Modules\SiteItems\Services\SiteLicenses;
use App\Modules\SiteItems\Services\SitePackages;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\Response;

/**
 * 内部口（X-Market-Internal-Token，网关不对外转发 /api/v1/internal/market/**）：
 *   GET site-licenses?company_id=&product_code=?     企业的官网素材授权（契约 29 J4，给 site-service 渲染 / 发布前校验）
 *   GET site-packages/{versionId}?company_id=         过审版本的素材包 zip（site-service 安装到站点 / 试穿预览用）
 *   POST site-items/submit                            Q2 工作台提交上架（Q2-包格式 §7.3，见 KitSubmissions）
 *   GET  site-items?subtype=&q=&page=&size=&owner=    Q5 浏览列表（在售，见 SiteCatalog）
 *   GET  site-items/kit-status?kit_version_ids=1,2    Q2 版本在市场侧的状态（回写的兜底查询，见 KitSync）
 *        site-packages 放行条件（任一）：企业持有该商品能用的授权；商品对买家可见（在售 / 暂停，试穿）；企业是商品主人。审核中 / 草稿版本一律不出。
 */
final class InternalSiteItemsController extends Controller
{
    public function submit(Request $r, KitSubmissions $subs, AuditLogger $audit): JsonResponse
    {
        $b = $r->validate([
            'partner_id' => 'required|integer|min:1', 'company_id' => 'required|integer|min:1', 'user_id' => 'required|integer|min:1',
            'kit_version_id' => 'required|integer|min:1', 'kind' => 'required|in:theme,section', 'key' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{1,29}$/'],
            'installed_key' => 'required|string|max:64', 'version' => ['required', 'string', 'regex:/^\d{1,3}\.\d{1,3}\.\d{1,3}$/'],
            'name' => 'nullable|string|max:60', 'description' => 'nullable|string|max:500', 'category' => 'nullable|string|max:20', 'tags' => 'nullable|array|max:5',
            'sha256' => ['required', 'string', 'regex:/^[A-Fa-f0-9]{64}$/'], 'bytes' => 'nullable|integer|min:0', 'meta' => 'nullable|array', 'note' => 'nullable|string|max:500',
        ]);
        $res = $subs->submit($b);
        $audit->log($r, 'site_item.kit.submit', 'product', $res['product_id'], null, ['kit_version_id' => (int) $b['kit_version_id'], 'partner_id' => (int) $b['partner_id'],
            'version_id' => $res['version_id'], 'review_id' => $res['review_id'], 'status' => $res['status'], 'sha256' => $b['sha256']]);

        return Api::ok($res);
    }

    public function browse(Request $r, SiteCatalog $catalog): JsonResponse
    {
        $b = $r->validate(['subtype' => 'nullable|in:site_theme,site_section', 'q' => 'nullable|string|max:40', 'page' => 'nullable|integer|min:1|max:1000',
            'size' => 'nullable|integer|min:1|max:100', 'owner' => 'nullable|in:platform,partner']);

        return Api::ok($catalog->browse($b));
    }

    public function kitStatus(Request $r, KitSync $sync): JsonResponse
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $r->query('kit_version_ids', ''))), fn ($v) => $v > 0))), 0, 200);
        if ($ids === []) {
            throw MarketException::validation(['kit_version_ids' => ['逗号分隔的 Q2 版本 id']]);
        }

        return Api::ok(['items' => $sync->statusFor($ids)]);
    }

    public function __construct(private readonly SiteLicenses $licenses, private readonly SitePackages $packages, private readonly Catalog $catalog) {}

    public function licenses(Request $r): JsonResponse
    {
        $b = $r->validate(['company_id' => 'required|integer|min:1', 'product_code' => 'nullable|string|max:128']);

        return Api::ok($this->licenses->forCompany((int) $b['company_id'], $b['product_code'] ?? null));
    }

    public function package(Request $r, int $versionId): Response
    {
        $b = $r->validate(['company_id' => 'required|integer|min:1']);
        $row = $this->packages->forVersion($versionId) ?? throw MarketException::notFound('素材包不存在');
        $v = $this->catalog->version($versionId);
        $p = $this->catalog->product((int) $row->product_id);
        if ($v === null || $p === null || ! in_array($v['review_status'], ['RELEASED', 'SUPERSEDED', 'YANKED'], true)) {
            throw MarketException::notFound('素材包不存在');
        }
        $cid = (int) $b['company_id'];
        $items = collect($this->licenses->forCompany($cid, (string) $p['code'])['items']);
        $licensed = $items->contains(fn ($i) => $i['valid']);
        // 召回的版本：只给召回前就有授权的企业（站点可能已在用），不再给别人试穿或新装
        if ($v['review_status'] === 'YANKED' && ! $items->contains(fn ($i) => $i['valid'] && $i['item_key'] === $row->site_key)) {
            throw MarketException::notFound('素材包不存在');
        }
        if (! $licensed && ! in_array($p['status'], ProductStateMachine::VISIBLE, true) && (int) $p['owner_company_id'] !== $cid) {
            throw MarketException::licenseNotFound();
        }
        $bytes = $this->packages->bytes($row);

        return response($bytes, 200, ['Content-Type' => 'application/zip', 'X-Package-Sha256' => (string) $row->sha256, 'X-Site-Key' => (string) $row->site_key,
            'X-Licensed' => $licensed ? '1' : '0', 'Content-Disposition' => 'attachment; filename="'.$row->site_key.'-'.$v['version'].'.zip"', 'X-Content-Type-Options' => 'nosniff']);
    }
}
