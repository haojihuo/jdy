<?php

namespace Tests\Modules\Discovery;

use App\Modules\Core\Contracts\PromotedListings;
use App\Modules\Core\Services\Features;
use App\Modules\Discovery\Services\Questions;
use App\Modules\Discovery\Services\Ranker;
use App\Modules\Discovery\Services\SearchIndex;
use Database\Seeders\DiscoverySeeder;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Listing\MbFakes;
use Tests\TestCase;

/**
 * MB · Discovery：索引只收在售、字段词表命中、同义词、零结果与需求热词、搜不到的出路、推广 ≤ 3 且标记、
 * 评价资格 / 一企业一条 / 机审 / 主人回复一次 / 举报成立隐藏、问答开关与超时事件、到货通知、坑位专题状态机与权限。
 */
final class DiscoveryTest extends TestCase
{
    use MbFakes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DiscoverySeeder::class);
        $this->fakeUpstreams();
        $this->partner(301, 31);
    }

    private function listed(array $p = [], ?array $inv = null): int
    {
        [$pid, , $vid] = $this->makeProduct($p + ['owner_partner_id' => 31, 'owner_company_id' => 301, 'title' => '隐患排查治理', 'first_listed_at' => now()]);
        DB::table('mkt_product_versions')->where('id', $vid)->update(['inventory_json' => json_encode($inv ?? $this->inventory(), JSON_UNESCAPED_UNICODE)]);
        app(SearchIndex::class)->reindex($pid);

        return $pid;
    }

    /** FD7：「去应用市场找服务商」用前台类目编码（?cat=front.website.build → category_id 编码 / category_code）也能筛 */
    public function test_search_by_category_code(): void
    {
        $root = DB::table('mkt_categories')->insertGetId(['code' => 'fd7.front', 'kind' => 'FRONT', 'parent_id' => null, 'name' => 'FD7 前台', 'sort' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $leaf = DB::table('mkt_categories')->insertGetId(['code' => 'fd7.front.build', 'kind' => 'FRONT', 'parent_id' => $root, 'name' => 'FD7 代建', 'sort' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $in = $this->listed();
        $out = $this->listed(['title' => '设备点检', 'owner_partner_id' => 0, 'owner_company_id' => 1], $this->inventory(['设备编号'], '设备点检表'));
        DB::table('mkt_product_categories')->insert(['product_id' => $in, 'category_id' => $leaf]);
        app(SearchIndex::class)->reindex($in);

        foreach (['category_id=fd7.front.build', 'category_code=fd7.front.build', 'category_id='.$leaf, 'category_code=fd7.front'] as $qs) {
            $ids = array_column($this->getJson('/api/v1/market/search?'.$qs, $this->gw(5))->assertOk()->json('data.items'), 'product_id');
            $this->assertContains($in, $ids, $qs);
            $this->assertNotContains($out, $ids, $qs);
        }
        // 查不到的编码：没有结果（不退化成全部）；不合格的编码同样
        $this->getJson('/api/v1/market/search?category_id=no.such.cat', $this->gw(5))->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/api/v1/market/search?category_code=%27%3Bdrop', $this->gw(5))->assertOk()->assertJsonPath('data.total', 0);
    }

    public function test_search_field_terms_synonyms_zero_results_and_index_follows_status(): void
    {
        $pid = $this->listed();
        $other = $this->listed(['title' => '设备点检', 'owner_partner_id' => 0, 'owner_company_id' => 1], $this->inventory(['设备编号', '点检结果'], '设备点检表'));

        $res = $this->getJson('/api/v1/market/search?q=隐患等级', $this->gw(5))->assertOk();
        $this->assertSame($pid, $res->json('data.items.0.product_id'));
        $this->assertSame('隐患等级', $res->json('data.items.0.hits.0.term'));
        $this->assertSame('隐患登记', $res->json('data.items.0.hits.0.location'));
        // 同义词：「巡检」→「点检」
        $this->assertContains($other, array_column($this->getJson('/api/v1/market/search?q=巡检', $this->gw(5))->json('data.items'), 'product_id'));
        // 零结果：给三条出路并记统计
        $this->getJson('/api/v1/market/search?q=宠物医院', $this->gw(5))->assertOk()->assertJsonPath('data.total', 0)->assertJsonPath('data.fallbacks.ai_generate.prompt', '宠物医院');
        $this->assertSame(1, (int) DB::table('mks_query_stats')->where('norm_term', '宠物医院')->value('zero_count'));
        // 需求热词：伙伴只看到词与热度
        $hot = $this->getJson('/api/v1/market/partner/hot-terms', $this->gw(301))->assertOk()->json('data.items');
        $this->assertSame('宠物医院', $hot[0]['term']);
        $this->assertArrayNotHasKey('companies', $hot[0]);
        // 下架 → 立刻搜不到
        app(\App\Modules\Catalog\Services\ProductStateMachine::class)->transition($pid, 'OFF_SHELF', '下架');
        $this->assertFalse(DB::table('mks_search_docs')->where('product_id', $pid)->exists());
        $this->getJson('/api/v1/market/search?q=隐患等级', $this->gw(5))->assertJsonPath('data.total', 0);
        // K14：服务商品不能单独卖时不出现在结果里
        $svc = $this->listed(['title' => '隐患整改服务', 'product_type' => 'SERVICE']);
        $this->assertNotContains($svc, array_column($this->getJson('/api/v1/market/search?q=隐患', $this->gw(5))->json('data.items'), 'product_id'));
        Features::override(['service_standalone' => true]);
        $this->assertContains($svc, array_column($this->getJson('/api/v1/market/search?q=隐患', $this->gw(5))->json('data.items'), 'product_id'));
    }

    public function test_promoted_at_most_three_per_page_and_marked(): void
    {
        $ids = [];
        for ($i = 0; $i < 6; $i++) {
            $ids[] = $this->listed(['title' => '台账系统'.$i]);
        }
        app()->instance(PromotedListings::class, new class($ids) implements PromotedListings
        {
            public function __construct(private array $ids) {}

            public function boosts(array $productIds, string $placement): array
            {
                return array_fill_keys(array_values(array_intersect($this->ids, $productIds)), 0.9); // 故意超上限
            }
        });
        $items = $this->getJson('/api/v1/market/search?q=台账&size=6', $this->gw(5))->assertOk()->json('data.items');
        $this->assertCount(3, array_filter(array_column($items, 'promoted')));
        $this->assertSame(0, count(array_filter(array_column($this->getJson('/api/v1/market/search?q=台账&sort=new', $this->gw(5))->json('data.items'), 'promoted'))));
    }

    public function test_reviews_eligibility_once_moderation_reply_report(): void
    {
        $pid = $this->listed();
        $lic = (int) DB::table('lic_licenses')->insertGetId(['license_no' => 'L1', 'company_id' => 5, 'product_id' => $pid, 'type' => 'PERPETUAL', 'mode' => 'COPY', 'state' => 'ACTIVE',
            'source' => 'ORDER', 'source_ref' => 'r1', 'starts_at' => now()->subDays(10), 'created_at' => now(), 'updated_at' => now()]);
        $body = ['product_id' => $pid, 'stars' => 2, 'content' => '还行，整改提醒有点慢'];
        // 没装满 7 天
        $this->postJson('/api/v1/market/reviews', $body, $this->gw(5))->assertStatus(403)->assertJsonPath('data.reason', 'NOT_INSTALLED');
        DB::table('lic_installations')->insert(['installation_id' => 'i1', 'license_id' => $lic, 'company_id' => 5, 'product_id' => $pid, 'state' => 'ACTIVE', 'installed_at' => now()->subDays(8),
            'created_at' => now(), 'updated_at' => now()]);
        // 成员不能代表企业评价
        $this->postJson('/api/v1/market/reviews', $body, $this->gw(5, 11, 'member'))->assertStatus(403);
        $rid = (int) $this->postJson('/api/v1/market/reviews', $body, $this->gw(5))->assertOk()->assertJsonPath('data.status', 'PUBLISHED')->json('data.id');
        $this->postJson('/api/v1/market/reviews', $body, $this->gw(5))->assertStatus(409);
        $this->assertTrue(DB::table('mkt_outbox')->where('payload', 'like', '%market.rating.submitted%')->exists());
        // 主人企业不能评自己
        $this->postJson('/api/v1/market/reviews', $body, $this->gw(301))->assertStatus(403);
        // 有用：每人一次
        $this->postJson('/api/v1/market/reviews/'.$rid.'/helpful', [], $this->gw(6, 20, 'member'))->assertOk()->assertJsonPath('data.added', true);
        $this->postJson('/api/v1/market/reviews/'.$rid.'/helpful', [], $this->gw(6, 20, 'member'))->assertOk()->assertJsonPath('data.added', false);
        // 主人回复一次；别的伙伴 404
        $this->partner(305, 35);
        $this->postJson('/api/v1/market/partner/reviews/'.$rid.'/reply', ['content' => '感谢反馈'], $this->gw(305))->assertStatus(404);
        $this->postJson('/api/v1/market/partner/reviews/'.$rid.'/reply', ['content' => '感谢反馈，已优化'], $this->gw(301))->assertOk();
        $this->postJson('/api/v1/market/partner/reviews/'.$rid.'/reply', ['content' => '再回复'], $this->gw(301))->assertStatus(409);
        // 举报 → 平台判定成立 → 隐藏（不进星级）
        $rep = (int) $this->postJson('/api/v1/market/partner/reviews/'.$rid.'/report', ['reason' => 'FAKE'], $this->gw(301))->assertOk()->json('data.id');
        $this->postJson('/api/v1/market/partner/reviews/'.$rid.'/report', ['reason' => 'FAKE'], $this->gw(301))->assertStatus(409);
        $this->postJson('/api/v1/market/admin/feedback/reports/'.$rep.'/decide', ['uphold' => true, 'note' => '核实为恶意'], $this->gw(301))->assertStatus(403);
        $this->postJson('/api/v1/market/admin/feedback/reports/'.$rep.'/decide', ['uphold' => true, 'note' => '核实为恶意'], $this->admin())->assertOk();
        $this->assertSame('HIDDEN', DB::table('mks_reviews')->where('id', $rid)->value('status'));
        // 非法流转：隐藏的不能再「通过」
        $this->postJson('/api/v1/market/admin/feedback/reviews/'.$rid.'/moderate', ['action' => 'approve'], $this->admin())->assertStatus(409);

        // 机审命中联系方式 → 待人审
        DB::table('lic_licenses')->insert(['license_no' => 'L2', 'company_id' => 7, 'product_id' => $pid, 'type' => 'PERPETUAL', 'mode' => 'COPY', 'state' => 'ACTIVE', 'source' => 'ORDER',
            'source_ref' => 'r2', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lic_installations')->insert(['installation_id' => 'i2', 'license_id' => $lic, 'company_id' => 7, 'product_id' => $pid, 'state' => 'ACTIVE', 'installed_at' => now()->subDays(9),
            'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/api/v1/market/reviews', ['product_id' => $pid, 'stars' => 5, 'content' => '好用 加微信 abc12345'], $this->gw(7))->assertOk()->assertJsonPath('data.status', 'PENDING');
        // 星级不足 3 条不显示
        $this->getJson('/api/v1/market/reviews?product_id='.$pid, $this->gw(5))->assertOk()->assertJsonPath('data.summary.average', null);
    }

    public function test_qa_switch_answer_rights_and_timeout_event_once(): void
    {
        $pid = $this->listed();
        $this->postJson('/api/v1/market/qa', ['product_id' => $pid, 'content' => '支持多厂区吗？'], $this->gw(5))->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED');
        $this->getJson('/api/v1/market/qa?product_id='.$pid, $this->gw(5))->assertOk();
        Features::override(['qa' => true]);
        $qid = (int) $this->postJson('/api/v1/market/qa', ['product_id' => $pid, 'content' => '支持多厂区吗？'], $this->gw(5))->assertOk()->json('data.id');
        // 没买过的企业不能答
        $this->postJson('/api/v1/market/qa/'.$qid.'/answers', ['content' => '应该支持'], $this->gw(8))->assertStatus(403);
        DB::table('mks_questions')->where('id', $qid)->update(['created_at' => now()->subHours(49)]);
        $this->assertSame(1, app(Questions::class)->sweepTimeouts());
        $this->assertSame(0, app(Questions::class)->sweepTimeouts());
        $this->assertSame(1, DB::table('mkt_outbox')->where('payload', 'like', '%market.qa.response_timeout%')->count());
        // 主人回答（身份按可信头推导）
        $this->postJson('/api/v1/market/qa/'.$qid.'/answers', ['content' => '支持，按厂区分权限'], $this->gw(301))->assertOk()->assertJsonPath('data.is_owner', true);
    }

    public function test_notify_me_on_listing_and_idempotent_subscribe(): void
    {
        $a = $this->postJson('/api/v1/market/notify-me', ['keyword' => '危化品台账'], $this->gw(5))->assertOk()->json('data.id');
        $this->assertSame($a, $this->postJson('/api/v1/market/notify-me', ['keyword' => '危化品 台账'], $this->gw(5))->json('data.id'));
        [$pid] = $this->makeProduct(['title' => '危化品台账管理', 'status' => 'APPROVED', 'owner_partner_id' => 31, 'owner_company_id' => 301]);
        app(\App\Modules\Catalog\Services\ProductStateMachine::class)->transition($pid, 'ON_SALE', '上架');
        $this->assertSame('NOTIFIED', DB::table('mks_notify_subscriptions')->where('id', $a)->value('status'));
        $this->assertTrue(DB::table('mkt_notifications')->where('event', 'market.notify_me')->where('company_id', 5)->exists());
        // 别人取消不了
        $this->deleteJson('/api/v1/market/notify-me/'.$a, [], $this->gw(6))->assertStatus(404);
        // MKI：通知链接落到前端详情页；商品订阅带 product_code 与卡片
        $this->assertStringStartsWith('/app-market/detail?code=', (string) DB::table('mkt_notifications')->where('event', 'market.notify_me')->value('link'));
        $this->postJson('/api/v1/market/notify-me', ['product_id' => $pid], $this->gw(5))->assertOk();
        $fav = collect($this->getJson('/api/v1/market/notify-me', $this->gw(5))->assertOk()->json('data.items'))->firstWhere('kind', 'PRODUCT');
        $this->assertNotNull($fav['product_code']);
        $this->assertSame($pid, $fav['product_id']);
    }

    public function test_slots_topics_home_and_rank(): void
    {
        $pid = $this->listed();
        $this->postJson('/api/v1/market/admin/slots', ['placement' => 'BANNER', 'title' => '安全月'], $this->gw(5))->assertStatus(403);
        // 付费推广坑位要开关
        $this->postJson('/api/v1/market/admin/slots', ['placement' => 'BANNER', 'title' => '推广', 'is_promoted' => true], $this->admin())->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED');
        $this->postJson('/api/v1/market/admin/slots', ['placement' => 'BANNER', 'title' => '安全月', 'product_id' => $pid, 'targeting' => ['industries' => ['化工']]], $this->admin())->assertOk();
        $tid = (int) $this->postJson('/api/v1/market/admin/topics', ['code' => 'safety', 'title' => '安全生产专题', 'items' => [['kind' => 'product', 'id' => $pid]]], $this->admin())->assertOk()->json('data.id');
        $this->getJson('/api/v1/market/topics/safety', $this->gw(5))->assertStatus(404); // 草稿前台看不到
        $this->postJson('/api/v1/market/admin/topics/'.$tid.'/status', ['status' => 'OFFLINE'], $this->admin())->assertStatus(409); // DRAFT 不能直接下线
        $this->postJson('/api/v1/market/admin/topics/'.$tid.'/status', ['status' => 'ONLINE'], $this->admin())->assertOk();
        $this->getJson('/api/v1/market/topics/safety', $this->gw(5))->assertOk()->assertJsonPath('data.products.0.product_id', $pid);

        $home = $this->getJson('/api/v1/market/home?industry=化工', $this->gw(5))->assertOk()->json('data');
        $this->assertCount(1, $home['banners']);
        $this->assertCount(0, $this->getJson('/api/v1/market/home?industry=教育', $this->gw(5))->json('data.banners'));
        $this->assertSame($pid, $home['for_you'][0]['product_id']);
        // MKI：专题按 id 也能取（前端从列表拿到的是 id）；首页带布尔开关与 viewer（MF1 §3.2）
        $this->getJson('/api/v1/market/topics/'.$tid, $this->gw(5))->assertOk()->assertJsonPath('data.code', 'safety');
        $this->assertIsBool($home['features']['qa']);
        $this->assertArrayNotHasKey('license_enforce', $home['features']);
        $this->assertArrayHasKey('finance', $home['viewer']);

        $this->assertSame(['products' => 1], app(Ranker::class)->run());
        $this->assertNotNull(DB::table('mks_rank_scores')->where('product_id', $pid)->value('base_score'));
        $this->putJson('/api/v1/market/admin/search/rank-weights', ['weights' => ['heat' => 5]], $this->admin())->assertStatus(422);
        $this->putJson('/api/v1/market/admin/search/rank-weights', ['weights' => ['heat' => 0.3]], $this->admin())->assertOk()->assertJsonPath('data.weights.heat', 0.3);
    }
}
