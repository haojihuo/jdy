<?php

namespace App\Modules\Discovery\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Discovery\Services\Curation;
use App\Modules\Discovery\Services\NotifyMe;
use App\Modules\Discovery\Services\Questions;
use App\Modules\Discovery\Services\Reviews;
use App\Modules\Discovery\Services\Search;
use App\Modules\Discovery\Services\Storefront;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * 企业端发现（契约 §3：/api/v1/market/{home, categories, search, topics, recommend, reviews, qa, notify-me}/**，登录用户）。
 * 企业 / 用户只取网关可信头；前端带的 industry / edition / company_age_days 只用于展示定向，不涉及权限。
 * 评价写操作要企业管理员（评价代表企业，一企业一条）；「有用」任何成员都能点。
 */
final class DiscoveryController extends Controller
{
    public function __construct(private readonly Search $search, private readonly Storefront $store, private readonly Curation $curation, private readonly Reviews $reviews,
        private readonly Questions $questions, private readonly NotifyMe $notify, private readonly Catalog $catalog) {}

    public function home(Request $r): JsonResponse
    {
        // MKI：前端只能从菜单推断 3 个开关，其余（subscription / coupon / qa / demo_trial…）和「是不是财务」随首页一起下发（MF1 §3.2、§5.2）；
        // 只给布尔开关，不含 license_enforce 档位
        $features = array_filter(app(\App\Modules\Core\Services\Features::class)->all(), 'is_bool');

        return Api::ok($this->store->home(Ctx::companyId($r), $this->viewer($r)) + ['features' => $features,
            'viewer' => ['role' => Ctx::role($r), 'finance' => Ctx::isFinance($r)]]);
    }

    public function categories(): JsonResponse
    {
        return Api::ok(['items' => $this->store->categories()]);
    }

    public function search(Request $r): JsonResponse
    {
        // FD7：类目也可以按编码传（category_code=front.website.build，或前端 ?cat= 直接带编码落到 category_id）——
        // Q1 / Q3「去应用市场找服务商」链接用前台类目编码；查不到的编码按「没有结果」处理（不退化成全部商品）
        $code = trim((string) $r->query('category_code', ''));
        $raw = $r->query('category_id');
        if ($code === '' && is_string($raw) && $raw !== '' && ! ctype_digit($raw)) {
            $code = trim($raw);
        }
        if ($code !== '') {
            $id = preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $code) === 1
                ? \Illuminate\Support\Facades\DB::table('mkt_categories')->where('code', $code)->value('id') : null;
            $r->merge(['category_id' => $id !== null ? (int) $id : -1]);
        }
        $f = $r->validate(['q' => 'nullable|string|max:64', 'type' => 'nullable|string|max:64', 'category_id' => 'nullable|integer', 'price_min' => 'nullable|integer|min:0',
            'price_max' => 'nullable|integer|min:0', 'free' => 'nullable', 'pricing_mode' => 'nullable|string|max:16', 'industry' => 'nullable|string|max:32', 'rating_min' => 'nullable|numeric|min:0|max:5',
            'installable' => 'nullable', 'partner_id' => 'nullable|integer', 'sort' => 'nullable|string|in:'.implode(',', Search::SORTS), 'page' => 'nullable|integer|min:1', 'size' => 'nullable|integer|min:1|max:50']);

