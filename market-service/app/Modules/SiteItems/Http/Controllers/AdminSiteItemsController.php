<?php

namespace App\Modules\SiteItems\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Catalog\Services\Catalog;
use App\Modules\Listing\Services\ReviewPipeline;
use App\Modules\SiteItems\Services\KitClient;
use App\Modules\SiteItems\Services\SitePackages;
use App\Modules\SiteItems\Support\SiteTypes;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * 平台端（契约 29 Q1「审核页加官网素材预览」）。路径挂在现有前缀下，网关权限点沿用（不改 jdy2_ops_perm）：
 *   GET  reviews/{id}/site-item                      审核单对应的素材包：元数据、自动检查报告、预览（三套官方主题 × 电脑 / 手机）  → ops:market:review:view
 *   GET  reviews/{id}/site-shots/{n}                 截图                                                                                → ops:market:review:view
 *   POST listing/site-items/products/{id}/package    平台自营官网素材上传包（收费官方主题 / 区块以包形式上架时用）                    → ops:market:listing:edit
 * 通过 / 驳回 / 重跑仍用现有 reviews/{id}/{approve, reject, rerun}（双人：提审人不能自审）。
 */
final class AdminSiteItemsController extends Controller
{
    public function __construct(private readonly SitePackages $packages, private readonly ReviewPipeline $pipeline, private readonly KitClient $kit, private readonly Catalog $catalog,
        private readonly AuditLogger $audit) {}

    public function reviewItem(Request $r, int $id): JsonResponse
    {
        $rv = $this->pipeline->shape($id);
        $row = $rv['version_id'] ? $this->packages->forVersion((int) $rv['version_id']) : null;
        if ($row === null) {
            throw MarketException::notFound('这个审核单不是官网素材');
        }
        $out = ['review' => array_intersect_key($rv, array_flip(['id', 'review_no', 'stage', 'status', 'flags', 'level'])), 'package' => $this->packages->shape((int) $row->id),
            'official_themes' => (array) config('market_site_items.official_themes', [])];
        $prev = DB::table('mks_site_packages as s')->join('mkt_product_versions as v', 'v.id', '=', 's.version_id')->where('s.product_id', $row->product_id)
            ->where('s.id', '<>', $row->id)->whereIn('v.review_status', ['RELEASED', 'SUPERSEDED'])->orderByDesc('v.version_no')->first(['s.id', 'v.version']);
        $out['previous'] = $prev ? ['package_id' => (int) $prev->id, 'version' => $prev->version] : null;
        if ($r->boolean('preview', true) && $row->builtin !== '1') {
            try {
                $out['preview'] = SiteItemsController::cachedPreview($this->packages, $this->kit, $row, $r->query('device'));
            } catch (MarketException $e) {
                $out['preview'] = ['source' => 'error', 'items' => [], 'error' => $e->getMessage()];
            }
        }

        return Api::ok($out);
    }

    public function reviewShot(int $id, int $n): Response
    {
        $rv = $this->pipeline->shape($id);
        $row = $rv['version_id'] ? $this->packages->forVersion((int) $rv['version_id']) : null;
        if ($row === null) {
            throw MarketException::notFound('截图不存在');
        }
        [$mime, $data] = $this->packages->screenshot($row, $n);

        return SiteItemsController::image($mime, $data);
    }

    public function platformUpload(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['version' => 'required|string|max:16', 'changelog' => 'nullable|string|max:2000']);
        $p = $this->catalog->product($id);
        if ($p === null || (int) $p['owner_partner_id'] !== 0 || ! SiteTypes::handles($p)) {
            throw MarketException::productNotFound();
        }
        $res = $this->packages->upload($p, ['subject_id' => 0, 'company_id' => Ctx::companyId($r), 'platform' => true], PartnerSiteItemsController::bytes($r), $b, Ctx::userId($r));
        $this->audit->log($r, 'site_item.package.upload', 'product', $id, null, ['version_id' => $res['version_id'], 'sha256' => $res['sha256'], 'platform' => true]);

        return Api::ok($res);
    }
}
