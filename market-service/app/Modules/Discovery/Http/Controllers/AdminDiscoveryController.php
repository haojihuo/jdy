<?php

namespace App\Modules\Discovery\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Discovery\Services\Curation;
use App\Modules\Discovery\Services\DiscoverySettings;
use App\Modules\Discovery\Services\Questions;
use App\Modules\Discovery\Services\Ranker;
use App\Modules\Discovery\Services\Reviews;
use App\Modules\Discovery\Services\SearchIndex;
use App\Modules\Discovery\Support\Text;
use App\Support\Api;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * 平台运营（契约 §3：/api/v1/market/admin/{slots, topics, search, feedback}/**，market.admin）：
 *   slots     首页坑位（排期、定向、推广标记）
 *   topics    专题（DRAFT → ONLINE ⇄ OFFLINE）
 *   search    同义词、搜索词 / 零结果 / 需求热词、排序权重、手动重建索引与打分
 *   feedback  评价机审待审、举报处理、隐藏 / 恢复、自营商品回复；问答审核
 */
final class AdminDiscoveryController extends Controller
{
    public function __construct(private readonly Curation $curation, private readonly Reviews $reviews, private readonly Questions $questions, private readonly DiscoverySettings $settings) {}

    // ---- 坑位 ----

    public function slots(Request $r): JsonResponse
    {
        $q = DB::table('mks_slots')->orderBy('placement')->orderBy('sort')->orderByDesc('id');
        $r->filled('placement') && $q->where('placement', strtoupper((string) $r->query('placement')));
        $r->filled('status') && $q->where('status', strtoupper((string) $r->query('status')));

        return Api::ok(Api::page($q, $r, fn ($s) => $this->curation->slot((int) $s->id)));
    }

    public function saveSlot(Request $r, ?int $id = null): JsonResponse
    {
        $b = $r->validate([
            'placement' => ($id ? 'sometimes' : 'required').'|in:'.implode(',', Curation::PLACEMENTS), 'title' => ($id ? 'sometimes' : 'required').'|string|max:128',
            'image' => 'nullable|string|max:255', 'link' => 'nullable|string|max:255', 'product_id' => 'nullable|integer|min:1', 'topic_id' => 'nullable|integer|min:1',
            'sort' => 'nullable|integer', 'is_promoted' => 'nullable|boolean', 'status' => 'nullable|in:ACTIVE,DISABLED', 'starts_at' => 'nullable|date', 'ends_at' => 'nullable|date',
            'targeting' => 'nullable|array',
        ]);

        return Api::ok($this->curation->saveSlot($b, Ctx::userId($r), $id));
    }

    public function deleteSlot(int $id): JsonResponse
    {
        $this->curation->deleteSlot($id);

        return Api::ok(['id' => $id, 'status' => 'DISABLED']);
    }

    // ---- 专题 ----

    public function topics(Request $r): JsonResponse
    {
        $q = DB::table('mks_topics')->orderBy('sort')->orderByDesc('id');
        $r->filled('status') && $q->where('status', strtoupper((string) $r->query('status')));

        return Api::ok(Api::page($q, $r, fn ($t) => $this->curation->topic((int) $t->id, true)));
    }

    public function topic(int $id): JsonResponse
    {
        return Api::ok($this->curation->topic($id, true));
    }

    public function saveTopic(Request $r, ?int $id = null): JsonResponse
    {
        $b = $r->validate([
            'code' => ($id ? 'prohibited' : 'required').'|string|max:64|regex:/^[a-z0-9-]+$/', 'title' => ($id ? 'sometimes' : 'required').'|string|max:128',
            'subtitle' => 'nullable|string|max:255', 'cover' => 'nullable|string|max:255', 'body' => 'nullable|string|max:20000', 'items' => 'nullable|array|max:100',
            'sort' => 'nullable|integer', 'starts_at' => 'nullable|date', 'ends_at' => 'nullable|date', 'targeting' => 'nullable|array',
        ]);

        return Api::ok($this->curation->saveTopic($b, Ctx::userId($r), $id));
    }