        return Api::ok($this->search->search($f, Ctx::companyId($r)));
    }

    public function suggest(Request $r): JsonResponse
    {
        return Api::ok($this->search->suggest((string) $r->validate(['q' => 'required|string|max:64'])['q']));
    }

    /** AI 生成页「市场已有 N 个现成应用」 */
    public function count(Request $r): JsonResponse
    {
        return Api::ok($this->search->countFor((string) $r->validate(['q' => 'required|string|max:200'])['q'], Ctx::companyId($r)));
    }

    public function topics(Request $r): JsonResponse
    {
        return Api::ok(['items' => $this->curation->activeTopics($this->viewer($r), 50)]);
    }

    public function topic(Request $r, string $code): JsonResponse
    {
        // 前端从首页 / 列表拿到的是 id，运营链接里是 code：纯数字按 id 查
        $t = $this->curation->topic(ctype_digit($code) ? (int) $code : $code);
        $ids = array_values(array_filter(array_map(fn ($it) => ($it['kind'] ?? '') === 'product' ? (int) ($it['id'] ?? 0) : 0, $t['items'])));
        $t['products'] = $this->store->cards($ids); // 下架的商品自动不出

        return Api::ok($t);
    }

    public function recommend(Request $r): JsonResponse
    {
        $b = $r->validate(['scene' => 'nullable|string|in:home,missing,similar,co_bought,new_company', 'product_id' => 'nullable|integer|min:1', 'limit' => 'nullable|integer|min:1|max:20']);
        $scene = (string) ($b['scene'] ?? 'home');
        if (in_array($scene, ['similar', 'co_bought'], true) && empty($b['product_id'])) {
            throw MarketException::validation(['product_id' => ['这个场景要指定商品']]);
        }

        return Api::ok(['scene' => $scene, 'items' => $this->store->recommend($scene, Ctx::companyId($r), $this->viewer($r), (int) ($b['limit'] ?? 8), isset($b['product_id']) ? (int) $b['product_id'] : null)]);
    }

    // ---- 评价 ----

    public function reviews(Request $r): JsonResponse
    {
        $b = $r->validate(['product_id' => 'required|integer|min:1', 'sort' => 'nullable|in:helpful,newest', 'page' => 'nullable|integer|min:1', 'size' => 'nullable|integer|min:1|max:50']);
        $p = $this->visible((int) $b['product_id']);

        return Api::ok($this->reviews->list((int) $p['id'], (string) ($b['sort'] ?? 'helpful'), (int) ($b['page'] ?? 1), (int) ($b['size'] ?? 10), Ctx::companyId($r)));
    }

    public function eligibility(Request $r): JsonResponse
    {
        $p = $this->visible((int) $r->validate(['product_id' => 'required|integer|min:1'])['product_id']);
        $e = $this->reviews->eligibility(Ctx::companyId($r), $p);
        unset($e['license_id']);

        return Api::ok($e);
    }

    public function createReview(Request $r): JsonResponse
    {
        Ctx::requireAdmin($r);
        $b = $r->validate(['product_id' => 'required|integer|min:1', 'stars' => 'required|integer|min:1|max:5', 'dims' => 'nullable|array', 'dims.*' => 'integer|min:1|max:5',
            'content' => 'nullable|string|max:2000', 'images' => 'nullable|array|max:9', 'images.*' => 'string|max:255', 'industry' => 'nullable|string|max:32']);
        $p = $this->visible((int) $b['product_id']);

        return Api::ok($this->reviews->create($p, Ctx::companyId($r), Ctx::userId($r), $b));
    }

    public function appendReview(Request $r, int $id): JsonResponse
    {
        Ctx::requireAdmin($r);

        return Api::ok($this->reviews->append($id, Ctx::companyId($r), (string) $r->validate(['content' => 'required|string|min:2|max:2000'])['content']));
    }

    public function helpful(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->reviews->helpful($id, Ctx::companyId($r), Ctx::userId($r)));
    }

    // ---- 问答（开关 qa：路由挂 feature:qa，关着时写 403、读照常）----

    public function questions(Request $r): JsonResponse
    {
        $b = $r->validate(['product_id' => 'required|integer|min:1', 'page' => 'nullable|integer|min:1', 'size' => 'nullable|integer|min:1|max:50']);
        $p = $this->visible((int) $b['product_id']);

        return Api::ok($this->questions->list((int) $p['id'], (int) ($b['page'] ?? 1), (int) ($b['size'] ?? 10)));
    }

    public function ask(Request $r): JsonResponse
    {
        $b = $r->validate(['product_id' => 'required|integer|min:1', 'content' => 'required|string|min:4|max:500']);

        return Api::ok($this->questions->ask($this->visible((int) $b['product_id']), Ctx::companyId($r), Ctx::userId($r), $b['content']));
    }

    /** 主人身份由可信头推导：本企业的伙伴主体 = 商品主人（伙伴商品），或平台企业管理员（自营商品）——不收前端传的 is_owner */
    public function answer(Request $r, int $id): JsonResponse
    {
        $content = (string) $r->validate(['content' => 'required|string|min:2|max:1000'])['content'];
        $q = \Illuminate\Support\Facades\DB::table('mks_questions')->where('id', $id)->first() ?? throw MarketException::notFound('问题不存在');
        $owner = (int) $q->owner_partner_id;
        $isOwner = $owner > 0 ? $this->isOwner($r, $owner)
            : in_array(Ctx::companyId($r), array_map('intval', (array) config('market.platform_company_ids', [])), true) && in_array(Ctx::role($r), ['super_admin', 'admin'], true);

        return Api::ok($this->questions->answer($id, Ctx::companyId($r), Ctx::userId($r), $content, $isOwner));
    }

    // ---- 到货通知 ----

    public function notifyList(Request $r): JsonResponse
    {
        $items = $this->notify->mine(Ctx::companyId($r), Ctx::userId($r));
        // 商品订阅（收藏）带上卡片，前端「我的收藏」直接渲染；已下架的商品没有卡片（product = null）
        $cards = [];
        foreach ($this->store->cards(array_values(array_unique(array_filter(array_column($items, 'product_id'))))) as $c) {
            $cards[$c['product_id']] = $c;
        }

        return Api::ok(['items' => array_map(fn ($i) => $i + ['product' => $i['product_id'] !== null ? ($cards[$i['product_id']] ?? null) : null], $items)]);
    }

    public function notifyCreate(Request $r): JsonResponse
    {
        $b = $r->validate(['keyword' => 'nullable|required_without:product_id|string|max:64', 'product_id' => 'nullable|integer|min:1']);

        return Api::ok($this->notify->subscribe(Ctx::companyId($r), Ctx::userId($r), $b['keyword'] ?? null, isset($b['product_id']) ? (int) $b['product_id'] : null));
    }

    public function notifyCancel(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->notify->cancel($id, Ctx::companyId($r), Ctx::userId($r)));
    }

    private function visible(int $productId): array
    {
        $p = $this->catalog->product($productId);
        if ($p === null || ! in_array($p['status'], array_merge(ProductStateMachine::VISIBLE, ['OFF_SHELF']), true)) {
            throw MarketException::productNotFound();
        }

        return $p;
    }

    /** 当前企业是不是该伙伴主体且有对外答复的团队角色；partner 不可用时按「不是主人」处理（降级为已购企业身份校验） */
    private function isOwner(Request $r, int $ownerPartnerId): bool
    {
        try {
            return (int) Ctx::requireSeller($r, 'owner', 'partner_admin', 'product_ops', 'sales')['subject_id'] === $ownerPartnerId;
        } catch (MarketException) {
            return false;
        }
    }

    private function viewer(Request $r): array
    {
        return array_filter(['industry' => $r->query('industry'), 'edition' => $r->query('edition'),
            'company_age_days' => $r->query('company_age_days') !== null ? (int) $r->query('company_age_days') : null], static fn ($v) => $v !== null && $v !== '');
    }
}
