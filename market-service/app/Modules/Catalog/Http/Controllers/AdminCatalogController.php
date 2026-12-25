<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\ProductEditor;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Catalog\Services\VersionRecall;
use App\Modules\Catalog\Support\Types;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\NewPages;
use App\Modules\Listing\Services\Listings;
use App\Modules\Listing\Services\ReviewPipeline;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * 平台端：类目 / 标签 / 税目；商品（自营建档、SKU、组合项、版本登记、状态流转）；强制下架 / 召回（双人）。
 * 伙伴商品的审核编排、从系统一键打包、安全更新归 MB（Listing），这里不做。
 */
final class AdminCatalogController extends Controller
{
    public function __construct(private readonly ProductEditor $editor, private readonly ProductStateMachine $sm, private readonly Catalog $catalog, private readonly AuditLogger $audit, private readonly DualReview $dual) {}

    // ---------- 类目 / 标签 / 税目 ----------
    public function categories(Request $r): JsonResponse
    {
        $q = DB::table('mkt_categories')->orderBy('kind')->orderBy('parent_id')->orderBy('sort');
        $r->filled('kind') && $q->where('kind', $r->query('kind'));

        return Api::ok(['items' => $q->get()->all()]);
    }

    public function saveCategory(Request $r, ?int $id = null): JsonResponse
    {
        $b = $r->validate(['parent_id' => 'nullable|integer', 'kind' => ($id ? 'nullable' : 'required').'|in:FRONT,BACK', 'code' => ($id ? 'nullable' : 'required').'|string|max:64',
            'name' => ($id ? 'nullable' : 'required').'|string|max:64', 'sort' => 'nullable|integer', 'icon' => 'nullable|string|max:255', 'tax_code' => 'nullable|string|max:32|exists:mkt_tax_codes,code',
            'industry_tags' => 'nullable|array', 'admission' => 'nullable|array', 'status' => 'nullable|in:ACTIVE,DISABLED']);
        foreach (['industry_tags', 'admission'] as $j) {
            if (array_key_exists($j, $b)) {
                $b[$j] = json_encode($b[$j], JSON_UNESCAPED_UNICODE);
            }
        }
        if ($id) {
            DB::table('mkt_categories')->where('id', $id)->exists() || throw MarketException::notFound('类目不存在');
            DB::table('mkt_categories')->where('id', $id)->update(array_filter($b, fn ($v) => $v !== null) + ['updated_at' => now()]);
        } else {
            if (DB::table('mkt_categories')->where('code', $b['code'])->exists()) {
                throw MarketException::duplicate('类目编码已存在');
            }
            $id = (int) DB::table('mkt_categories')->insertGetId($b + ['created_at' => now(), 'updated_at' => now()]);
        }
        $this->audit->log($r, 'catalog.category.save', 'category', $id, null, $b);

        return Api::ok(DB::table('mkt_categories')->where('id', $id)->first());
    }

    public function tags(): JsonResponse
    {
        return Api::ok(['items' => DB::table('mkt_tags')->orderBy('kind')->orderBy('sort')->get()->all()]);
    }

    public function saveTag(Request $r): JsonResponse
    {
        $b = $r->validate(['kind' => 'required|in:INDUSTRY,SCENE,PROMISE', 'name' => 'required|string|max:64', 'sort' => 'nullable|integer']);
        DB::table('mkt_tags')->updateOrInsert(['kind' => $b['kind'], 'name' => $b['name']], ['sort' => (int) ($b['sort'] ?? 0), 'updated_at' => now(), 'created_at' => now()]);

        return Api::ok(DB::table('mkt_tags')->where('kind', $b['kind'])->where('name', $b['name'])->first());
    }

    public function taxCodes(): JsonResponse
    {
        return Api::ok(['items' => DB::table('mkt_tax_codes')->orderBy('code')->get()->all()]);
    }

    public function saveTaxCode(Request $r): JsonResponse
    {
        $b = $r->validate(['code' => 'required|string|max:32', 'name' => 'required|string|max:64', 'tax_rate_bp' => 'required|integer|min:0|max:10000', 'goods_code' => 'nullable|string|max:32']);
        DB::table('mkt_tax_codes')->updateOrInsert(['code' => $b['code']], $b + ['updated_at' => now(), 'created_at' => now()]);
        $this->audit->log($r, 'catalog.tax_code.save', 'tax_code', $b['code'], null, $b);

        return Api::ok(DB::table('mkt_tax_codes')->where('code', $b['code'])->first());
    }

