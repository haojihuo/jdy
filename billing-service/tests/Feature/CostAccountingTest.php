<?php

namespace Tests\Feature;

use App\Billing\Cost\CostAlerts;
use App\Billing\Cost\CostCollector;
use App\Billing\Cost\CostDefaults;
use App\Billing\Cost\CostReport;
use App\Billing\Cost\PriceCatalog;
use App\Billing\Cost\RateBook;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** 成本核算器（product/billing-handoff/CC-成本核算器.md） */
class CostAccountingTest extends TestCase
{
    private int $aiId = 0;

    private \Illuminate\Database\ConnectionInterface $ai;

    protected function setUp(): void
    {
        parent::setUp();
        CostDefaults::reset();
        Http::fake(['*' => Http::response(['items' => [['company_id' => 21, 'company_name' => '甲公司']]], 200)]);
        // 测试里 AI 账本默认放在同一个 sqlite 库；用 MySQL 跑时（COST_TEST_AI_DATABASE=另一个临时库）放在那个库里，
        // 免得建表的隐式提交打断 RefreshDatabase 的事务
        $aiDb = (string) env('COST_TEST_AI_DATABASE', '');
        if ($aiDb !== '') {
            config(['cost.ai_connection' => 'cost_ai_test', 'cost.ai_database' => $aiDb]);
        } else {
            config(['cost.ai_connection' => config('database.default')]);
        }
        $conn = (new \App\Billing\Cost\Sources\AiLedgerSource)->connection();
        $this->assertNotNull($conn);
        $this->ai = $conn;
        if ($aiDb !== '' && $this->ai->getSchemaBuilder()->hasTable('ai_usage_ledger')) {
            $this->ai->table('ai_usage_ledger')->delete();
            $this->ai->table('ai_gen_blueprints')->delete();
        } else {
            $this->createAiTables();
        }
        // 价目表用本模块的参考价目表（统一点数的 point_prices 在另一组用例里测）
        if (Schema::hasTable('point_prices')) {
            DB::table('point_prices')->delete();
        }
        $this->putOn(21, 'BASIC');
        $this->putOn(22, 'INTERNAL', null);
    }