    public function topicStatus(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->curation->topicStatus($id, (string) $r->validate(['status' => 'required|in:ONLINE,OFFLINE'])['status']));
    }

    // ---- 搜索运营 ----

    public function synonyms(Request $r): JsonResponse
    {
        $q = DB::table('mks_synonyms')->orderBy('term');
        $r->filled('keyword') && $q->where('term', 'like', '%'.Text::like(Text::norm((string) $r->query('keyword'))).'%');

        return Api::ok(Api::page($q, $r, fn ($s) => ['id' => (int) $s->id, 'term' => $s->term, 'synonyms' => Clock::decode($s->synonyms), 'updated_at' => (string) $s->updated_at]));
    }

    public function saveSynonym(Request $r, ?int $id = null): JsonResponse
    {
        $b = $r->validate(['term' => ($id ? 'sometimes' : 'required').'|string|max:64', 'synonyms' => 'required|array|min:1|max:20', 'synonyms.*' => 'string|max:64']);
        $row = ['synonyms' => Clock::json(array_values(array_unique(array_filter(array_map('trim', $b['synonyms']))))), 'updated_by' => Ctx::userId($r), 'updated_at' => now()];
        if (isset($b['term'])) {
            $row['term'] = Text::norm($b['term']);
            $row['term'] === '' && throw MarketException::validation(['term' => ['主词不能为空']]);
        }
        if ($id === null) {
            if (DB::table('mks_synonyms')->where('term', $row['term'])->exists()) {
                throw MarketException::duplicate('这个主词已有同义词组');
            }
            $id = (int) DB::table('mks_synonyms')->insertGetId($row + ['created_at' => now()]);
        } elseif (DB::table('mks_synonyms')->where('id', $id)->update($row) === 0) {
            throw MarketException::notFound('同义词组不存在');
        }

        return Api::ok(['id' => $id] + $row + ['synonyms' => Clock::decode($row['synonyms'])]);
    }

    public function deleteSynonym(int $id): JsonResponse
    {
        DB::table('mks_synonyms')->where('id', $id)->delete() || throw MarketException::notFound('同义词组不存在');

        return Api::ok(['id' => $id, 'deleted' => true]);
    }

    /** 搜索词：kind = hot（热词）/ zero（零结果）/ demand（零 + 低结果 = 需求热词） */
    public function terms(Request $r): JsonResponse
    {
        $b = $r->validate(['kind' => 'nullable|in:hot,zero,demand', 'days' => 'nullable|integer|min:1|max:90']);
        $kind = $b['kind'] ?? 'hot';
        $q = DB::table('mks_query_stats')->where('day', '>=', Clock::now()->subDays((int) ($b['days'] ?? 30))->toDateString())->groupBy('norm_term')
            ->selectRaw('norm_term, max(term) as term, sum(searches) as searches, sum(zero_count) as zero, sum(low_count) as low, sum(companies) as companies');
        $kind === 'zero' && $q->havingRaw('sum(zero_count) > 0');
        $kind === 'demand' && $q->havingRaw('sum(zero_count) + sum(low_count) > 0');
        $rows = $q->orderByDesc($kind === 'hot' ? 'searches' : 'companies')->limit(200)->get();

        return Api::ok(['kind' => $kind, 'items' => $rows->map(fn ($x) => ['term' => $x->term, 'norm_term' => $x->norm_term, 'searches' => (int) $x->searches, 'zero_results' => (int) $x->zero,
            'low_results' => (int) $x->low, 'companies' => (int) $x->companies])->all()]);
    }

    public function weights(): JsonResponse
    {
        return Api::ok(['weights' => $this->settings->weights(), 'defaults' => DiscoverySettings::WEIGHTS]);
    }

    public function saveWeights(Request $r): JsonResponse
    {
        return Api::ok(['weights' => $this->settings->saveWeights((array) $r->validate(['weights' => 'required|array'])['weights'], Ctx::userId($r))]);
    }

    public function reindex(Request $r, SearchIndex $index, Ranker $ranker): JsonResponse
    {
        $b = $r->validate(['product_id' => 'nullable|integer|min:1']);
        if (! empty($b['product_id'])) {
            return Api::ok(['product_id' => (int) $b['product_id'], 'indexed' => $index->reindex((int) $b['product_id'])]);
        }

        return Api::ok($index->reindexAll() + ['ranked' => $ranker->run()['products']]);
    }

    // ---- 评价与问答 ----

    public function feedbackReviews(Request $r): JsonResponse
    {
        $q = DB::table('mks_reviews')->orderByDesc('id');
        $q->where('status', strtoupper((string) $r->query('status', 'PENDING')));
        $r->filled('product_id') && $q->where('product_id', (int) $r->query('product_id'));

        return Api::ok(Api::page($q, $r, fn ($x) => $this->reviews->shape((int) $x->id) + ['company_id' => (int) $x->company_id, 'moderation' => $x->moderation,
            'hidden_reason' => $x->hidden_reason, 'owner_partner_id' => (int) $x->owner_partner_id]));
    }

    public function moderateReview(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['action' => 'required|in:approve,reject,hide,restore', 'reason' => 'nullable|string|max:255']);
        if ($b['action'] === 'hide' && empty($b['reason'])) {
            throw MarketException::validation(['reason' => ['隐藏要写原因（留痕）']]);
        }

        return Api::ok($this->reviews->moderate($id, $b['action'], Ctx::userId($r), $b['reason'] ?? null));
    }

    /** 自营商品（owner_partner_id = 0）由平台回复 */
    public function replyReview(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->reviews->reply($id, 0, Ctx::userId($r), (string) $r->validate(['content' => 'required|string|min:2|max:1000'])['content']));
    }

    public function reports(Request $r): JsonResponse
    {
        $q = DB::table('mks_review_reports')->where('status', strtoupper((string) $r->query('status', 'PENDING')))->orderBy('id');

        return Api::ok(Api::page($q, $r, fn ($x) => ['id' => (int) $x->id, 'review' => $this->reviews->shape((int) $x->review_id), 'reporter_partner_id' => (int) $x->reporter_partner_id,
            'reason' => $x->reason, 'detail' => $x->detail, 'status' => $x->status, 'decision_note' => $x->decision_note, 'created_at' => (string) $x->created_at]));
    }

    public function decideReport(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['uphold' => 'required|boolean', 'note' => 'nullable|string|max:255']);

        return Api::ok($this->reviews->decideReport($id, (bool) $b['uphold'], Ctx::userId($r), $b['note'] ?? null));
    }

    public function feedbackQuestions(Request $r): JsonResponse
    {
        $q = DB::table('mks_questions')->where('status', strtoupper((string) $r->query('status', 'PENDING')))->orderByDesc('id');

        return Api::ok(Api::page($q, $r, fn ($x) => $this->questions->shape((int) $x->id)));
    }

    public function moderateQuestion(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->questions->moderate($id, (string) $r->validate(['action' => 'required|in:approve,hide,restore'])['action']));
    }
}
