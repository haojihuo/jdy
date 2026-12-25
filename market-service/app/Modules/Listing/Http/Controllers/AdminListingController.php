<?php

namespace App\Modules\Listing\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Catalog\Services\Catalog;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\Features;
use App\Modules\Listing\Services\Listings;
use App\Modules\Listing\Services\PartnerWorks;
use App\Modules\Listing\Services\PlatformRelease;
use App\Modules\Listing\Services\ReviewFindings;
use App\Modules\Listing\Services\ReviewPipeline;
use App\Modules\Listing\Services\Whitelist;
use App\Modules\Pricing\Services\PolicyResolver;
use App\Modules\Pricing\Services\PricingEngine;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * 平台端：商品审核（M2 §7.2 platform-manage_market_reviews）、上架白名单 / 主营类目、平台自营商品从系统打包提审、
 * 强制安全更新（双人）、抄袭裁定、恶意差价 / 虚标原价裁定、市场伙伴监管看板。
 * 强制下架 / 召回本身在 MA 的 /admin/products/{id}/force-delist|recall（双人），这里不重复。
 */
final class AdminListingController extends Controller
{
    public const SECURITY_ACTION = 'LISTING_SECURITY_UPDATE';

    public function __construct(private readonly ReviewPipeline $pipeline, private readonly Listings $listings, private readonly Whitelist $whitelist, private readonly PartnerWorks $works,
        private readonly Catalog $catalog, private readonly AuditLogger $audit, private readonly DualReview $dual) {}

    // ---------- 审核 ----------
    public function reviews(Request $r): JsonResponse
    {
        $q = DB::table('mkl_reviews as v')->join('mkt_products as p', 'p.id', '=', 'v.product_id')->orderByRaw('CASE WHEN v.sla_due_at IS NULL THEN 1 ELSE 0 END')->orderBy('v.sla_due_at')->orderByDesc('v.id');
        $q->where('v.status', $r->query('status', 'MANUAL'));
        $r->filled('level') && $q->where('v.level', $r->query('level'));
        $r->filled('flag') && $q->where('v.flags', 'like', '%'.$r->query('flag').'%');

        return Api::ok(Api::page($q->select(['v.*', 'p.title', 'p.product_type', 'p.source_type', 'p.owner_partner_id as owner']), $r, fn ($x) => [
            'id' => (int) $x->id, 'review_no' => $x->review_no, 'product_id' => (int) $x->product_id, 'title' => $x->title, 'product_type' => $x->product_type, 'source_type' => $x->source_type,
            'owner_partner_id' => (int) $x->owner, 'kind' => $x->kind, 'level' => $x->level, 'stage' => $x->stage, 'status' => $x->status, 'similarity' => $x->similarity !== null ? (float) $x->similarity : null,
            'flags' => Clock::decode($x->flags), 'sla_due_at' => $x->sla_due_at, 'overdue' => $x->sla_due_at !== null && $x->sla_due_at < Clock::ts(), 'created_at' => (string) $x->created_at]));
    }

    /** 审核详情：阶段报告、与上一版差异、相似商品对照、定价校验、来源同意记录 */
    public function review(int $id): JsonResponse
    {
        $rv = $this->pipeline->shape($id, true);
        $p = $this->listings->detail($rv['product_id']);
        $out = ['review' => $rv, 'product' => $p];
        if ($rv['similar_product_id']) {
            $sp = $this->catalog->product($rv['similar_product_id']);
            $out['similar_product'] = $sp ? ['id' => (int) $sp['id'], 'title' => $sp['title'], 'owner_partner_id' => (int) $sp['owner_partner_id'], 'status' => $sp['status']] : null;
        }
        $policy = app(PolicyResolver::class)->resolve(app(PricingEngine::class)->contextFor($p, null, true))['policy'];
        $out['pricing'] = array_map(fn ($s) => ['sku_id' => (int) $s['id'], 'name' => $s['name'], 'errors' => app(PricingEngine::class)->skuErrors($s, $policy, (string) $p['product_type'])], $p['skus']);
        $out['consent_ref'] = $p['ip_consent_ref'] ?? null;
        // 机审逐条明细：审核单里只存了数量，哪一类、在哪一项向安装服务要，不带命中的原文
        $out['machine_detail'] = app(ReviewFindings::class)->of((string) DB::table('mkl_reviews')->where('id', $id)->value('verify_task_id'), (array) ($rv['reports']['verify'] ?? []));

        return Api::ok($out);
    }

