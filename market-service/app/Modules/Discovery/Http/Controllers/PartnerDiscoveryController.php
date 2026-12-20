<?php

namespace App\Modules\Discovery\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Discovery\Services\Reviews;
use App\Support\Api;
use App\Support\Clock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴中心（契约 §3：/api/v1/market/partner/{reviews, hot-terms, stats}/**）。伙伴身份只由可信头推导；评价只看自己商品的。
 * 回复 / 举报 = owner / partner_admin / product_ops / sales；看 = 再加 engineer、finance。
 * 需求热词只给词与热度，不给企业（M1 §6.5）。
 */
final class PartnerDiscoveryController extends Controller
{
    private const WRITE = ['owner', 'partner_admin', 'product_ops', 'sales'];

    private const READ = ['owner', 'partner_admin', 'product_ops', 'sales', 'engineer', 'finance'];

    public function __construct(private readonly Reviews $reviews) {}

    public function reviews(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, ...self::READ);
        $q = DB::table('mks_reviews')->where('owner_partner_id', (int) $s['subject_id'])->whereIn('status', ['PUBLISHED', 'PENDING']);
        $r->filled('product_id') && $q->where('product_id', (int) $r->query('product_id'));
        $r->filled('stars') && $q->where('stars', (int) $r->query('stars'));
        $r->boolean('unreplied') && $q->whereNull('reply');

        return Api::ok(Api::page($q->orderByDesc('id'), $r, fn ($x) => $this->reviews->shape((int) $x->id)));
    }

    public function reply(Request $r, int $id): JsonResponse
    {
        $s = Ctx::requireSeller($r, ...self::WRITE);

        return Api::ok($this->reviews->reply($id, (int) $s['subject_id'], Ctx::userId($r), (string) $r->validate(['content' => 'required|string|min:2|max:1000'])['content']));
    }

    public function report(Request $r, int $id): JsonResponse
    {
        $s = Ctx::requireSeller($r, ...self::WRITE);
        $b = $r->validate(['reason' => 'required|string|in:'.implode(',', Reviews::REPORT_REASONS), 'detail' => 'nullable|string|max:1000']);

        return Api::ok($this->reviews->report($id, (int) $s['subject_id'], Ctx::companyId($r), $b['reason'], $b['detail'] ?? null));
    }

    /**
     * MKI 集成（新增方法，不改已有方法）：我商品下的买家提问。status=unanswered（默认）/ answered；48 小时内要答（due_at），
     * 回答走企业端已有的 POST /market/qa/{id}/answers（主人身份由 isOwner 判）。
     */
    public function questions(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, ...self::READ);
        $q = DB::table('mks_questions')->where('owner_partner_id', (int) $s['subject_id'])->where('status', 'PUBLISHED');
        $r->filled('product_id') && $q->where('product_id', (int) $r->query('product_id'));
        $st = (string) $r->query('status', '');
        $st === 'unanswered' && $q->whereNull('owner_answered_at');
        $st === 'answered' && $q->whereNotNull('owner_answered_at');

        return Api::ok(Api::page($q->orderByDesc('id'), $r, function ($x) {
            $own = DB::table('mks_answers')->where('question_id', $x->id)->where('is_owner', true)->where('status', 'PUBLISHED')->orderByDesc('id')->first(['content', 'created_at']);

            return ['id' => (int) $x->id, 'product_id' => (int) $x->product_id, 'product_title' => DB::table('mkt_products')->where('id', $x->product_id)->value('title'),
                'question' => $x->content, 'answer' => $own->content ?? null, 'answered_at' => $x->owner_answered_at, 'answer_count' => (int) $x->answer_count,
                'due_at' => Clock::parse((string) $x->created_at)?->addHours(48)->toIso8601String(), 'created_at' => (string) $x->created_at];
        }));
    }

    /** 「买家在找、市场还没有」：近 30 天零结果 / 低结果词，按热度（搜索企业数优先） */
    public function hotTerms(Request $r): JsonResponse
    {
        Ctx::requireSeller($r, ...self::READ);
        $days = min(90, max(7, (int) $r->query('days', 30)));
        $rows = DB::table('mks_query_stats')->where('day', '>=', Clock::now()->subDays($days)->toDateString())->groupBy('norm_term')
            ->selectRaw('norm_term, max(term) as term, sum(searches) as searches, sum(zero_count) as zero, sum(low_count) as low, sum(companies) as companies')
            ->havingRaw('sum(zero_count) + sum(low_count) > 0')->orderByDesc('companies')->orderByDesc('searches')->limit(50)->get();

        return Api::ok(['days' => $days, 'items' => $rows->map(fn ($x) => ['term' => $x->term, 'heat' => (int) $x->companies * 3 + (int) $x->searches,
            'zero_results' => (int) $x->zero > 0])->all()]);
    }

    /** 我的商品在发现侧的表现：星级、评价数、待回复、问答未答、近 30 天搜索曝光（按字段词命中） */
    public function stats(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, ...self::READ);
        $sid = (int) $s['subject_id'];
        $pids = DB::table('mkt_products')->where('owner_partner_id', $sid)->pluck('id');
        $rank = DB::table('mks_rank_scores')->whereIn('product_id', $pids)->get()->keyBy('product_id');
        $items = DB::table('mkt_products')->where('owner_partner_id', $sid)->whereIn('status', ['ON_SALE', 'PAUSED'])->orderByDesc('id')->limit(200)->get(['id', 'title', 'status'])
            ->map(fn ($p) => ['product_id' => (int) $p->id, 'title' => $p->title, 'status' => $p->status,
                'rating' => isset($rank[$p->id]) && (int) $rank[$p->id]->rating_count >= 3 ? (float) $rank[$p->id]->bayes_rating : null,
                'rating_count' => (int) ($rank[$p->id]->rating_count ?? 0), 'installs_30d' => (int) ($rank[$p->id]->installs_30d ?? 0),
                'unreplied' => DB::table('mks_reviews')->where('product_id', $p->id)->where('status', 'PUBLISHED')->whereNull('reply')->count(),
                'unanswered' => DB::table('mks_questions')->where('product_id', $p->id)->where('status', 'PUBLISHED')->whereNull('owner_answered_at')->count()])->all();

        return Api::ok(['items' => $items]);
    }
}