    // ---------- 商品 ----------
    public function products(Request $r): JsonResponse
    {
        $q = DB::table('mkt_products')->orderByDesc('id');
        foreach (['product_type', 'status', 'owner_partner_id', 'bundle_kind'] as $f) {
            $r->filled($f) && $q->where($f, $r->query($f));
        }
        $r->filled('q') && $q->where(fn ($w) => $w->where('title', 'like', '%'.$r->query('q').'%')->orWhere('code', $r->query('q')));

        return Api::ok(Api::page($q, $r, fn ($p) => Catalog::decode((array) $p, ['media', 'depends', 'meta'])));
    }

    public function product(int $id): JsonResponse
    {
        $p = $this->catalog->product($id) ?? throw MarketException::productNotFound();

        return Api::ok($p + ['skus' => $this->catalog->skus($id, null, false), 'bundle_items' => $this->catalog->bundleItems($id),
            'versions' => DB::table('mkt_product_versions')->where('product_id', $id)->orderByDesc('id')->get(['id', 'version', 'edition', 'review_status', 'package_sha256', 'released_at', 'channel'])->all(),
            'status_log' => DB::table('mkt_product_status_log')->where('product_id', $id)->orderByDesc('id')->limit(50)->get()->all(),
            'category_ids' => DB::table('mkt_product_categories')->where('product_id', $id)->pluck('category_id')->all(),
            'tag_ids' => DB::table('mkt_product_tags')->where('product_id', $id)->pluck('tag_id')->all()]);
    }

    /** 平台自营建档（owner_partner_id = 0，主人企业 = 当前平台企业） */
    public function createProduct(Request $r): JsonResponse
    {
        $b = $r->validate($this->productRules(true));
        $id = $this->editor->createProduct($b, 0, Ctx::companyId($r), Ctx::userId($r));
        $this->audit->log($r, 'catalog.product.create', 'product', $id, null, $b);

        return Api::ok(['id' => $id]);
    }

    public function updateProduct(Request $r, int $id): JsonResponse
    {
        $old = $this->editable($id);
        $b = $r->validate($this->productRules(false));
        $this->editor->updateProduct($id, $b);
        $this->audit->log($r, 'catalog.product.update', 'product', $id, array_intersect_key($old, $b), $b);

        return $this->product($id);
    }

    public function saveSku(Request $r, int $id, ?int $skuId = null): JsonResponse
    {
        $this->editable($id);
        $b = $r->validate(['name' => 'nullable|string|max:64', 'sku_code' => 'nullable|string|max:64|unique:mkt_skus,sku_code', 'spec' => 'nullable|array',
            'pricing_mode' => ($skuId ? 'nullable' : 'required').'|in:'.implode(',', Types::PRICING_MODES), 'install_mode' => 'nullable|in:COPY,MANAGED',
            'period_months' => 'nullable|integer|min:1|max:120', 'seats' => 'nullable|integer|min:1', 'version_policy' => 'nullable|array', 'update_months' => 'nullable|integer|min:0|max:120',
            'trial_days' => 'nullable|integer|min:0|max:90', 'list_price_cents' => 'nullable|integer|min:0', 'min_qty' => 'nullable|integer|min:1', 'max_qty' => 'nullable|integer|min:1',
            'edition' => 'nullable|string|max:32', 'milestones' => 'nullable|array', 'regions' => 'nullable|array', 'status' => 'nullable|in:ACTIVE,DISABLED',
            'expect_list_price_cents' => 'nullable|integer|min:0']);
        $expect = $b['expect_list_price_cents'] ?? null;
        unset($b['expect_list_price_cents']);
        $old = $skuId !== null ? (array) DB::table('mkt_skus')->where('id', $skuId)->where('product_id', $id)->first() : [];
        // 可选的前置条件（AI 配置助手用）：行锁内比对原价，变了就不改；页面不传就和原来一样
        $sid = DB::transaction(function () use ($id, $b, $skuId, $expect): int {
            if ($expect !== null && $skuId !== null && (int) DB::table('mkt_skus')->where('id', $skuId)->where('product_id', $id)->lockForUpdate()->value('list_price_cents') !== (int) $expect) {
                throw new MarketException('STALE_VALUE', '价格刚被别人改过，请刷新后再改', 409);
            }

            return $this->editor->saveSku($id, $b, $skuId);
        });
        $this->audit->log($r, 'catalog.sku.save', 'sku', $sid, array_intersect_key($old, $b) ?: null, $b);

        return Api::ok($this->catalog->sku($sid));
    }

    public function saveBundleItems(Request $r, int $id): JsonResponse
    {
        $this->editable($id);
        $b = $r->validate(['items' => 'required|array|min:2|max:20', 'items.*.child_product_id' => 'required|integer', 'items.*.child_sku_id' => 'required|integer']);
        $items = $this->editor->saveBundleItems($id, $r->input('items'));
        $this->audit->log($r, 'catalog.bundle.save', 'product', $id, null, $r->input('items'));

        return Api::ok(['items' => $items]);
    }