    public function approve(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['note' => 'nullable|string|max:500']);
        $res = $this->pipeline->approve($id, Ctx::userId($r), $b['note'] ?? null);
        $this->audit->log($r, 'listing.review.approve', 'review', $id, null, $res);

        return Api::ok($res);
    }

    public function reject(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['reason_code' => 'required|string|max:48', 'reason' => 'required|string|max:500', 'locate' => 'nullable|array']);
        $res = $this->pipeline->reject($id, $b['reason_code'], $b['reason'], (array) ($b['locate'] ?? []), Ctx::userId($r));
        $this->audit->log($r, 'listing.review.reject', 'review', $id, null, $b);

        return Api::ok($res);
    }

    public function rerun(int $id): JsonResponse
    {
        return Api::ok($this->pipeline->rerun($id));
    }

    public function retrySign(int $id): JsonResponse
    {
        return Api::ok($this->pipeline->retrySign($id));
    }

    /** 「进审核沙箱」：本轮隐藏（依赖委托身份 target_kind=review，涉及 W 包文件）；开关打开前一律 403 */
    public function enterSandbox(int $id): JsonResponse
    {
        app(Features::class)->assert('review_enter_sandbox');

        throw new MarketException('UPSTREAM_NOT_SUPPORTED', '审核沙箱入口还没接入委托身份', 501, ['service' => 'users']);
    }

    // ---------- 白名单 / 主营类目 ----------
    public function whitelist(Request $r): JsonResponse
    {
        $q = DB::table('mkl_seller_whitelist')->orderByDesc('updated_at');
        $r->filled('status') && $q->where('status', $r->query('status'));

        return Api::ok(Api::page($q, $r));
    }

    public function addWhitelist(Request $r): JsonResponse
    {
        $b = $r->validate(['subject_id' => 'required|integer|min:1', 'note' => 'nullable|string|max:255']);
        $this->whitelist->add((int) $b['subject_id'], 'ADMIN', Ctx::userId($r));
        isset($b['note']) && DB::table('mkl_seller_whitelist')->where('subject_id', $b['subject_id'])->update(['note' => $b['note']]);
        $this->audit->log($r, 'listing.whitelist.add', 'partner', $b['subject_id'], null, $b);

        return Api::ok(DB::table('mkl_seller_whitelist')->where('subject_id', $b['subject_id'])->first());
    }

    public function removeWhitelist(Request $r, int $subjectId): JsonResponse
    {
        $b = $r->validate(['note' => 'nullable|string|max:255']);
        $this->whitelist->remove($subjectId, Ctx::userId($r), $b['note'] ?? null);
        $this->audit->log($r, 'listing.whitelist.remove', 'partner', $subjectId, null, $b);

        return Api::ok(['subject_id' => $subjectId, 'status' => 'REMOVED']);
    }

    public function categories(int $subjectId): JsonResponse
    {
        return Api::ok(['subject_id' => $subjectId, 'category_ids' => $this->works->categories($subjectId)]);
    }

    public function setCategories(Request $r, int $subjectId): JsonResponse
    {
        $b = $r->validate(['category_ids' => 'present|array|max:200', 'category_ids.*' => 'integer|min:1']);
        $ids = $this->works->setCategories($subjectId, $b['category_ids'], Ctx::userId($r));
        $this->audit->log($r, 'listing.categories.set', 'partner', $subjectId, null, $ids);

        return Api::ok(['subject_id' => $subjectId, 'category_ids' => $ids]);
    }

    // ---------- 平台自营：从系统一键打包、提审（审核同样走流水线，提审人不能自己审） ----------
    public function platformBuild(Request $r, int $id): JsonResponse
    {
        $r->validate(['version' => 'required|string|max:32', 'system_ids' => 'nullable|array']);
        $rel = app(PlatformRelease::class);

        return $rel->once($id, function () use ($r, $id, $rel) {
            $rel->assertNewer($id, (string) $r->input('version'));

            return Api::ok($this->listings->build($id, $r->all(), $this->platformSeller($r), Ctx::userId($r)));
        });
    }

    /** 打新版本 / 提交审核页面要的信息（只读） */
    public function platformRelease(Request $r, int $id): JsonResponse
    {
        return Api::ok(app(PlatformRelease::class)->info($this->listings->owned($id, $this->platformSeller($r)), $this->platformSeller($r), Ctx::userId($r)));
    }

    public function packedSystems(Request $r): JsonResponse
    {
        return Api::ok(app(PlatformRelease::class)->packedSystems(Ctx::companyId($r)));
    }

    public function platformSubmit(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['version_id' => 'nullable|integer']);

        return app(PlatformRelease::class)->once($id, fn () => Api::ok($this->listings->submit($id, $b, $this->platformSeller($r), Ctx::userId($r))));
    }

    // ---------- 强制安全更新（双人，M3 §6.3） ----------
    public function securityUpdate(Request $r): JsonResponse
    {
        $b = $r->validate(['product_id' => 'required|integer', 'version_id' => 'required|integer', 'reason' => 'required|string|max:500']);
        $v = DB::table('mkt_product_versions')->where('id', $b['version_id'])->where('product_id', $b['product_id'])->first() ?? throw MarketException::notFound('版本不存在');
        if ($v->review_status !== 'RELEASED') {
            throw MarketException::stateConflict((string) $v->review_status, ['RELEASED'], '只能对已发布的版本发强制安全更新');
        }
        $id = $this->dual->request($r, self::SECURITY_ACTION, 'product', (string) $b['product_id'], ['product_id' => (int) $b['product_id'], 'version_id' => (int) $b['version_id']], $b['reason']);

        return Api::ok(['dual_review_id' => $id]);
    }

    /** 执行器：登记处置、通知已装企业、发 listing.security_update（由 License / MI 按 M3 §6.3 执行升级或隔离） */
    public static function executeSecurityUpdate(array $payload, object $req): array
    {
        $p = DB::table('mkt_products')->where('id', $payload['product_id'])->first() ?? throw MarketException::productNotFound();
        $caseId = (int) DB::table('mkl_cases')->insertGetId(['kind' => 'SECURITY_UPDATE', 'product_id' => $p->id, 'version_id' => $payload['version_id'], 'owner_partner_id' => (int) $p->owner_partner_id,
            'level' => 'CRITICAL', 'status' => 'CONFIRMED', 'note' => mb_substr((string) $req->reason, 0, 500), 'dual_review_id' => (int) $req->id, 'created_by' => (int) $req->requested_by,
            'created_at' => now(), 'updated_at' => now()]);
        $companies = DB::table('lic_installations')->where('product_id', $p->id)->whereIn('state', ['ACTIVE', 'PARTIAL'])->distinct()->pluck('company_id');
        foreach ($companies as $cid) {
            app(\App\Modules\Core\Services\Notifier::class)->notify('market.security_update', [['company_id' => (int) $cid, 'role' => 'SUPER_ADMIN']], [
                'title' => '「'.$p->title.'」有强制安全更新', 'content' => '请尽快升级；托管模式将在 72 小时内自动升级', 'link' => '/app-market/my-apps', 'ref' => 'secu:'.$caseId]);
        }
        \App\Modules\Core\Services\MarketEvents::emit('listing.security_update', ['product_id' => (int) $p->id, 'version_id' => (int) $payload['version_id'], 'case_id' => $caseId, 'auto_upgrade_hours' => 72], 'secu:'.$caseId);

        return ['case_id' => $caseId, 'companies' => count($companies)];
    }

    // ---------- 处置裁定（抄袭、恶意差价 / 虚标原价）：只记处置并发评分事件；下架走 MA 的强制下架（双人） ----------
    public function plagiarism(Request $r): JsonResponse
    {
        $b = $r->validate(['product_id' => 'required|integer', 'related_product_id' => 'nullable|integer', 'level' => 'required|in:GENERAL,SEVERE', 'note' => 'required|string|max:500']);

        return Api::ok($this->decideCase($r, 'PLAGIARISM', 'market.plagiarism.confirmed', $b));
    }

    public function priceViolation(Request $r): JsonResponse
    {
        $b = $r->validate(['product_id' => 'required|integer', 'level' => 'required|in:GENERAL,SEVERE', 'note' => 'required|string|max:500', 'kind' => 'nullable|in:MALICIOUS_DIFF,FAKE_ORIGINAL_PRICE']);

        return Api::ok($this->decideCase($r, 'PRICE_VIOLATION', 'market.price.violation', $b));
    }

    public function cases(Request $r): JsonResponse
    {
        $q = DB::table('mkl_cases')->orderByDesc('id');
        foreach (['kind', 'owner_partner_id', 'product_id'] as $k) {
            $r->filled($k) && $q->where($k, $r->query($k));
        }

        return Api::ok(Api::page($q, $r));
    }

    /** 市场伙伴监管看板：在售数、近 30 天 GMV、质量退款、评分、处置记录、风险（相似度告警、价格待调整） */
    public function supervision(Request $r): JsonResponse
    {
        // 聚合放子查询里：Api::page 先 count() 再取页，直接在 group by 查询上 count 会把别名 on_sale 带进
        // `select count(*) ... order by on_sale`（MySQL 1054 → 500），且分组查询的 count 只是第一组的行数（E10 P0）
        $agg = DB::table('mkt_products')->where('owner_partner_id', '>', 0)->groupBy('owner_partner_id')
            ->selectRaw("owner_partner_id, sum(case when status = 'ON_SALE' then 1 else 0 end) as on_sale, count(*) as total, sum(case when price_status = 'NEEDS_ADJUST' then 1 else 0 end) as needs_adjust");
        $q = DB::query()->fromSub($agg, 's')->orderByDesc('on_sale')->orderBy('owner_partner_id');

        return Api::ok(Api::page($q, $r, function ($x) {
            $sid = (int) $x->owner_partner_id;
            $gmv = DB::table('mkr_daily_stats')->where('metric', 'partner_gmv_30d')->where('dim', (string) $sid)->orderByDesc('day')->value('value');
            $pids = DB::table('mkt_products')->where('owner_partner_id', $sid)->pluck('id');
            $rating = DB::table('mks_reviews')->whereIn('product_id', $pids)->where('status', 'PUBLISHED')->where('counted', true)->avg('stars');

            return ['partner_subject_id' => $sid, 'on_sale' => (int) $x->on_sale, 'total' => (int) $x->total, 'needs_adjust' => (int) $x->needs_adjust, 'gmv_30d_cents' => $gmv !== null ? (int) $gmv : 0,
                'quality_refunds' => DB::table('mka_after_sales')->where('owner_partner_id', $sid)->where('kind', 'QUALITY')->where('responsible', 'PARTNER')->count(),
                'rating' => $rating !== null ? round((float) $rating, 2) : null,
                'cases' => DB::table('mkl_cases')->where('owner_partner_id', $sid)->count(),
                'similar_alerts' => DB::table('mkl_reviews')->where('owner_partner_id', $sid)->where('similarity', '>=', ReviewPipeline::SIMILAR)->count()];
        }));
    }

    private function decideCase(Request $r, string $kind, string $event, array $b): array
    {
        $p = $this->catalog->product((int) $b['product_id']) ?? throw MarketException::productNotFound();
        if ((int) $p['owner_partner_id'] <= 0) {
            throw MarketException::validation(['product_id' => ['自营商品不进伙伴评分']]);
        }
        $id = (int) DB::table('mkl_cases')->insertGetId(['kind' => $kind, 'product_id' => (int) $p['id'], 'owner_partner_id' => (int) $p['owner_partner_id'],
            'related_product_id' => $b['related_product_id'] ?? null, 'level' => $b['level'], 'status' => 'CONFIRMED', 'note' => $b['note'], 'created_by' => Ctx::userId($r),
            'created_at' => now(), 'updated_at' => now()]);
        $this->pipeline->partnerEvent($event, 'case:'.$id, ['partner_subject_id' => (int) $p['owner_partner_id'], 'membership_id' => $p['listing_role_id'] ?? null,
            'product_id' => (int) $p['id'], 'level' => $b['level'], 'case_id' => $id, 'kind' => $b['kind'] ?? null]);
        $this->audit->log($r, 'listing.case.'.strtolower($kind), 'product', (int) $p['id'], null, $b);

        return ['case_id' => $id];
    }

    private function platformSeller(Request $r): array
    {
        return ['subject_id' => 0, 'company_id' => Ctx::companyId($r), 'platform' => true, 'membership_id' => null, 'categories_allowed' => []];
    }
}