    private function createAiTables(): void
    {
        $schema = $this->ai->getSchemaBuilder();
        $schema->create('ai_usage_ledger', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->char('period', 7)->default('');
            $t->string('scene', 24)->default('other');
            $t->string('ref_type', 32)->nullable();
            $t->unsignedBigInteger('ref_id')->nullable();
            $t->string('model', 64)->default('');
            $t->unsignedInteger('prompt_tokens')->default(0);
            $t->unsignedInteger('completion_tokens')->default(0);
            $t->unsignedInteger('total_tokens')->default(0);
            $t->unsignedInteger('cache_hit_tokens')->default(0);
            $t->decimal('points', 14, 4)->default(0);
            $t->timestamp('created_at')->nullable();
        });
        $schema->create('ai_gen_blueprints', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('session_id');
            $t->json('blueprint_json')->nullable();
        });
    }

    private function aiCall(int $cid, string $scene, ?string $refType, ?int $refId, string $model, int $prompt, int $hit, int $out, string $at, int $user = 7): void
    {
        $this->ai->table('ai_usage_ledger')->insert([
            'id' => ++$this->aiId, 'company_id' => $cid, 'user_id' => $user, 'scene' => $scene, 'ref_type' => $refType, 'ref_id' => $refId, 'model' => $model,
            'prompt_tokens' => $prompt, 'cache_hit_tokens' => $hit, 'completion_tokens' => $out, 'total_tokens' => $prompt + $out, 'points' => 1, 'created_at' => $at,
        ]);
    }

    private function usage(int $cid, string $meter, float $qty, string $at, ?string $refType = null, ?string $refId = null): void
    {
        static $n = 0;
        DB::table('usage_ledger')->insert([
            'company_id' => $cid, 'meter_key' => $meter, 'month' => Carbon::parse($at)->format('Ym'), 'qty' => (int) ceil($qty), 'qty_input' => $qty,
            'idempotency_key' => 'cost-test-'.(++$n), 'user_id' => 7, 'service' => 'ai-service', 'ref_type' => $refType, 'ref_id' => $refId, 'created_at' => $at,
        ]);
    }

    private function sync(): array
    {
        return app(CostCollector::class)->sync();
    }

    private function entryCost(string $source, string $sourceId): int
    {
        return (int) DB::table('cost_entries')->where('source', $source)->where('source_id', $sourceId)->value('cost_micros');
    }

    // ---------------------------------------------------------------- 权限

    public function test_only_platform_super_admin_can_read(): void
    {
        $this->getJson('/api/v1/billing/admin/cost/overview')->assertStatus(403);
        // 企业客户（不是平台）：网关不会带 X-Platform-Admin，到这里一律 403
        $this->getJson('/api/v1/billing/admin/cost/overview', $this->gw(21, 10, 'super_admin', false))->assertStatus(403)->assertJsonPath('code', 'PLATFORM_ADMIN_REQUIRED');
        $this->getJson('/api/v1/billing/admin/cost/companies', $this->gw(21, 10, 'super_admin', false))->assertStatus(403);
        // 别的企业带着 X-Platform-Admin: 1 也不行（本服务自己再核一次是不是平台企业）
        $this->getJson('/api/v1/billing/admin/cost/overview', $this->gw(21, 10, 'super_admin', true))->assertStatus(403)->assertJsonPath('code', 'PLATFORM_ADMIN_REQUIRED');
        // 平台企业的普通管理员也不行
        $this->getJson('/api/v1/billing/admin/cost/overview', $this->gw(1, 11, 'admin', true))->assertStatus(403)->assertJsonPath('code', 'COST_SUPER_ADMIN_REQUIRED');
        $this->postJson('/api/v1/billing/admin/cost/rates', ['rate_key' => 'api:sms', 'unit_yuan' => 0.01], $this->gw(1, 11, 'admin', true))->assertStatus(403);
        $this->putJson('/api/v1/billing/admin/cost/settings', ['point_yuan' => 1], $this->gw(1, 11, 'member', true))->assertStatus(403);
        // 伪造的网关口令
        $h = $this->admin();
        $h['X-Billing-Gateway-Token'] = 'wrong';
        $this->getJson('/api/v1/billing/admin/cost/overview', $h)->assertStatus(403);
        // 平台超管可以
        $this->getJson('/api/v1/billing/admin/cost/overview', $this->admin())->assertOk()->assertJsonPath('code', 'OK');
        // 企业端接口里没有成本：企业端路由下没有 cost
        $this->getJson('/api/v1/billing/cost/overview', $this->gw(21))->assertStatus(404);
    }

    public function test_cost_event_endpoint_rules(): void
    {
        Carbon::setTestNow('2026-12-20 12:00:00');
        $usersTok = str_repeat('u', 30);
        $siteTok = str_repeat('s', 30);
        config(['cost.event_tokens' => "users-service:{$usersTok},site-service:{$siteTok}"]);
        $url = '/api/v1/internal/billing/cost-events';
        $u = ['X-Cost-Event-Token' => $usersTok];
        $site = ['X-Cost-Event-Token' => $siteTok, 'X-Service-Name' => 'users-service'];
        // 没口令、公共内部口令、网关口令、错口令都不行
        $this->postJson($url, ['rate_key' => 'api:sms', 'idempotency_key' => 'x'])->assertStatus(403);
        $this->postJson($url, ['rate_key' => 'api:sms', 'idempotency_key' => 'x'], $this->internal(0, 'users-service'))->assertStatus(403);
        $this->postJson($url, ['rate_key' => 'api:sms', 'idempotency_key' => 'x'], ['X-Cost-Event-Token' => 'test-internal-token'])->assertStatus(403);
        $this->postJson($url, ['rate_key' => 'api:sms', 'idempotency_key' => 'x'], ['X-Cost-Event-Token' => 'test-gateway-token'])->assertStatus(403);
        $this->postJson($url, ['rate_key' => 'api:sms', 'idempotency_key' => 'x'], ['X-Cost-Event-Token' => str_repeat('x', 30)])->assertStatus(403);

        $this->postJson($url, ['rate_key' => 'api:sms', 'qty' => 2, 'idempotency_key' => 'reg-1'], $u)->assertOk()->assertJsonPath('data.recorded', true);
        $this->postJson($url, ['rate_key' => 'api:sms', 'qty' => 2, 'idempotency_key' => 'reg-1'], $u)->assertOk()->assertJsonPath('data.recorded', false);
        // 同一个键换个服务（哪怕自报服务名）也不会重复记
        $this->postJson($url, ['rate_key' => 'api:sms', 'qty' => 2, 'idempotency_key' => 'reg-1'], $site)->assertOk()->assertJsonPath('data.recorded', false);
        $e = DB::table('cost_entries')->where('source', 'event')->get();
        $this->assertCount(1, $e);
        $this->assertSame('sms_platform', $e[0]->action_key);
        $this->assertSame('users-service', $e[0]->service); // 身份按口令，不按自报
        $this->assertSame(140000, (int) $e[0]->cost_micros); // 2 条 × 0.07

        $this->postJson($url, ['rate_key' => 'bad key', 'idempotency_key' => 'x'], $u)->assertStatus(422);
        $this->postJson($url, ['rate_key' => 'api:sms', 'qty' => 10001, 'idempotency_key' => 'big'], $u)->assertStatus(422);
        $this->postJson($url, ['rate_key' => 'self:server', 'qty' => 50000, 'idempotency_key' => 'ok-self'], $u)->assertOk();
        $this->postJson($url, ['rate_key' => 'api:sms', 'company_id' => 777, 'idempotency_key' => 'nocomp'], $u)->assertStatus(422);
        $this->postJson($url, ['rate_key' => 'api:sms', 'company_id' => 21, 'idempotency_key' => 'comp21'], $u)->assertOk()->assertJsonPath('data.recorded', true);
        $this->postJson($url, ['rate_key' => 'api:sms', 'occurred_at' => '2026-10-01 10:00:00', 'idempotency_key' => 'old'], $u)->assertStatus(422);
        $this->postJson($url, ['rate_key' => 'api:sms', 'occurred_at' => '2026-12-20 12:10:00', 'idempotency_key' => 'future'], $u)->assertStatus(422);
        $this->postJson($url, ['rate_key' => 'api:sms', 'occurred_at' => '2026-12-20 12:04:00', 'idempotency_key' => 'skew'], $u)->assertOk();

        // P2：先报没单价的，再补单价 → priced 变真、「没有单价」预警自动关
        $this->postJson($url, ['rate_key' => 'api:zz-new', 'qty' => 3, 'idempotency_key' => 'new-1', 'occurred_at' => '2026-12-19 10:00:00'], $u)->assertOk();
        $this->assertFalse((bool) DB::table('cost_entries')->where('rate_key', 'api:zz-new')->value('priced'));
        app(CostAlerts::class)->evaluate('202612');
        $this->assertSame('open', DB::table('cost_alerts')->where('kind', 'unpriced')->where('subject', 'api:zz-new')->value('status'));
        $this->assertStringContainsString('成本先记 0', (string) DB::table('cost_alerts')->where('kind', 'unpriced')->where('subject', 'api:zz-new')->value('title'));
        $this->postJson('/api/v1/billing/admin/cost/rates', ['rate_key' => 'api:zz-new', 'name' => '新接口', 'pricing' => 'unit', 'unit_yuan' => 0.5, 'effective_from' => '2026-12-01'], $this->admin())->assertOk();
        $row = DB::table('cost_entries')->where('rate_key', 'api:zz-new')->first();
        $this->assertTrue((bool) $row->priced);
        $this->assertSame(1_500_000, (int) $row->cost_micros);
        $this->assertSame('done', DB::table('cost_alerts')->where('kind', 'unpriced')->where('subject', 'api:zz-new')->value('status'));
        Carbon::setTestNow();
    }

    public function test_month_validation_and_deleted_source_rows(): void
    {
        $this->getJson('/api/v1/billing/admin/cost/overview?month=2026-13', $this->admin())->assertStatus(422);
        $this->getJson('/api/v1/billing/admin/cost/overview?month=2026-00', $this->admin())->assertStatus(422);
        $this->getJson('/api/v1/billing/admin/cost/overview?month=2026-12', $this->admin())->assertOk();
        $this->assertSame(now()->format('Ym'), CostReport::month('202613'));

        Carbon::setTestNow('2026-12-20 12:00:00');
        $this->aiCall(21, 'insight', 'insight_turn', 1, 'deepseek-flash', 1000, 0, 100, '2026-12-19 21:00:00');
        $this->aiCall(21, 'insight', 'insight_turn', 2, 'deepseek-flash', 1000, 0, 100, '2026-12-19 21:30:00');
        $this->usage(21, 'ocr_calls', 1, '2026-12-19 09:00:00', 'tool_run', '5');
        $this->usage(21, 'df_runs', 2, '2026-12-19 09:00:00');
        $this->usage(21, 'df_runs', 3, '2026-12-19 10:00:00');
        $this->sync();
        $this->assertSame(2, DB::table('cost_runs')->where('action_key', 'ai_ask')->count());
        $this->assertEquals(5.0, (float) DB::table('cost_entries')->where('action_key', 'df_run')->value('qty'));
        // 源头删行
        $this->ai->table('ai_usage_ledger')->where('id', 2)->delete();
        DB::table('usage_ledger')->where('meter_key', 'ocr_calls')->delete();
        DB::table('usage_ledger')->where('meter_key', 'df_runs')->where('qty', 3)->delete();
        $s = $this->sync();
        $this->assertSame(3, $s['removed']);
        $this->assertNull(DB::table('cost_entries')->where('source', 'ai')->where('source_id', '2')->first());
        $this->assertSame(1, DB::table('cost_runs')->where('action_key', 'ai_ask')->count());
        $this->assertSame(0, DB::table('cost_runs')->where('action_key', 'ocr')->count());
        $this->assertEquals(2.0, (float) DB::table('cost_entries')->where('action_key', 'df_run')->value('qty'));
        $this->assertSame(0, $this->sync()['removed']);
        Carbon::setTestNow();
    }

    // ---------------------------------------------------------------- 算钱

    public function test_token_cost_with_cache_and_peak(): void
    {
        // 2026-12-19 是周六（不是高峰），2026-12-17 周四 10:00 是高峰
        $this->aiCall(21, 'insight', 'insight_turn', 1, 'deepseek-flash', 1_000_000, 400_000, 100_000, '2026-12-19 10:00:00');
        $this->aiCall(21, 'insight', 'insight_turn', 2, 'deepseek-flash', 1_000_000, 400_000, 100_000, '2026-12-17 10:00:00');
        $this->aiCall(21, 'insight', 'insight_turn', 3, 'deepseek-flash', 1_000_000, 400_000, 100_000, '2026-12-17 13:00:00');
        $this->sync();
        // 没命中 60 万 × 1 + 命中 40 万 × 0.02 + 输出 10 万 × 4 = 1.008 元
        $this->assertSame(1_008_000, $this->entryCost('ai', '1'));
        $this->assertSame(2_016_000, $this->entryCost('ai', '2'));
        $this->assertSame(1_008_000, $this->entryCost('ai', '3')); // 12–14 点不算高峰
        $this->assertTrue((bool) DB::table('cost_entries')->where('source_id', '2')->value('peak'));
        $this->assertTrue(RateBook::inPeak('1-5 09:00-12:00,14:00-18:00', Carbon::parse('2026-12-18 17:59:00')));
        $this->assertFalse(RateBook::inPeak('1-5 09:00-12:00,14:00-18:00', Carbon::parse('2026-12-18 18:00:00')));
    }

    public function test_runs_grouping_and_points_estimate(): void
    {
        // 对话改系统：5 分钟内连着的算一次
        $this->aiCall(21, 'chat', 'gen_session', 9, 'deepseek-chat', 2000, 0, 500, '2026-12-19 10:00:00');
        $this->aiCall(21, 'chat', 'gen_session', 9, 'deepseek-chat', 2000, 0, 500, '2026-12-19 10:03:00');
        $this->aiCall(21, 'chat', 'gen_session', 9, 'deepseek-chat', 2000, 0, 500, '2026-12-19 10:30:00');
        // 搭系统：一个生成会话一次，按表单数
        $this->ai->table('ai_gen_blueprints')->insert(['session_id' => 50, 'blueprint_json' => json_encode(['forms' => array_fill(0, 30, ['n' => 1])])]);
        $this->ai->table('ai_gen_blueprints')->insert(['session_id' => 50, 'blueprint_json' => json_encode(['forms' => array_fill(0, 12, ['n' => 1])])]);
        $this->ai->table('ai_gen_blueprints')->insert(['session_id' => 51, 'blueprint_json' => json_encode(['forms' => array_fill(0, 4, ['n' => 1])])]);
        foreach (['generate', 'demo', 'generate'] as $s) {
            $this->aiCall(21, $s, 'gen_session', 50, 'deepseek-flash', 10000, 2000, 3000, '2026-12-19 11:00:00');
        }
        $this->aiCall(21, 'generate', 'gen_session', 51, 'deepseek-flash', 10000, 2000, 3000, '2026-12-19 11:00:00');
        // 联网搜索：不扣点，成本 0.01 元/次
        $this->aiCall(21, 'generate', 'ai_session', 50, 'kimi-web-search', 0, 0, 0, '2026-12-19 11:00:00');
        // 页面助手（Kimi）、写死系统、平台探测
        $this->aiCall(21, 'custom_page', 'pg_page', 3, 'kimi-k3.1-pro', 30000, 20000, 1000, '2026-12-19 12:00:00');
        $this->aiCall(21, 'hardsys_pm', 'hs_system', 1, 'glm-5.3', 1000, 0, 1000, '2026-12-19 12:00:00');
        $this->aiCall(1, 'other', 'ai_model_probe', null, 'deepseek-flash', 40, 0, 5, '2026-12-19 12:00:00');
        $this->sync();

        $chat = DB::table('cost_runs')->where('action_key', 'ai_modify')->orderBy('started_at')->get();
        $this->assertCount(2, $chat);
        $this->assertSame(2, (int) $chat[0]->entries);
        $this->assertEquals(2.0, (float) $chat[0]->points);
        $builds = DB::table('cost_runs')->where('action_key', 'ai_build')->get()->keyBy('ref_id');
        $this->assertEquals(60.0, (float) $builds['50']->points); // 30 张 × 2
        $this->assertSame(3, (int) $builds['50']->entries);
        $this->assertEquals(20.0, (float) $builds['51']->points); // 4 张 × 2 = 8，起步 20
        $this->assertEquals(0.0, (float) DB::table('cost_runs')->where('action_key', 'web_search')->value('points'));
        $this->assertSame(10_000, (int) DB::table('cost_runs')->where('action_key', 'web_search')->value('cost_micros'));
        $this->assertEquals(50.0, (float) DB::table('cost_runs')->where('action_key', 'page_assist')->value('points'));
        $this->assertSame('hardsys_ai', DB::table('cost_entries')->where('model', 'glm-5.3')->value('action_key'));
        $this->assertSame('platform_ai', DB::table('cost_entries')->where('company_id', 1)->value('action_key'));
    }

    public function test_usage_meters_and_idempotent_sync(): void
    {
        $this->usage(21, 'ocr_calls', 2, '2026-12-19 09:00:00', 'tool_run', '5');
        $this->usage(21, 'asr_minutes', 0.5, '2026-12-19 09:00:00', 'asr', 'a1');
        $this->usage(21, 'sms', 3, '2026-12-19 09:00:00', 'notify_sms', 't');
        $this->usage(21, 'wps_sessions', 1, '2026-12-19 09:00:00', 'weboffice_file', 'f1');
        $this->usage(21, 'df_runs', 1, '2026-12-19 09:00:00', 'df_flow', '1');
        $this->usage(21, 'df_runs', 1, '2026-12-19 10:00:00', 'df_flow', '2');
        $this->usage(21, 'ai_points', 5, '2026-12-19 10:00:00', 'gen_session', '1');
        $this->sync();
        $this->sync();
        $by = DB::table('cost_runs')->get()->keyBy('action_key');
        $this->assertSame(300_000, (int) $by['ocr']->cost_micros);
        $this->assertEquals(10.0, (float) $by['ocr']->points);
        $this->assertSame(3_200, (int) $by['asr_minute']->cost_micros); // 一段 0.0032 元，不按分钟
        $this->assertEquals(0.5, (float) $by['asr_minute']->points);
        $this->assertSame(210_000, (int) $by['sms']->cost_micros);
        $this->assertEquals(6.0, (float) $by['sms']->points);
        $this->assertSame(100_000, (int) $by['wps_open']->cost_micros);
        $this->assertEquals(2.0, (float) $by['df_run']->qty); // 同一天合成一行
        $this->assertSame(1, DB::table('cost_entries')->where('action_key', 'df_run')->count());
        $this->assertFalse($by->has('ai_points'));
        $this->assertSame(5, DB::table('cost_entries')->count()); // ai_points 不收；再同步一次不重复
        // 新增一条再同步：只加新的
        $this->usage(21, 'df_runs', 1, '2026-12-19 11:00:00');
        $this->sync();
        $this->assertEquals(3.0, (float) DB::table('cost_runs')->where('action_key', 'df_run')->value('qty'));
    }

    public function test_storage_daily_entry(): void
    {
        DB::table('stock_report_values')->insert(['company_id' => 21, 'meter_key' => 'storage_mb', 'service' => 'oss-service', 'value' => 10240, 'created_at' => now(), 'updated_at' => now()]);
        Carbon::setTestNow('2026-12-10 08:00:00');
        $this->sync();
        $this->sync();
        $e = DB::table('cost_entries')->where('source', 'storage')->get();
        $this->assertCount(1, $e);
        // 10 G × 0.35 ÷ 31 天
        $this->assertSame((int) round(10 / 31 * 350_000), (int) $e[0]->cost_micros);
        Carbon::setTestNow();
    }

    // ---------------------------------------------------------------- 核算、预警、建议

    public function test_report_margin_alerts_and_suggestion(): void
    {
        Carbon::setTestNow('2026-12-20 12:00:00');
        // 收费企业 21：页面助手用 Kimi 输出很多，成本高 → 毛利不够
        foreach (range(1, 4) as $i) {
            $this->aiCall(21, 'custom_page', 'pg_page', $i, 'kimi-k3.1-pro', 200_000, 0, 30_000, '2026-12-19 1'.$i.':00:00');
        }
        // 内部企业 22：问数，便宜；不收费
        $this->aiCall(22, 'insight', 'insight_turn', 70, 'deepseek-v4-flash', 3000, 1000, 500, '2026-12-19 21:00:00');
        $this->sync();
        $alerts = app(CostAlerts::class);
        $alerts->evaluate('202612');

        $ov = $this->getJson('/api/v1/billing/admin/cost/overview?month=2026-12', $this->admin())->assertOk()->json('data');
        // 每次成本：20 万 × 13 + 3 万 × 68 = 2.6 + 2.04 = 4.64 元；4 次 = 18.56 元；收 50 点 × 0.07 × 4 = 14 元
        $this->assertEquals(200.0, $ov['cards']['points']);
        $this->assertEquals(14.0, $ov['cards']['revenue_yuan']);
        $this->assertEquals(18.56, $ov['cards']['charging_cost_yuan']);
        $this->assertGreaterThan(0, $ov['cards']['internal_cost_yuan']);
        $this->assertSame('estimate', $ov['points_mode']);
        // 不收费企业单独列
        $this->assertSame([21], array_column($ov['top_companies'], 'company_id'));
        $this->assertSame([22], array_column($ov['top_internal'], 'company_id'));
        $this->assertCount(6, $ov['trend']);

        $actions = collect($this->getJson('/api/v1/billing/admin/cost/actions?month=202612', $this->admin())->assertOk()->json('data.items'))->keyBy('action_key');
        $pa = $actions['page_assist'];
        $this->assertSame('loss', $pa['status']);
        // 建议 = ceil(50 × 3 × 成本 ÷ 收入) = ceil(150 × 18.56 ÷ 14) = 199
        $this->assertSame(199, $pa['suggested_points']);

        $companies = collect($this->getJson('/api/v1/billing/admin/cost/companies?month=202612', $this->admin())->assertOk()->json('data.items'))->keyBy('company_id');
        $this->assertSame('甲公司', $companies[21]['name']);
        $this->assertTrue($companies[21]['charging']);
        $this->assertFalse($companies[22]['charging']);
        $this->assertEquals(0.0, $companies[22]['revenue_yuan']);

        $open = collect($this->getJson('/api/v1/billing/admin/cost/alerts', $this->admin())->assertOk()->json('data.items'));
        $this->assertTrue($open->contains(fn ($a) => $a['kind'] === 'action_margin' && $a['subject'] === 'page_assist' && $a['level'] === 'danger'));
        $this->assertTrue($open->contains(fn ($a) => $a['kind'] === 'company_loss' && $a['subject'] === '21'));

        // 标记处理后不再自动打开
        $id = $open->firstWhere('kind', 'action_margin')['id'];
        $this->postJson("/api/v1/billing/admin/cost/alerts/{$id}/done", [], $this->admin())->assertOk();
        $alerts->evaluate('202612');
        $this->assertSame('done', DB::table('cost_alerts')->where('id', $id)->value('status'));

        // 其余视图都能出
        $this->getJson('/api/v1/billing/admin/cost/models?month=202612', $this->admin())->assertOk()->assertJsonPath('data.items.0.model', 'kimi-k3.1-pro');
        $this->getJson('/api/v1/billing/admin/cost/services?month=202612', $this->admin())->assertOk();
        $this->getJson('/api/v1/billing/admin/cost/plans?month=202612', $this->admin())->assertOk();
        $this->getJson('/api/v1/billing/admin/cost/companies/21?month=202612', $this->admin())->assertOk()->assertJsonPath('data.company.company_id', 21);
        $this->getJson('/api/v1/billing/admin/cost/sources?month=202612', $this->admin())->assertOk();
        $exp = $this->getJson('/api/v1/billing/admin/cost/export?month=2026-12', $this->admin())->assertOk()->json('data');
        $this->assertSame('成本核算-2026-12.xlsx', $exp['filename']);
        $this->assertGreaterThanOrEqual(7, count($exp['sheets']));
        $this->assertDatabaseHas('audit_logs', ['action' => 'cost.export']);

        // 月报
        $alerts->monthlyReport('202612');
        $this->getJson('/api/v1/billing/admin/cost/reports', $this->admin())->assertOk()->assertJsonPath('data.items.0.month', '2026-12');
        $this->assertDatabaseHas('cost_alerts', ['kind' => 'monthly_report', 'month' => '202612']);
        Carbon::setTestNow();
    }

    public function test_rate_change_recomputes_and_unknown_model_alert(): void
    {
        Carbon::setTestNow('2026-12-20 12:00:00');
        $this->aiCall(21, 'insight', 'insight_turn', 1, 'mystery-model', 10000, 0, 1000, '2026-12-19 21:00:00');
        $this->aiCall(21, 'report', 'report', 2, 'deepseek-v4-flash', 100_000, 0, 10_000, '2026-12-19 21:00:00');
        $this->sync();
        $this->assertFalse((bool) DB::table('cost_entries')->where('model', 'mystery-model')->value('priced'));
        app(CostAlerts::class)->evaluate('202612');
        $this->assertDatabaseHas('cost_alerts', ['kind' => 'unpriced', 'subject' => 'mystery-model', 'status' => 'open']);

        // 试算不留痕
        $before = DB::table('cost_rates')->count();
        $this->postJson('/api/v1/billing/admin/cost/rates/preview', ['rate_key' => 'model:deepseek-v4-flash', 'in_miss_yuan' => 100, 'out_yuan' => 400, 'effective_from' => '2026-12-01'], $this->admin())
            ->assertOk()->assertJsonPath('data.entries', 1);
        $this->assertSame($before, DB::table('cost_rates')->count());
        $this->assertSame(0, DB::table('cost_alerts')->where('kind', 'rate_change')->count());

        // 给没定价的模型加价 → 那笔明细换成新价
        $this->postJson('/api/v1/billing/admin/cost/rates', ['rate_key' => 'model:mystery-model', 'name' => '神秘模型', 'in_miss_yuan' => 2, 'in_hit_yuan' => 0.5, 'out_yuan' => 8, 'effective_from' => '2026-12-01', 'is_estimate' => false], $this->admin())->assertOk();
        $e = DB::table('cost_entries')->where('model', 'mystery-model')->first();
        $this->assertTrue((bool) $e->priced);
        $this->assertSame('model:mystery-model', $e->rate_key);
        $this->assertSame(28_000, (int) $e->cost_micros); // 1 万 × 2 + 1 千 × 8 = 0.028 元
        $this->assertSame('done', DB::table('cost_alerts')->where('kind', 'unpriced')->value('status'));

        // DeepSeek 大涨价 → 报告跌破 3 倍 → 提示调价
        $res = $this->postJson('/api/v1/billing/admin/cost/rates', ['rate_key' => 'model:deepseek-v4-flash', 'in_miss_yuan' => 100, 'out_yuan' => 400, 'effective_from' => '2026-12-01'], $this->admin())->assertOk()->json('data');
        $report = collect($res['impact'])->firstWhere('action_key', 'ai_report');
        $this->assertNotNull($report['suggested_points']);
        $this->assertGreaterThan(5, $report['suggested_points']);
        $this->assertDatabaseHas('cost_alerts', ['kind' => 'rate_change', 'level' => 'warn']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'cost.rate.save', 'target_id' => 'model:deepseek-v4-flash']);
        // 旧版本还在（历史可查），新版本从 12-01 生效
        $rates = collect($this->getJson('/api/v1/billing/admin/cost/rates', $this->admin())->assertOk()->json('data.items'))->keyBy('rate_key');
        $this->assertCount(2, $rates['model:deepseek-v4-flash']['history']);
        $this->assertEquals(100.0, $rates['model:deepseek-v4-flash']['current']['in_miss_yuan']);

        $this->postJson('/api/v1/billing/admin/cost/rates', ['rate_key' => 'model:x', 'peak_windows' => 'rm -rf'], $this->admin())->assertStatus(422);
        Carbon::setTestNow();
    }

    public function test_price_table_allocation_and_settings(): void
    {
        Carbon::setTestNow('2026-12-20 12:00:00');
        $this->aiCall(21, 'insight', 'insight_turn', 1, 'deepseek-flash', 1000, 0, 100, '2026-12-19 21:00:00', 7);
        $this->aiCall(21, 'insight', 'insight_turn', 2, 'deepseek-flash', 1000, 0, 100, '2026-12-19 21:10:00', 8);
        $this->aiCall(22, 'insight', 'insight_turn', 3, 'deepseek-flash', 1000, 0, 100, '2026-12-19 21:00:00', 9);
        $this->sync();

        $this->putJson('/api/v1/billing/admin/cost/price-table/ai_ask', ['points' => 3], $this->admin())->assertOk();
        $this->assertEquals(3.0, (float) DB::table('cost_runs')->where('ref_id', '1')->value('points'));
        $this->putJson('/api/v1/billing/admin/cost/price-table/docgen', ['points' => 3], $this->admin())->assertStatus(422);
        $this->putJson('/api/v1/billing/admin/cost/price-table/nope', ['points' => 3], $this->admin())->assertStatus(404);

        $fixed = [['name' => '服务器', 'monthly_yuan' => 3100, 'is_estimate' => true]];
        $this->putJson('/api/v1/billing/admin/cost/allocation', ['fixed_costs' => $fixed, 'allocation_rule' => 'calls', 'allocate_internal' => true], $this->admin())->assertOk();
        // 12 月过了 20 天：3100 × 20 / 31 = 2000
        $p = $this->getJson('/api/v1/billing/admin/cost/allocation?month=2026-12', $this->admin())->assertOk()->json('data.preview');
        $this->assertEquals(2000.0, $p['fixed_month_yuan']);
        $by = collect($p['items'])->keyBy('company_id');
        $this->assertEqualsWithDelta(1333.33, $by[21]['alloc_yuan'], 0.02); // 调用量 2 : 1
        $this->assertEqualsWithDelta(666.67, $by[22]['alloc_yuan'], 0.02);
        $even = collect($this->getJson('/api/v1/billing/admin/cost/allocation?month=2026-12&rule=even', $this->admin())->json('data.preview.items'))->keyBy('company_id');
        $this->assertEquals(1000.0, $even[21]['alloc_yuan']);
        $users = collect($this->getJson('/api/v1/billing/admin/cost/allocation?month=2026-12&rule=users', $this->admin())->json('data.preview.items'))->keyBy('company_id');
        $this->assertEqualsWithDelta(1333.33, $users[21]['alloc_yuan'], 0.02); // 2 人 : 1 人
        $only = collect($this->getJson('/api/v1/billing/admin/cost/allocation?month=2026-12&include_internal=0', $this->admin())->json('data.preview.items'))->keyBy('company_id');
        $this->assertEquals(2000.0, $only[21]['alloc_yuan']);
        $this->assertFalse($only->has(22));

        $this->putJson('/api/v1/billing/admin/cost/settings', ['point_yuan' => 0.1, 'target_multiple' => 4], $this->admin())->assertOk()->assertJsonPath('data.point_yuan', 0.1);
        $this->putJson('/api/v1/billing/admin/cost/settings', ['point_yuan' => -1], $this->admin())->assertStatus(422);
        $this->putJson('/api/v1/billing/admin/cost/allocation', ['fixed_costs' => $fixed, 'allocation_rule' => 'random', 'allocate_internal' => true], $this->admin())->assertStatus(422);
        $this->assertDatabaseHas('audit_logs', ['action' => 'cost.allocation.save']);
        Carbon::setTestNow();
    }

    // ---------------------------------------------------------------- 和统一点数对接

    public function test_points_tables_take_over_when_present(): void
    {
        if (! Schema::hasTable('point_prices')) {
            Schema::create('point_prices', function (Blueprint $t): void {
                $t->id();
                $t->string('action', 48);
                $t->string('name', 64);
                $t->string('category', 32)->default('');
                $t->string('unit', 16)->default('次');
                $t->unsignedInteger('points')->default(0);
                $t->unsignedInteger('min_points')->default(0);
                $t->unsignedInteger('extra_per_chars')->default(0);
                $t->unsignedInteger('extra_points')->default(0);
                $t->unsignedInteger('extra_max')->default(0);
                $t->boolean('billable')->default(true);
                $t->string('note', 255)->nullable();
                $t->integer('sort')->default(0);
                $t->timestamp('effective_at');
                $t->unsignedTinyInteger('status')->default(1);
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('point_events')) {
            Schema::create('point_events', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('company_id');
                $t->string('kind', 16);
                $t->string('action', 48)->nullable();
                $t->decimal('points', 20, 4)->default(0);
                $t->string('service', 48)->default('');
                $t->string('request_id', 128)->nullable();
                $t->string('ref_type', 48)->nullable();
                $t->string('ref_id', 128)->nullable();
                $t->boolean('exempt')->default(false);
                $t->bigInteger('cost_micros')->nullable();
                $t->json('cost_detail')->nullable();
                $t->timestamp('cost_recorded_at')->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
        DB::table('point_prices')->insert(['action' => 'ai_report', 'name' => 'AI 报告', 'unit' => '份', 'points' => 8, 'billable' => true, 'effective_at' => '2026-01-01 00:00:00', 'status' => 1]);
        $this->assertSame('point_prices', (new PriceCatalog)->source());
        $this->putJson('/api/v1/billing/admin/cost/price-table/ai_report', ['points' => 3], $this->admin())->assertStatus(409);

        Carbon::setTestNow('2026-12-20 12:00:00');
        // 19 号统一点数上线（第一条扣点流水），20 号起按实扣；19 号当天仍按价目表估
        $this->aiCall(21, 'report', 'report', 33, 'deepseek-v4-flash', 1000, 0, 100, '2026-12-19 21:00:00');
        DB::table('point_events')->insert(['company_id' => 21, 'kind' => 'CHARGE', 'action' => 'ai_report', 'points' => -8, 'service' => 'ai-service', 'request_id' => 'r1', 'ref_type' => 'report', 'ref_id' => '33', 'created_at' => '2026-12-19 21:00:01']);
        DB::table('point_events')->insert(['company_id' => 21, 'kind' => 'HOLD', 'action' => 'ai_report', 'points' => 0, 'service' => 'ai-service', 'created_at' => '2026-12-19 21:00:00']);
        $this->aiCall(21, 'report', 'report', 34, 'deepseek-v4-flash', 1000, 0, 100, '2026-12-20 09:00:00');
        DB::table('point_events')->insert(['company_id' => 21, 'kind' => 'CHARGE', 'action' => 'ai_report', 'points' => -8, 'service' => 'ai-service', 'request_id' => 'r2', 'ref_type' => 'report', 'ref_id' => '34', 'created_at' => '2026-12-20 09:00:01']);
        // 20 号这次没扣点（免扣 / 失败退回）：上线后不再按价目表估
        $this->aiCall(21, 'report', 'report', 35, 'deepseek-v4-flash', 1000, 0, 100, '2026-12-20 10:00:00');
        // 一条被统一点数那边删掉的测试流水
        DB::table('point_events')->insert(['id' => 900, 'company_id' => 99, 'kind' => 'CHARGE', 'action' => 'ai_report', 'points' => -5, 'service' => 'ai-service', 'created_at' => '2026-12-20 08:00:00']);
        $s = $this->sync();
        $this->assertSame(3, $s['points']);
        $this->assertSame(2, $s['backfilled']);
        DB::table('point_events')->where('id', 900)->delete();
        $this->assertSame(1, $this->sync()['points_pruned']);
        $this->assertSame(24.0, (float) DB::table('cost_runs')->where('action_key', 'ai_report')->sum('points')); // 估算也用统一点数的价（8）
        $this->assertNotNull(DB::table('point_events')->where('kind', 'CHARGE')->where('ref_id', '33')->value('cost_micros'));
        $report = app(CostReport::class);
        $this->assertSame('2026-12-20', $report->ledgerSince());
        $this->assertSame('mixed', $report->pointsMode('202612'));
        $this->assertSame('ledger', $report->pointsMode('202701'));
        $this->assertSame('estimate', $report->pointsMode('202611'));
        $ov = $this->getJson('/api/v1/billing/admin/cost/overview?month=2026-12', $this->admin())->assertOk()->json('data');
        $this->assertSame('mixed', $ov['points_mode']);
        $this->assertEquals(16.0, $ov['cards']['points']); // 19 号估 8 + 20 号实扣 8；20 号没扣的那次不算
        $act = collect($this->getJson('/api/v1/billing/admin/cost/actions?month=2026-12', $this->admin())->json('data.items'))->keyBy('action_key')['ai_report'];
        $this->assertEquals(24.0, $act['points']); // 按动作一律按价目表看
        $this->assertEquals(16.0, $act['ledger_points']);
        Carbon::setTestNow();
    }
}