    /** 组合价试算（三条硬线；不落库） */
    public function bundleCheck(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['price_cents' => 'required|integer|min:0']);

        return Api::ok($this->editor->checkBundle($id, (int) $b['price_cents']));
    }

    public function createVersion(Request $r, int $id): JsonResponse
    {
        $this->editable($id);
        $b = $r->validate(['version' => 'required|string|max:32', 'edition' => 'nullable|string|max:32', 'package_sha256' => 'nullable|string|size:64', 'package_kind' => 'nullable|string|max:16',
            'manifest' => 'nullable|array', 'inventory' => 'nullable|array', 'build_id' => 'nullable|integer', 'channel' => 'nullable|string|max:16', 'is_major' => 'nullable|boolean', 'changelog' => 'nullable|string']);
        $vid = $this->editor->createVersion($id, $b);
        $this->audit->log($r, 'catalog.version.create', 'version', $vid, null, $b);

        return Api::ok($this->catalog->version($vid));
    }

    public function versionStatus(Request $r, int $id, int $vid): JsonResponse
    {
        $b = $r->validate(['to' => 'required|string|max:16', 'reason' => 'required|string|max:500']);
        if (NewPages::live() && ! in_array($b['to'], ['WITHDRAWN', 'DRAFT', 'YANKED'], true)) { // 往前走（审核中、已批准、已发布）只能走审核单，由另一个人批准
            throw new MarketException('REVIEW_REQUIRED', '版本要提交审核、由另一位同事批准后才能发布，不能直接改状态', 409);
        }
        if ((int) DB::table('mkt_product_versions')->where('id', $vid)->value('product_id') !== $id) {
            throw MarketException::notFound('版本不存在');
        }
        $this->guardSelfRun($id);
        if ($b['to'] === 'YANKED') { // 召回不只是改状态：当前版本、组合、已装企业都要处理
            app(VersionRecall::class)->run($id, $vid, $b['reason'], Ctx::userId($r));
        } elseif (in_array($b['to'], ['WITHDRAWN', 'DRAFT'], true) && DB::table('mkl_reviews')->where('version_id', $vid)->where('open_key', 1)->exists()) {
            app(ReviewPipeline::class)->withdraw($id, Ctx::userId($r)); // 审核单和版本一起撤，不留下空挂的审核单
        } else {
            $this->sm->versionTransition($vid, $b['to'], $b['reason'], Ctx::userId($r));
        }
        $this->audit->log($r, 'catalog.version.status', 'version', $vid, null, ['to' => $b['to']], reason: $b['reason']);

        return Api::ok($this->catalog->version($vid));
    }

    /** 自营商品上下架；审核的结论（审核中、已批准、已驳回）只能由审核单给，不能在这里改。伙伴商品走 MB 审核 / 下架流程，平台只能强制下架（双人） */
    public function status(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['to' => 'required|in:IN_REVIEW,APPROVED,REJECTED,ON_SALE,PAUSED,OFF_SHELF,ARCHIVED,DRAFT', 'reason' => 'required|string|max:500']);
        $this->guardSelfRun($id);
        if (NewPages::live() && in_array($b['to'], ['IN_REVIEW', 'APPROVED', 'REJECTED'], true)) {
            throw new MarketException('REVIEW_REQUIRED', '商品要提交审核、由另一位同事批准，不能直接改成这个状态', 409);
        }
        if ($b['to'] === 'ON_SALE' && NewPages::live()) {
            $this->goLive($r, $id, $b['reason']);
        } elseif ($b['to'] === 'DRAFT' && DB::table('mkl_reviews')->where('product_id', $id)->where('open_key', 1)->exists()) {
            app(ReviewPipeline::class)->withdraw($id, Ctx::userId($r));
        } else {
            $this->sm->transition($id, $b['to'], $b['reason'], Ctx::userId($r));
        }
        $this->audit->log($r, 'catalog.product.status', 'product', $id, null, ['to' => $b['to']], reason: $b['reason']);

        return $this->product($id);
    }

    /** 和提审同一套资料、类目、价格校验，再走 Listings::goLive。平台内置官网素材没有截图，只查价格 */
    private function goLive(Request $r, int $id, string $reason): void
    {
        $p = $this->catalog->product($id) ?? throw MarketException::productNotFound();
        if ($p['status'] === 'ON_SALE') {
            return;
        }
        if (! in_array('ON_SALE', ProductStateMachine::PRODUCT[$p['status']] ?? [], true)) {
            throw MarketException::stateConflict((string) $p['status'], ['APPROVED', 'OFF_SHELF', 'PAUSED'], '商品当前状态不能上架');
        }
        $listings = app(Listings::class);
        if (! DB::table('mks_site_packages')->where('product_id', $id)->where('builtin', '1')->exists()) {
            $errors = [];
            foreach ($listings->readiness($p, ['subject_id' => 0, 'company_id' => Ctx::companyId($r), 'platform' => true, 'categories_allowed' => []]) as $x) {
                $errors[$x['field']][] = $x['message'];
            }
            if ($errors !== []) {
                throw MarketException::validation($errors, '还不能上架：'.implode('；', array_merge(...array_values($errors))));
            }
        }
        $listings->goLive($p, Ctx::userId($r), $reason);
    }

    public function forceDelist(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['reason' => 'required|string|max:500']);
        $this->catalog->product($id) ?? throw MarketException::productNotFound();

        return Api::ok(['review_id' => $this->dual->request($r, 'PRODUCT_FORCE_DELIST', 'product', (string) $id, ['product_id' => $id], $b['reason']), 'status' => 'PENDING']);
    }

    /** 召回（双人）：新下单、新安装、升级都不再用它，见 VersionRecall；stop_sale = 同时停售 */
    public function recall(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['version_id' => 'required|integer', 'reason' => 'required|string|max:500', 'stop_sale' => 'nullable|boolean']);
        $v = DB::table('mkt_product_versions')->where('id', $b['version_id'])->where('product_id', $id)->first() ?? throw MarketException::notFound('版本不存在');
        if (! in_array($v->review_status, ['RELEASED', 'SUPERSEDED'], true)) {
            throw MarketException::stateConflict((string) $v->review_status, ['RELEASED', 'SUPERSEDED'], $v->review_status === 'YANKED' ? '这个版本已经召回了' : '只能召回发布过的版本');
        }

        return Api::ok(['review_id' => $this->dual->request($r, 'PRODUCT_RECALL', 'version', (string) $b['version_id'], ['product_id' => $id, 'version_id' => (int) $b['version_id'], 'stop_sale' => ! empty($b['stop_sale'])], $b['reason']), 'status' => 'PENDING']);
    }

    /** 平台只能改自己的商品；伙伴的商品（资料、价格、组合项、版本）只能由伙伴改。拦在这里，伙伴自己保存走别的控制器，不受影响 */
    private function editable(int $id): array
    {
        $p = $this->catalog->product($id) ?? throw MarketException::productNotFound();
        if ((int) $p['owner_partner_id'] !== 0 && NewPages::live()) {
            throw new MarketException('PARTNER_PRODUCT_READONLY', '伙伴的商品只能由伙伴自己改，可以给伙伴发通知', 409);
        }
        if (! empty($p['deleted_at'])) {
            throw new MarketException('PRODUCT_DELETED', '商品已删除，请先找回', 409);
        }

        return $p;
    }

    private function guardSelfRun(int $id): void
    {
        $p = $this->catalog->product($id) ?? throw MarketException::productNotFound();
        if ((int) $p['owner_partner_id'] !== 0) {
            throw MarketException::staffForbidden('伙伴商品的状态由伙伴与审核流程（MB）改；平台只能强制下架');
        }
    }

    private function productRules(bool $create): array
    {
        $req = $create ? 'required' : 'nullable';

        return ['product_type' => ($create ? 'required' : 'prohibited').'|in:'.implode(',', Types::PRODUCT_TYPES), 'code' => ($create ? 'nullable' : 'prohibited').'|string|max:128',
            'title' => $req.'|string|max:128', 'subtitle' => 'nullable|string|max:255', 'icon' => 'nullable|string|max:255', 'media' => 'nullable|array', 'description' => 'nullable|string',
            'template_subtype' => 'nullable|string|max:16', 'bundle_kind' => 'nullable|in:'.implode(',', Types::BUNDLE_KINDS), 'service_kind' => 'nullable|string|max:16',
            'back_category_id' => 'nullable|integer|exists:mkt_categories,id', 'install_mode' => 'nullable|in:COPY,MANAGED', 'ai_generated' => 'nullable|boolean',
            'after_sale_days' => 'nullable|integer|min:0|max:90', 'usage_cost_mode' => 'nullable|string|max:16', 'depends' => 'nullable|array', 'allow_curated' => 'nullable|boolean',
            'curated_floor_cents' => 'nullable|integer|min:0', 'allow_joint' => 'nullable|boolean', 'on_sale_from' => 'nullable|date', 'on_sale_to' => 'nullable|date',
            'meta' => 'nullable|array', 'category_ids' => 'nullable|array', 'category_ids.*' => 'integer', 'tag_ids' => 'nullable|array', 'tag_ids.*' => 'integer'];
    }
}
