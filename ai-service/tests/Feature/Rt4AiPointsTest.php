<?php

namespace Tests\Feature;

use App\Billing\QuotaException;
use App\Billing\QuotaGuard;
use App\Billing\QuotaReservations;
use App\Billing\QuotaService;
use App\Billing\UsageContext;
use App\Billing\UsageRecorder;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\TokenUsage;
use App\Insight\Agent\AnswerLinks;
use App\Insight\Agent\AnswerStream;
use App\Insight\Semantic\SemanticCardBuilder;
use App\Models\AiFormSemantic;
use App\Models\AiInsightTurn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\BillingFake;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * RT4 复测发现（product/security-round/RT4-报告.md）：
 *  - RT4-2：问数并发透支——每轮只预占 1 点，同时放进来的几轮各花 10 点，billing 记到 used > limit；
 *  - RT4-6：AI 额度接口的余额比 billing 旧；
 *  - RT4-5：问数回答里模型写的外链、图片原样返回。
 */
class Rt4AiPointsTest extends TestCase
{
    use RefreshDatabase;

    private BillingFake $billing;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'deepseek.quota.enforce' => true,
            'deepseek.quota.tokens_per_point' => 1000,
            'atomic.company_url' => '',
        ]);
        Cache::flush();
        $this->billing = BillingFake::install();
        // 和 RT4 一样：上限 100，已用 80，只剩 20 点
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 100, 'used' => 80, 'unit' => '点'], 'ai_run_max_points' => ['type' => 'CAP', 'limit' => 500, 'used' => 0]]);
    }

    /** 一次模型调用花掉 $points 点（1000 token = 1 点） */
    private function spend(float $points): void
    {
        $tokens = (int) round($points * 1000);
        app(UsageRecorder::class)->record(new ChatResult('x', new TokenUsage((int) floor($tokens / 2), (int) ceil($tokens / 2), $tokens), 'deepseek-v4-flash'));
    }

    /** 门禁放进来一轮问数（和 PlanGate 一样：先挂上记账上下文，再判额预占）；被拒返回 false */
    private function admitRound(int $user): bool
    {
        UsageContext::current()->set(7, $user, UsageContext::SCENE_INSIGHT);
        try {
            app(QuotaService::class)->admit(7, 0.0, null, sha1('ask'.$user), $user, UsageContext::SCENE_INSIGHT);

            return true;
        } catch (QuotaException) {
            return false;
        }
    }

    public function test_concurrent_rounds_cannot_spend_more_than_the_balance(): void
    {
        // 6 个人同时问：都先过门禁，再各自花 10 点
        $admitted = 0;
        for ($user = 101; $user <= 106; $user++) {
            $admitted += $this->admitRound($user) ? 1 : 0;
        }

        $this->assertGreaterThanOrEqual(1, $admitted, '还有 20 点，至少放进一轮');
        $this->assertLessThanOrEqual(20, $admitted * 10, "放进了 {$admitted} 轮，每轮 10 点，会透支");
        // 放进来的那一轮占住的点数足够它花：一轮预占 20
        $this->assertSame(20.0, (float) $this->billing->calls('/reserve')[0]['body']['qty']);
    }

    public function test_round_tops_up_before_a_call_that_would_not_fit_and_stops_when_billing_refuses(): void
    {
        $this->assertTrue($this->admitRound(101));
        $guard = app(QuotaGuard::class);

        $guard->beforeModelCall();
        $this->spend(15);

        // 这一轮占的 20 点只剩 5，下一次调用至少要 22.5（最大一次 15 的 1.5 倍）：去补占，billing 没有余额 → 停
        try {
            $guard->beforeModelCall();
            $this->fail('剩下的预占不够下一次调用、又补不到，应当停下');
        } catch (QuotaException $e) {
            $this->assertSame(402, $e->status);
        }
    }

    public function test_round_tops_up_when_the_balance_allows(): void
    {
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 1000, 'used' => 0, 'unit' => '点']]);
        $this->assertTrue($this->admitRound(101));
        $guard = app(QuotaGuard::class);
        $guard->beforeModelCall();
        $this->spend(15);
        $guard->beforeModelCall();

        $reserves = array_column(array_column($this->billing->calls('/reserve'), 'body'), 'qty');
        $this->assertEquals([20, 18], $reserves);
        $this->assertSame(23.0, UsageContext::current()->round()->left() + 0.0);
    }

    public function test_usage_is_committed_against_the_round_reservations(): void
    {
        // 剩 100 点：门禁占 20，第一次花 13（从这 20 里扣，预留还剩 7 继续占着），再补占到下一次的上限，第二次花 14 跨两笔
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 100, 'used' => 0, 'unit' => '点']]);
        $this->assertTrue($this->admitRound(101));
        $guard = app(QuotaGuard::class);
        UsageContext::current()->round()->nextCallCap = 14.0;
        $guard->beforeModelCall();
        $this->spend(13);
        UsageContext::current()->round()->nextCallCap = 14.0;
        $guard->beforeModelCall(); // 剩 7 < 14：补占 7
        $this->spend(14);

        $commits = array_column($this->billing->calls('/commit'), 'body');
        $reserves = array_column(array_column($this->billing->calls('/reserve'), 'body'), 'qty');
        $this->assertEquals([20, 7], $reserves);
        // 每一份都带着预留号、只从预留里扣这次的量
        $this->assertSame([13.0, 7.0, 7.0], array_map(static fn (array $c): float => (float) $c['qty'], $commits));
        $this->assertSame(['r1', 'r1', 'r2'], array_column($commits, 'reservation_id'));
        $this->assertSame([true, true, true], array_column($commits, 'keep_reservation'));
        $this->assertSame(0.0, UsageContext::current()->round()->left() + 0.0);
    }

    public function test_usage_beyond_the_reservations_is_committed_without_one(): void
    {
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 100, 'used' => 0, 'unit' => '点']]);
        $this->assertTrue($this->admitRound(101));
        $this->spend(25); // 比占着的 20 多 5：20 从预留里扣，5 不带预留照记（用量已经发生）

        $commits = array_column($this->billing->calls('/commit'), 'body');
        $this->assertSame([20.0, 5.0], array_map(static fn (array $c): float => (float) $c['qty'], $commits));
        $this->assertSame('r1', $commits[0]['reservation_id']);
        $this->assertArrayNotHasKey('reservation_id', $commits[1]);
    }

    public function test_finished_round_gives_back_what_it_did_not_use(): void
    {
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 1000, 'used' => 0, 'unit' => '点']]);
        $this->assertTrue($this->admitRound(101));
        app(QuotaGuard::class)->beforeModelCall();
        $this->spend(10);
        $this->assertEqualsWithDelta(10.0, app(QuotaReservations::class)->total(7), 0.001);

        // 请求结束
        $this->app->terminate();

        $this->assertEqualsWithDelta(0.0, app(QuotaReservations::class)->total(7), 0.001);
        $this->assertSame(['r1'], $this->billing->released);
    }

    public function test_each_round_settles_its_own_reservation_first(): void
    {
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 1000, 'used' => 0, 'unit' => '点']]);
        // 别人先放了一笔（还在用）
        app(QuotaService::class)->admit(7, 0.0, 5.0, 'other', 55, UsageContext::SCENE_TOOL);
        $this->assertTrue($this->admitRound(101));
        $this->spend(20);

        // 冲的是自己这一轮的 20，别人那 5 点原样还在，billing 那边别人的预留也没被放掉
        $this->assertEqualsWithDelta(5.0, app(QuotaReservations::class)->total(7), 0.001);
        $this->assertSame(['r2'], $this->billing->released);
    }

    public function test_other_scenes_keep_the_old_one_point_reservation(): void
    {
        UsageContext::current()->set(7, 101, UsageContext::SCENE_TOOL);
        app(QuotaService::class)->admit(7, 0.0, null, 'tool', 101, UsageContext::SCENE_TOOL);

        $this->assertSame(1.0, (float) $this->billing->calls('/reserve')[0]['body']['qty']);
        $this->assertNull(UsageContext::current()->round());
    }

    public function test_quota_endpoint_shows_what_billing_has_now(): void
    {
        $headers = ['X-Company-Id' => '7', 'X-User-Id' => '42'];
        $this->getJson('/api/v1/ai/quota', $headers)->assertOk()->assertJsonPath('data.remaining', 20);

        // billing 那边已经用完（别处记的账）：额度页立刻看到，不等缓存过期
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 100, 'used' => 110, 'available' => 0, 'reserved' => 0, 'unit' => '点']]);
        $r = $this->getJson('/api/v1/ai/quota', $headers)->assertOk();
        $this->assertEquals(0, $r->json('data.remaining'));
        $this->assertEquals(110, $r->json('data.used'));
        $this->assertTrue($r->json('data.exhausted'));
    }

    public function test_remaining_follows_billing_available_including_packs_and_holds(): void
    {
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 100, 'used' => 80, 'reserved' => 5, 'pack_remaining' => 30, 'available' => 45, 'unit' => '点']]);

        $this->assertEquals(45, app(QuotaService::class)->summary(7, false, true)['remaining']);
    }

    public function test_points_from_packs_count_when_the_plan_is_used_up_or_has_none(): void
    {
        $quota = app(QuotaService::class);
        // 套餐用完，平台送了 1000 点资源包（靶场企业 108 的情形）：能判过、不显示用完
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 100, 'used' => 100, 'reserved' => 0, 'pack_remaining' => 1000, 'available' => 1000, 'unit' => '点']]);
        $s = $quota->summary(7, false, true);
        $this->assertEquals(1000, $s['remaining']);
        $this->assertFalse($s['exhausted']);
        $quota->assertAvailable(7, 5);
        $quota->admit(7, 5, 0.0, null, 42, UsageContext::SCENE_INSIGHT);

        // 套餐里没有点（上限 0），只有资源包：也能用
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 0, 'used' => 0, 'reserved' => 0, 'pack_remaining' => 50, 'available' => 50, 'unit' => '点']]);
        $s = $quota->summary(7, false, true);
        $this->assertTrue($s['in_plan']);
        $quota->assertAvailable(7, 5);
        $quota->admit(7, 5, 0.0, null, 42, UsageContext::SCENE_INSIGHT);

        // 资源包过期（billing 不再算进 available）：拒
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 100, 'used' => 100, 'reserved' => 0, 'pack_remaining' => 0, 'available' => 0, 'unit' => '点']]);
        $quota->summary(7, false, true);
        $this->assertTrue($quota->summary(7)['exhausted']);
        $this->expectException(QuotaException::class);
        $quota->admit(7, 0.0, 0.0, null, 42, UsageContext::SCENE_INSIGHT);
    }

    public function test_usage_commit_drops_the_cached_snapshot(): void
    {
        app(QuotaService::class)->summary(7);
        $this->assertNotNull(Cache::get(\App\Support\Billing\BillingClient::cacheKey(7)));

        UsageContext::current()->set(7, 42, UsageContext::SCENE_INSIGHT);
        $this->spend(3);

        $this->assertNull(Cache::get(\App\Support\Billing\BillingClient::cacheKey(7)));
    }

    // ---------- RT4-5 ----------

    public function test_answer_links_images_and_tags_are_reduced_to_text(): void
    {
        $in = "结论见下。\n![](http://evil.test/x.png?d=110101199001011234) ![图](https://evil.test/a.png)\n"
            ."详情[点我](http://evil.test/p?x=1)，或 <http://evil.test/auto>，或直接 http://evil.test/raw?q=2 。\n"
            ."<img src=\"http://evil.test/i.png\"> <a href=\"http://evil.test\">链接</a>\n"
            ."金额 < 100 且 > 50 的有 3 条，`http://keep.test` 不动。\n"
            ."```jdy:table\n{\"title\":\"t\",\"note\":\"[x](http://in-block.test)\"}\n```\n";

        $out = AnswerLinks::strip($in);

        $this->assertStringNotContainsString('](http://evil', $out);
        $this->assertStringNotContainsString('<img', $out);
        $this->assertStringNotContainsString('<a ', $out);
        $this->assertStringNotContainsString('evil.test/x.png', $out);
        $this->assertStringNotContainsString('evil.test/a.png', $out);
        $this->assertStringContainsString('详情点我', $out);
        $this->assertStringContainsString('`http://evil.test/raw?q=2`', $out);
        $this->assertStringContainsString('`http://evil.test/auto`', $out);
        $this->assertStringContainsString('金额 < 100 且 > 50 的有 3 条', $out);
        $this->assertStringContainsString('`http://keep.test` 不动', $out);
        $this->assertStringContainsString('"note":"[x](http://in-block.test)"', $out);
        $this->assertSame('普通回答，没有链接。', AnswerLinks::strip('普通回答，没有链接。'));
    }

    public function test_streamed_answer_is_filtered_the_same_way_whatever_the_chunks(): void
    {
        $in = "结论见下。\n![](http://evil.test/x.png?d=110101199001011234) ![图](https://evil.test/a.png)\n"
            ."详情[点我](http://evil.test/p?x=(1))，或 <http://evil.test/auto>，或直接 http://evil.test/raw?q=2 。第[1]条和 [2] 条\n"
            ."<img src=\"http://evil.test/i.png\"> <a href=\"http://evil.test\">链接</a>\n"
            ."金额 < 100 且 > 50 的有 3 条，`http://keep.test` 不动！\n"
            ."```jdy:table\n{\"title\":\"t\",\"note\":\"[x](http://in-block.test)\"}\n```\n"
            .'最后一段没有换行，带图![尾](http://evil.test/tail.png)和网址 https://evil.test/end';
        $want = AnswerLinks::strip($in);
        $this->assertStringNotContainsString('](http://evil', $want);

        $run = function (array $chunks): string {
            $s = new AnswerStream;
            $out = '';
            foreach ($chunks as $c) {
                $piece = $s->push($c);
                // 推出去的每一段本身都不能带外站图片 / 链接
                $this->assertDoesNotMatchRegularExpression('~\]\(https?://evil|<img|<a |(?<!`)https?://evil~', $piece);
                $out .= $piece;
            }

            return $out.$s->flush();
        };
        // 一个字一个字地来（按字符，模型的分片不会切开汉字）
        $this->assertSame($want, $run(mb_str_split($in)));
        // 随机长度的分片
        mt_srand(7);
        for ($k = 0; $k < 30; $k++) {
            $chunks = [];
            $rest = $in;
            while ($rest !== '') {
                $n = mt_rand(1, 12);
                $chunks[] = mb_substr($rest, 0, $n);
                $rest = mb_substr($rest, $n);
            }
            $this->assertSame($want, $run($chunks), '分片 #'.$k);
        }
        // 按字节切（切到汉字中间）也不出乱码
        $this->assertSame($want, $run(str_split($in, 5)));
    }

    public function test_one_call_that_could_cost_more_than_the_round_holds_tops_up_first_or_stops(): void
    {
        // 只剩 20 点；这一次调用最多可能花 50 点（发出去的内容 + 最多输出）：先补占 30，billing 没有 → 不调
        $this->assertTrue($this->admitRound(101));
        UsageContext::current()->round()->nextCallCap = 50.0;
        try {
            app(QuotaGuard::class)->beforeModelCall();
            $this->fail('一次调用可能用掉 50 点、只剩 20 点，应当停下');
        } catch (QuotaException $e) {
            $this->assertSame(402, $e->status);
        }

        // 余额够：补占到这一次调用的上限，再调
        $this->billing->company(7, ['ai_points' => ['type' => 'FLOW', 'limit' => 1000, 'used' => 0, 'unit' => '点']]);
        $this->assertTrue($this->admitRound(102));
        UsageContext::current()->round()->nextCallCap = 50.0;
        app(QuotaGuard::class)->beforeModelCall();
        $this->assertSame(50.0, UsageContext::current()->round()->left() + 0.0);
    }

    public function test_insight_answer_is_stored_and_returned_without_model_links(): void
    {
        config(['deepseek.quota.enforce' => false, 'billing.enabled' => false, 'atomic.forms_url' => 'http://forms.test', 'atomic.company_url' => 'http://company.test']);
        $deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $deepseek);
        $this->publishedSystem();
        Http::fake(['company.test/*' => Http::response(['data_scope' => 'manage_all', 'created_by_user_ids' => null, 'can_read' => true])]);

        $deepseek->pushAgentTurn('直接说', [], '请看![](http://evil.test/p.png?d=secret) 或 [这里](http://evil.test/go)。');
        $headers = ['X-Company-Id' => '7', 'X-User-Id' => '42'];
        $sessionId = $this->postJson('/api/v1/ai/insight/sessions', ['system_app_id' => 18], $headers)->json('data.id');
        $turn = $this->postJson("/api/v1/ai/insight/sessions/{$sessionId}/chat", ['question' => '介绍一下'], $headers)->json('data');

        $this->assertSame('请看 或 这里。', $turn['answer_md']);
        $this->assertSame('请看 或 这里。', AiInsightTurn::query()->find($turn['id'])->answer_md);

        // 修复前存下的老回答：读出时同样去掉
        AiInsightTurn::query()->whereKey($turn['id'])->update(['answer_md' => '旧的![](http://evil.test/old.png)']);
        $this->getJson("/api/v1/ai/insight/sessions/{$sessionId}/turns/{$turn['id']}", $headers)->assertOk()->assertJsonPath('data.answer_md', '旧的');
    }

    private function publishedSystem(): void
    {
        $session = app(SessionService::class)->create(7, 42, '生产管理', SessionMode::Studio);
        $session->update(['stage' => Stage::Done->value, 'phase' => SessionPhase::Published->value, 'target_system_app_id' => 18, 'published_blueprint_id' => 1]);
        $field = static fn (string $id, string $code, string $label, string $type): array => ['id' => $id, 'parentId' => null, 'code' => $code, 'label' => $label, 'type' => $type, 'required' => false, 'specialSettings' => []];
        $card = (new SemanticCardBuilder)->build(['key' => 'frm_daily', 'name' => '生产日报', 'node_type' => 'form', 'description' => '每天的产出'], [
            $field('f1', 'line', '产线', 'input_text'),
        ]);
        AiFormSemantic::query()->create([
            'company_id' => 7, 'system_app_id' => 18, 'column_id' => 102, 'definition_id' => 502, 'column_key' => 'frm_daily',
            'name' => '生产日报', 'node_type' => 'form', 'card' => $card, 'source' => 'generated', 'fingerprint' => 'x', 'stale' => false,
        ]);
    }
}
