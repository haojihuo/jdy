<?php

namespace App\Modules\SiteItems\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Listing\Services\Listings;
use App\Modules\Listing\Services\SellerGate;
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
 * 伙伴端「官网素材」（契约 29 Q1；Q2 工作台调这里提交）：
 *   POST site-items/check                          只检查不落库 {kind, file | package_b64}
 *   POST site-items/products/{id}/package          上传新版本素材包 {version, changelog?, file | package_b64}（= 这类商品的「打包」）
 *   GET  site-items/products/{id}/packages         版本 + 检查结果
 *   GET  site-items/versions/{vid}/shots/{n}       截图（自己的任意版本）
 * 之后提审 / 撤回 / 上架用现有 /partner/products/{id}/{submit, withdraw, publish}。商品主人对不上一律 404。
 */
final class PartnerSiteItemsController extends Controller
{
    private const WRITE = ['owner', 'partner_admin', 'product_ops'];

    public function __construct(private readonly Listings $listings, private readonly SellerGate $gate, private readonly SitePackages $packages, private readonly AuditLogger $audit) {}

    public function check(Request $r): JsonResponse
    {
        $b = $r->validate(['kind' => 'required|in:theme,section']);
        Ctx::requireSeller($r, ...self::WRITE);
        $res = $this->packages->check($b['kind'], self::bytes($r));

        return Api::ok(array_diff_key($res, ['files' => 1]));
    }

    public function upload(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['version' => 'required|string|max:16', 'changelog' => 'nullable|string|max:2000']);
        [$p, $s] = $this->writerFor($r, $id);
        $res = $this->packages->upload($p, $s, self::bytes($r), $b, Ctx::userId($r));
        $this->audit->log($r, 'site_item.package.upload', 'product', $id, null, ['version_id' => $res['version_id'], 'sha256' => $res['sha256'], 'check' => $res['check_status']]);

        return Api::ok($res);
    }

    public function packages(Request $r, int $id): JsonResponse
    {
        $s = Ctx::requireSeller($r);
        $p = $this->listings->owned($id, $s);
        if (! SiteTypes::handles($p)) {
            throw MarketException::productNotFound();
        }
        $ids = DB::table('mks_site_packages')->where('product_id', $id)->orderByDesc('id')->limit(50)->pluck('id');

        return Api::ok(['items' => $ids->map(fn ($x) => $this->packages->shape((int) $x))->all()]);
    }

    public function shot(Request $r, int $vid, int $n): Response
    {
        $s = Ctx::requireSeller($r);
        $row = $this->packages->forVersion($vid) ?? throw MarketException::notFound('素材包不存在');
        $this->listings->owned((int) $row->product_id, $s);
        [$mime, $data] = $this->packages->screenshot($row, $n);

        return SiteItemsController::image($mime, $data);
    }

    /** multipart file 或 JSON package_b64（Q2 工作台在线编辑后打包提交）；大小先挡一道，再交给检查器 */
    public static function bytes(Request $r): string
    {
        $max = (int) config('market_site_items.max_bytes', 5242880);
        $f = $r->file('file');
        if ($f !== null) {
            if (! $f->isValid() || $f->getSize() > $max) {
                throw MarketException::validation(['file' => ['包不能超过 '.round($max / 1048576, 1).'MB']]);
            }

            return (string) file_get_contents($f->getRealPath());
        }
        $b64 = (string) $r->input('package_b64', '');
        if ($b64 === '' || strlen($b64) > (int) ceil($max * 4 / 3) + 8) {
            throw MarketException::validation(['file' => ['请上传 zip 素材包（不超过 '.round($max / 1048576, 1).'MB）']]);
        }
        $bytes = base64_decode($b64, true);
        if ($bytes === false) {
            throw MarketException::validation(['package_b64' => ['不是合法的 base64']]);
        }

        return $bytes;
    }

    private function writerFor(Request $r, int $productId): array
    {
        $s = Ctx::requireSeller($r, ...self::WRITE);
        $p = $this->listings->owned($productId, $s);
        $g = SellerGate::assert($this->gate->checkSeller($s, (string) $p['product_type'], 'edit'));

        return [$p, $s + ['membership_id' => $g['membership_id'] ?? null]];
    }
}
