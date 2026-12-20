<?php

namespace Tests\Modules\MarketListing;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\MarketListing\Services\MarketStateSync;
use Database\Seeders\MarketListingSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Score\ScoreTestCase;

/**
 * MB · MarketListing：P1 卖家上下文、P2 定价上下文、P3 配额、P4 作品同意、P5 状态联动、billing 欠款事件、评分事件识别。
 */
class MarketListingTest extends ScoreTestCase
{
    /** receivable-summary 的应答：null = billing 返回 503 */
    protected ?array $receivable = ['has_overdue_debt' => false, 'net_receivable_cents' => 0, 'unsettled_cents' => 0, 'overdue_debt_cents' => 0];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(MarketListingSeeder::class);
        $prev = $this->billingHook;
        $this->billingHook = function (string $method, string $path, array $body) use ($prev) {
            if ($method === 'GET' && preg_match('#^/partners/\d+/receivable-summary$#', $path)) {
                return $this->receivable === null ? Http::response(['code' => 'ERR', 'message' => 'down'], 503) : Http::response(['code' => 'OK', 'data' => $this->receivable]);
            }

            return $prev ? $prev($method, $path, $body) : null;
        };
    }

    private function url(string $p): string
    {
        return '/api/v1/internal/partner/market/'.$p;
    }

    public function test_internal_token_required(): void
    {
        // partner 的 partner.internal 中间件对缺口令统一回 403 PARTNER_FORBIDDEN
        $this->getJson($this->url('seller-context?company_id=5'))->assertStatus(403);
    }

    public function test_seller_context_not_partner_404_and_shape(): void
    {
        $this->getJson($this->url('seller-context?company_id=999'), $this->internal())->assertStatus(404)->assertJsonPath('code', 'PARTNER_NOT_FOUND');
        $mid = $this->activeMembership(501, 'SW_SP', 'SW_CERT');
        $sid = $this->subjectId($mid);
        $d = $this->getJson($this->url('seller-context?company_id=501&user_id=7'), $this->internal())->assertOk()->json('data');
        $this->assertSame($sid, $d['subject_id']);
        $this->assertSame('CERTIFIED', $d['memberships'][0]['level']);
        $this->assertSame(['limit' => 20, 'used' => 0], $d['quota']['p_market_listings']);
        $this->assertSame(5, $d['quota']['p_market_bundles']['limit']);
        $this->assertArrayHasKey('deposit', $d);
        $this->assertSame(false, $d['receivable']['has_overdue_debt']);
    }

    public function test_pricing_context_picks_listing_membership(): void
    {
        $mid = $this->activeMembership(502, 'SW_SP', 'SW_GOLD');
        $sid = $this->subjectId($mid);
        $d = $this->getJson($this->url('pricing-context?subject_id='.$sid), $this->internal())->assertOk()->json('data');
        $this->assertSame($mid, $d['membership_id']);
        $this->assertSame('GOLD', $d['level']);
        $this->assertSame('SW_GOLD', $d['plan_code']);
        $this->getJson($this->url('pricing-context?subject_id='.$sid.'&membership_id=99999'), $this->internal())->assertStatus(422);
    }

    public function test_quota_acquire_idempotent_and_exceeded_402(): void
    {
        $sid = $this->subjectId($this->activeMembership(503, 'SW_SP', 'SW_CERT'));
        $body = ['subject_id' => $sid, 'key' => 'p_market_bundles', 'idempotency_key' => 'b1'];
        $this->postJson($this->url('listing-quota/acquire'), $body, $this->internal())->assertOk();
        $this->postJson($this->url('listing-quota/acquire'), $body, $this->internal())->assertOk(); // 同键重放不重复占
        $this->assertSame(1, $this->getJson($this->url('seller-context?company_id=503'), $this->internal())->json('data.quota.p_market_bundles.used'));
        for ($i = 2; $i <= 5; $i++) {
            $this->postJson($this->url('listing-quota/acquire'), ['idempotency_key' => 'b'.$i] + $body, $this->internal())->assertOk();
        }
        $this->postJson($this->url('listing-quota/acquire'), ['idempotency_key' => 'b6'] + $body, $this->internal())
            ->assertStatus(402)->assertJsonPath('code', 'LISTING_QUOTA_EXCEEDED')->assertJsonPath('data.limit', 5);
        $this->postJson($this->url('listing-quota/release'), ['idempotency_key' => 'b1'] + $body, $this->internal())->assertOk();
        $this->postJson($this->url('listing-quota/acquire'), ['idempotency_key' => 'b6'] + $body, $this->internal())->assertOk();
        // 标准档上架数 0：直接 402
        $std = $this->subjectId($this->activeMembership(504));
        $this->postJson($this->url('listing-quota/acquire'), ['subject_id' => $std, 'key' => 'p_market_listings', 'idempotency_key' => 'x'], $this->internal())->assertStatus(402);
        // 不认识的键 422
        $this->postJson($this->url('listing-quota/acquire'), ['subject_id' => $std, 'key' => 'p_outreach_daily', 'idempotency_key' => 'x'], $this->internal())->assertStatus(422);
    }

    public function test_category_whitelist_overwrite(): void
    {
        $sid = $this->subjectId($this->activeMembership(505, 'SW_SP', 'SW_CERT'));
        $this->putJson($this->url('category-whitelist'), ['subject_id' => $sid, 'category_ids' => [3, 5]], $this->internal())->assertStatus(422); // 没 operator_id
        $this->putJson($this->url('category-whitelist'), ['subject_id' => $sid, 'category_ids' => [3, 5], 'operator_id' => 900], $this->internal())->assertOk()->assertJsonPath('data.category_ids', [3, 5]);
        $this->putJson($this->url('category-whitelist'), ['subject_id' => $sid, 'category_ids' => [5, 8], 'operator_id' => 900], $this->internal())->assertOk()->assertJsonPath('data.category_ids', [5, 8]);
        $this->getJson($this->url('category-whitelist?subject_id='.$sid), $this->internal())->assertJsonPath('data.category_ids', [5, 8]);
    }

    private function delegation(int $sid, int $customer, string $reuse = 'generic_only', array $types = ['build_new'], string $status = 'COMPLETED'): int
    {
        static $n = 0;
        $n++;

        return (int) DB::table('dlg_delegations')->insertGetId(['no' => 'DLGT'.$n.uniqid(), 'customer_company_id' => $customer, 'partner_subject_id' => $sid, 'partner_name' => '测试伙伴',
            'types' => json_encode($types), 'scope_json' => '{}', 'status' => $status, 'reuse_consent' => $reuse, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_work_consent_flow_and_isolation(): void
    {
        $sid = $this->subjectId($this->activeMembership(506, 'SW_SP', 'SW_CERT'));
        $other = $this->subjectId($this->activeMembership(507, 'SW_SP', 'SW_CERT'));
        $h1 = str_repeat('a', 64);
        $h2 = str_repeat('b', 64);
        // 不可复用 / 修改类 / 未验收 都不能另存
        $this->postJson($this->url('works'), ['subject_id' => $sid, 'source_delegation_id' => $this->delegation($sid, 800, 'none')], $this->internal())->assertStatus(422);
        $this->postJson($this->url('works'), ['subject_id' => $sid, 'source_delegation_id' => $this->delegation($sid, 800, 'generic_only', ['modify'])], $this->internal())->assertStatus(422);
        $this->postJson($this->url('works'), ['subject_id' => $sid, 'source_delegation_id' => $this->delegation($sid, 800, 'generic_only', ['build_new'], 'IN_PROGRESS')], $this->internal())->assertStatus(409);
        $did = $this->delegation($sid, 800);
        // 别人的委托 404
        $this->postJson($this->url('works'), ['subject_id' => $other, 'source_delegation_id' => $did], $this->internal())->assertStatus(404);
        $w = $this->postJson($this->url('works'), ['subject_id' => $sid, 'source_delegation_id' => $did, 'package_hash' => $h1], $this->internal())->assertOk()->json('data');
        $again = $this->postJson($this->url('works'), ['subject_id' => $sid, 'source_delegation_id' => $did], $this->internal())->json('data');
        $this->assertSame($w['id'], $again['id']); // 幂等
        $id = $w['id'];
        $this->getJson($this->url("works/$id/verify?subject_id=$sid&package_hash=$h1"), $this->internal())->assertJsonPath('data.reason', 'CONSENT_MISSING');
        $this->postJson($this->url("works/$id/consent-requests"), ['subject_id' => $sid], $this->internal())->assertJsonPath('data.status', 'PENDING');
        // 别的伙伴看不到、别的企业不能同意
        $this->getJson($this->url("works/$id?subject_id=$other"), $this->internal())->assertStatus(404);
        $this->postJson($this->url("works/$id/consents"), ['company_id' => 801, 'user_id' => 1, 'decision' => 'AGREE'], $this->internal())->assertStatus(404);
        // 客户视角只给同意要的信息
        $this->getJson($this->url("works/$id?company_id=800"), $this->internal())->assertOk()->assertJsonPath('data.pending_request', true)->assertJsonMissingPath('data.package_file_id');
        $this->postJson($this->url("works/$id/consents"), ['company_id' => 800, 'user_id' => 3, 'decision' => 'AGREE', 'package_hash' => $h2], $this->internal())->assertStatus(409); // 哈希对不上
        $this->postJson($this->url("works/$id/consents"), ['company_id' => 800, 'user_id' => 3, 'decision' => 'AGREE', 'package_hash' => $h1], $this->internal())->assertOk();
        $this->getJson($this->url("works/$id/verify?subject_id=$sid&package_hash=$h1"), $this->internal())->assertJsonPath('data.ok', true);
        // 换包：旧同意不算数
        $this->putJson($this->url("works/$id/package"), ['subject_id' => $sid, 'package_hash' => $h2], $this->internal())->assertOk();
        $this->getJson($this->url("works/$id/verify?subject_id=$sid&package_hash=$h2"), $this->internal())->assertJsonPath('data.ok', false);
        $this->getJson($this->url("works/$id/verify?subject_id=$sid&package_hash=$h1"), $this->internal())->assertJsonPath('data.reason', 'PACKAGE_MISMATCH');
        // full 授权不需要逐包同意
        $wf = $this->postJson($this->url('works'), ['subject_id' => $sid, 'source_delegation_id' => $this->delegation($sid, 802, 'full'), 'package_hash' => $h1], $this->internal())->json('data.id');
        $this->getJson($this->url("works/$wf/verify?subject_id=$sid&package_hash=$h1"), $this->internal())->assertJsonPath('data.reason', 'FULL_GRANT');
        $this->getJson($this->url('works?subject_id='.$sid), $this->internal())->assertJsonCount(2, 'data.items');
    }

    public function test_state_sync_emits_once_per_change(): void
    {
        $mid = $this->activeMembership(510, 'SW_SP', 'SW_CERT');
        $sid = $this->subjectId($mid);
        $sync = app(MarketStateSync::class);
        $this->assertNull($sync->sync($sid));
        app(PartnerLifecycle::class)->setFlag($mid, 'PLATFORM_FROZEN', true, 'test');
        $this->assertSame('paused', $sync->state($sid));
        $sync->sync($sid); // 监听器可能已发过；再调不会重复
        $rows = DB::table('pt_outbox')->where('kind', MarketStateSync::OUTBOX_KIND)->get();
        $this->assertCount(1, $rows);
        $p = json_decode($rows[0]->payload, true);
        $this->assertSame('membership.paused', $p['type']);
        $this->assertSame($sid, $p['subject_id']);
        app(PartnerLifecycle::class)->setFlag($mid, 'PLATFORM_FROZEN', false, 'test');
        $sync->sync($sid);
        $types = DB::table('pt_outbox')->where('kind', MarketStateSync::OUTBOX_KIND)->pluck('payload')->map(fn ($x) => json_decode($x, true)['type'])->all();
        $this->assertSame(['membership.paused', 'membership.restored'], $types);
        // 投递：没配 market 口令只记日志不抛；配了按 HTTP 结果
        MarketStateSync::deliver($p);
        config(['market_listing.market.token' => 'k', 'market_listing.market.url' => 'http://market.test']);
        Http::fake(['market.test/*' => Http::response(['code' => 'OK'], 200)]);
        MarketStateSync::deliver($p);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/api/v1/internal/market/partner-events') && $r['events'][0]['type'] === 'membership.paused');
    }

    public function test_debt_events_toggle_arrears(): void
    {
        $mid = $this->activeMembership(511, 'SW_SP', 'SW_CERT');
        $sid = $this->subjectId($mid);
        PartnerEvents::emit('billing.partner_debt.overdue', ['partner_subject_id' => $sid, 'debt_no' => 'D1'], 'debt-o-1', 'billing');
        $this->assertContains('ARREARS', $this->flags($mid));
        // 还有别的逾期：不撤
        $this->receivable = ['has_overdue_debt' => true, 'net_receivable_cents' => -100, 'unsettled_cents' => 0, 'overdue_debt_cents' => 100];
        PartnerEvents::emit('billing.partner_debt.cleared', ['partner_subject_id' => $sid, 'debt_no' => 'D1'], 'debt-c-1', 'billing');
        $this->assertContains('ARREARS', $this->flags($mid));
        $this->receivable = ['has_overdue_debt' => false, 'net_receivable_cents' => 0, 'unsettled_cents' => 0, 'overdue_debt_cents' => 0];
        PartnerEvents::emit('billing.partner_debt.cleared', ['partner_subject_id' => $sid, 'debt_no' => 'D2'], 'debt-c-2', 'billing');
        $this->assertNotContains('ARREARS', $this->flags($mid));
    }

    public function test_score_ingests_market_events(): void
    {
        $this->endShadow();
        $mid = $this->activeMembership(512, 'SW_SP', 'SW_CERT');
        $sid = $this->subjectId($mid);
        $codes = fn () => DB::table('ps_score_events')->where('subject_id', $sid)->pluck('type_code')->all();
        $post = fn (string $uid, string $type, array $payload) => $this->postJson('/api/v1/internal/partner/events', ['event_uid' => $uid, 'type' => $type, 'payload' => ['partner_subject_id' => $sid] + $payload], $this->internal(0, 'market-service'))->assertOk();
        $post('e1', 'market.product.listed', ['product_id' => 1, 'listed_count' => 1, 'first' => true]);
        $post('e2', 'market.product.listed', ['product_id' => 1, 'listed_count' => 1, 'first' => false]);
        $post('e3', 'market.product.delisted', ['product_id' => 1, 'listed_count' => 0]);
        $this->assertSame(['MARKET_LISTED'], $codes());
        $this->assertSame(3, DB::table('ps_facts')->where('subject_id', $sid)->where('fact_type', 'MARKET_LISTED_COUNT')->count());
        $post('e4', 'market.refund_rate', ['lines' => 3, 'refunded_lines' => 3, 'rate_bp' => 10000]); // 样本不够
        $post('e5', 'market.refund_rate', ['lines' => 20, 'refunded_lines' => 4, 'rate_bp' => 2000]);
        $post('e6', 'market.product.force_delisted', ['product_id' => 1, 'level' => 'SEVERE']);
        $post('e7', 'market.review.rejected', ['product_id' => 2, 'reason_group' => 'CONTENT']);
        $post('e8', 'market.plagiarism.confirmed', ['product_id' => 3]);
        $post('e9', 'market.order.completed', ['order_no' => 'MO1', 'line_no' => 1, 'amount_cents' => 100]);
        $c = $codes();
        sort($c);
        $this->assertSame(['MARKET_FORCE_DELISTED_SEVERE', 'MARKET_LISTED', 'MARKET_PLAGIARISM', 'MARKET_REFUND_RATE'], $c);
        $this->assertSame(1, DB::table('ps_facts')->where('subject_id', $sid)->where('fact_type', 'MARKET_ORDER')->count());
    }
}
