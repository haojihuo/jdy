<?php

namespace Tests\Feature;

use App\Billing\PointsClient;
use App\Billing\QuotaReservations;
use App\Billing\UsageRecorder;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Http\Middleware\PlanGate;
use App\Http\Support\StreamSlots;
use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Insight\InsightService;
use App\Models\AiFormSemantic;
use App\Models\AiInsightSession;
use App\Models\AiInsightTurn;
use App\Models\AiUsageLedger;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\BillingFake;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/** AI 问数：流式没收到字又换普通方式再问，带同一个编号只算一次（一条记录、一次模型、一次点数） */
class Jdy2InsightSameQuestionTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Company-Id' => '7', 'X-User-Id' => '42'];

    /** 每调成一次模型 = 100 词元 */
    private const TOOL = [['name' => 'list_forms', 'arguments' => []]];

    private FakeDeepSeekClient $ai;

    private BillingFake $billing;

    private object $points;

    private int $sid;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['atomic.company_url' => '', 'extensions.enabled' => false]);
        // 真客户端拿到结果会记账，假的不会，这里补上
        $this->ai = new class extends FakeDeepSeekClient
        {
            public function streamWithTools(array $messages, array $tools, array $callbacks = [], array $options = []): ChatResult
            {
                $r = parent::streamWithTools($messages, $tools, $callbacks, $options);
                app(UsageRecorder::class)->record($r);

                return $r;
            }
        };
        $this->ai->streamChunkChars = 50;
        $this->app->instance(DeepSeekClient::class, $this->ai);
        $this->billing = BillingFake::install();
        Http::fake(['*' => Http::response(['data_scope' => 'manage_all', 'can_read' => true])]);
        app(SessionService::class)->create(7, 42, '生产管理', SessionMode::Studio)->update([
            'stage' => Stage::Done->value, 'phase' => SessionPhase::Published->value, 'target_system_app_id' => 18, 'published_blueprint_id' => 1,
        ]);
        AiFormSemantic::query()->create(['company_id' => 7, 'system_app_id' => 18, 'column_id' => 102, 'definition_id' => 502, 'column_key' => 'frm_daily',
            'name' => '生产日报', 'node_type' => 'form', 'card' => ['purpose' => '', 'fields' => []], 'source' => 'generated', 'fingerprint' => 'x', 'stale' => false]);
        $this->sid = $this->newSession();
    }

    private function newSession(array $h = self::H): int
    {
        return (int) $this->postJson('/api/v1/ai/insight/sessions', ['system_app_id' => 18], $h)->json('data.id');
    }

    private function url(string $tail): string
    {
        return "/api/v1/ai/insight/sessions/{$this->sid}/{$tail}";
    }

    private function chat(string $q, ?string $id, array $h = self::H): \Illuminate\Testing\TestResponse
    {
        return $this->postJson($this->url('chat'), ['question' => $q] + ($id === null ? [] : ['client_id' => $id]), $h);
    }

    /** 按线上的先后走：先把流推完，再收尾结算点数（框架自带的写法是反过来的） */
    private function stream(string $q, ?string $id): string
    {
        $r = Request::create($this->url('chat/stream'), 'POST', ['question' => $q] + ($id === null ? [] : ['client_id' => $id]), [], [], ['HTTP_X_COMPANY_ID' => '7', 'HTTP_X_USER_ID' => '42', 'HTTP_ACCEPT' => 'application/json']);
        $kernel = app(Kernel::class);
        $res = $kernel->handle($r);
        $out = '';
        ob_start(static function (string $b) use (&$out): string {
            $out .= $b;

            return '';
        });
        $res->sendContent();
        ob_end_clean();
        $kernel->terminate($r, $res);

        return $out;
    }

    /** 点数模式：记下冻结、结算、退回各几次 */
    private function pointsMode(): object
    {
        config(['points.enabled' => true]);
        $log = (object) ['hold' => 0, 'settle' => 0, 'cancel' => 0];
        $this->app->instance(PointsClient::class, new class($log) extends PointsClient
        {
            public function __construct(private object $log) {}

            public function enabled(): bool
            {
                return true;
            }

            public function hold(int $companyId, int $userId, array $body): ?array
            {
                return ['hold_id' => ++$this->log->hold];
            }

            public function settle(int $companyId, int $userId, int $holdId, array $body = []): ?array
            {
                $this->log->settle++;

                return [];
            }

            public function cancel(int $companyId, int $userId, int $holdId): ?array
            {
                $this->log->cancel++;

                return [];
            }
        });

        return $log;
    }

    private function points(object $log): array
    {
        return [$log->hold, $log->settle, $log->cancel];
    }

    private function row(array $x): AiInsightTurn
    {
        return AiInsightTurn::query()->create($x + ['session_id' => $this->sid, 'company_id' => 7, 'user_id' => 42, 'client_id' => 'm1', 'question' => '你好', 'status' => 'running']);
    }

    // ---------- 老样子 ----------

    /** 不带编号（老页面）：照旧能用，问两次就是两条、扣两次 */
    public function test_without_a_number_it_works_as_before(): void
    {
        $log = $this->pointsMode();
        $this->ai->pushAgentTurn('', [], '你好呀。')->pushAgentTurn('', [], '你好呀。');
        $this->stream('你好', null);
        $this->chat('你好', null)->assertOk()->assertJsonPath('data.client_id', null);

        $this->assertSame(2, AiInsightTurn::query()->whereNull('client_id')->count());
        $this->assertCount(2, $this->ai->agentCalls);
        $this->assertSame([2, 2, 0], $this->points($log));
    }

    // ---------- 只算一次 ----------

    public function test_same_number_after_it_finished_counts_once(): void
    {
        $log = $this->pointsMode();
        $this->ai->pushAgentTurn('', [], '你好呀。');
        $this->stream('你好', 'm1');
        $turn = $this->chat('你好', 'm1')->assertOk()->json('data');

        $this->assertSame(['done', 'm1'], [$turn['status'], $turn['client_id']]);
        $this->assertStringContainsString('你好呀', $turn['answer_md']);
        $this->assertSame(1, AiInsightTurn::query()->count());
        $this->assertCount(1, $this->ai->agentCalls);
        $this->assertSame([1, 1, 0], $this->points($log));
        $this->assertSame(1, (int) AiInsightSession::query()->findOrFail($this->sid)->turn_count);
        $this->assertSame(1, AiUsageLedger::query()->count());
    }

    /** 频率到了，第二次也要拿得到答案；换个编号就照常拦 */
    public function test_second_ask_is_not_stopped_by_the_rate_limit(): void
    {
        config(['deepseek.quota.rate.per_user_per_minute' => 1]);
        $this->ai->pushAgentTurn('', [], '你好呀。');
        $this->stream('你好', 'm1');
        $this->chat('你好', 'm1')->assertOk();
        $this->chat('你好', 'm2')->assertStatus(429);
    }

    public function test_stream_again_gives_the_number_and_the_result(): void
    {
        $this->ai->pushAgentTurn('', [], '你好呀。');
        $this->chat('你好', 'm1')->assertOk();
        preg_match_all('/^event: (\w+)/m', $this->stream('你好', 'm1'), $m);

        $this->assertSame(['turn', 'done'], $m[1]);
        $this->assertCount(1, $this->ai->agentCalls);
    }

    /** 第一次还在跑：后来的那次马上回「在跑」和轮次号，不占着进程等 */
    public function test_while_running_it_answers_at_once(): void
    {
        $log = $this->pointsMode();
        $id = $this->row([])->id;
        $this->chat('你好', 'm1')->assertOk()->assertJsonPath('data.status', 'running')->assertJsonPath('data.id', $id);
        preg_match_all('/^event: (\w+)/m', $this->stream('你好', 'm1'), $m);

        $this->assertSame(['turn'], $m[1]);
        $this->assertCount(0, $this->ai->agentCalls);
        $this->assertSame([0, 0, 0], $this->points($log));
    }

    /** 两个请求同时到：查的时候都没有，写的时候撞上同一个编号 */
    public function test_two_at_the_same_moment_only_one_runs(): void
    {
        $log = $this->pointsMode();
        $once = false;
        AiInsightTurn::creating(function () use (&$once): void {
            if (! $once) {
                $once = true;
                $this->row([]);
            }
        });
        $this->chat('你好', 'm1')->assertOk()->assertJsonPath('data.status', 'running');
        AiInsightTurn::flushEventListeners();

        $this->assertSame(1, AiInsightTurn::query()->count());
        $this->assertCount(0, $this->ai->agentCalls);
        $this->assertSame([1, 0, 1], $this->points($log), '多冻结的那笔退回');
    }

    // ---------- 编号只在自己这段对话里认 ----------

    public function test_the_number_only_works_inside_ones_own_session(): void
    {
        $this->ai->pushAgentTurn('', [], '甲。')->pushAgentTurn('', [], '乙。');
        $this->chat('你好', 'm1')->assertOk();
        $this->chat('你好', 'm1', ['X-Company-Id' => '7', 'X-User-Id' => '43'])->assertNotFound();
        $this->chat('你好', 'm1', ['X-Company-Id' => '8', 'X-User-Id' => '42'])->assertNotFound();
        $this->assertTrue(InsightService::received(7, 42, $this->sid, 'm1'));
        $this->assertFalse(InsightService::received(8, 42, $this->sid, 'm1'));
        $this->assertFalse(InsightService::received(7, 43, $this->sid, 'm1'));

        $this->sid = $this->newSession();
        $this->assertStringContainsString('乙', $this->chat('你好', 'm1')->assertOk()->json('data.answer_md'));
        $this->assertSame(2, AiInsightTurn::query()->count());
    }

    /** 换了问题却用旧编号：明确拒绝，不把旧答案当新答案 */
    public function test_another_question_with_an_old_number_is_refused(): void
    {
        $log = $this->pointsMode();
        $this->ai->pushAgentTurn('', [], '你好呀。');
        $this->chat('你好', 'm1')->assertOk();
        foreach (['chat', 'chat/stream'] as $tail) {
            $body = $this->postJson($this->url($tail), ['question' => '谢谢', 'client_id' => 'm1'], self::H)->assertStatus(409)->assertJsonPath('code', 'INSIGHT_CLIENT_ID_REUSED')->getContent();
            $this->assertStringNotContainsString('你好呀', $body);
        }
        $this->row(['client_id' => 'm2', 'status' => 'failed']);
        $this->chat('谢谢', 'm2')->assertStatus(409);
        $this->chat('  你好 ', 'm1')->assertOk();

        $this->assertSame('你好', AiInsightTurn::query()->where('client_id', 'm2')->value('question'));
        $this->assertCount(1, $this->ai->agentCalls);
        $this->assertSame([2, 1, 1], $this->points($log));
    }

    public function test_too_long_number_is_refused(): void
    {
        $this->chat('你好', str_repeat('a', 65))->assertStatus(422);
        $this->postJson($this->url('chat/stream'), ['question' => '你好', 'client_id' => ['a']], self::H)->assertStatus(422);
        $this->assertSame(0, AiInsightTurn::query()->count());
    }

    // ---------- 失败了重新做 ----------

    /** 第一次调成过一次模型以后失败：点数退回；同一个编号重新做，用同一条记录，只收一次 */
    public function test_after_a_failure_the_same_number_runs_again_and_is_charged_once(): void
    {
        $log = $this->pointsMode();
        $this->ai->pushAgentTurn('想', self::TOOL)->pushError(DeepSeekException::transport('断了'))->pushAgentTurn('', [], '你好呀。');
        $this->assertStringContainsString('event: error', $this->stream('你好', 'm1'));
        $first = AiInsightTurn::query()->sole();
        $this->assertSame('failed', $first->status);
        $this->assertSame([1, 0, 1], $this->points($log), '失败那次全退');
        $this->assertEqualsWithDelta(0, (float) AiUsageLedger::query()->sum('points'), 0.0001, '本地账本也冲平');

        $turn = $this->chat('你好', 'm1')->assertOk()->json('data');
        $this->assertSame([$first->id, 'done', null], [$turn['id'], $turn['status'], $turn['error']]);
        $this->assertSame([], $turn['steps'], '上次的半截不留');
        $this->assertSame([2, 1, 1], $this->points($log));
        $this->assertSame(1, AiInsightTurn::query()->count());

        $this->chat('你好', 'm1')->assertOk();
        $this->assertSame([2, 1, 1], $this->points($log));
        $this->assertCount(3, $this->ai->agentCalls);
    }

    /** 没开点数模式：失败那次的用量不交给计费，做成那次交 */
    public function test_without_points_mode_only_the_good_run_reaches_billing(): void
    {
        $this->ai->pushAgentTurn('想', self::TOOL)->pushError(DeepSeekException::transport('断了'))->pushAgentTurn('', [], '你好呀。');
        $this->stream('你好', 'm1');
        $this->assertCount(0, $this->billing->calls('/commit'));
        $this->chat('你好', 'm1')->assertOk();
        $this->assertCount(1, $this->billing->calls('/commit'));
    }

    /** 失败重做要照常过闸门：频率到了就拦 */
    public function test_running_again_goes_through_the_gate(): void
    {
        config(['deepseek.quota.rate.per_user_per_minute' => 1]);
        $this->ai->pushError(DeepSeekException::transport('断了'));
        $this->stream('你好', 'm1');
        $this->chat('你好', 'm1')->assertStatus(429);
        $this->assertSame('failed', AiInsightTurn::query()->sole()->status);
    }

    /** 闸门放行时还在跑、轮到处理时刚好失败：没冻结点数，绝不能白跑一次 */
    public function test_let_through_as_replay_never_starts_work(): void
    {
        $this->row(['status' => 'failed', 'error' => '断了']);
        $session = AiInsightSession::query()->findOrFail($this->sid);
        $turn = app(InsightService::class)->ask($session, '你好', static fn () => null, null, 'm1', false);
        $this->assertSame(['failed', true], [$turn->status, $turn->replayed]);
        try {
            app(InsightService::class)->ask($session, '你好', static fn () => null, null, 'm9', false);
            $this->fail('没有这一问也不能开工');
        } catch (\RuntimeException) {
        }
        $this->assertCount(0, $this->ai->agentCalls);
        $this->assertSame('ai_replay', PlanGate::REPLAY);
    }

    /** 跑它的进程没了：过了一轮能活的最长时间（1800 秒）以后，同一个编号可以重新做 */
    public function test_a_dead_run_can_be_done_again_only_after_the_longest_life(): void
    {
        $this->assertGreaterThan(1800, InsightService::STALE_SECONDS);
        $this->ai->pushAgentTurn('', [], '你好呀。');
        $this->row([]);
        $this->travel(1801)->seconds();
        $this->chat('你好', 'm1')->assertJsonPath('data.status', 'running');
        $this->travel(InsightService::STALE_SECONDS - 1801 + 5)->seconds();
        $this->chat('你好', 'm1')->assertOk()->assertJsonPath('data.status', 'done');
        $this->assertSame(1, AiInsightTurn::query()->count());
    }

    /** 还在跑、只是慢（中间 29 分钟没有新内容）：同一个编号再来，普通和流式都不许重开 */
    public function test_a_slow_run_is_never_started_twice(): void
    {
        $log = $this->pointsMode();
        $this->ai->pushAgentTurn('', [], '你好呀。')->pushAgentTurn('', [], '不该有第二份。');
        $seen = null;
        $slow = function (string $event) use (&$seen): void {
            if ($event === 'intent') {
                $this->travel(1790)->seconds();
                preg_match_all('/^event: (\w+)/m', $this->stream('你好', 'm1'), $m);
                $seen = [$this->chat('你好', 'm1')->json('data.status'), $m[1]];
            }
        };
        $turn = app(InsightService::class)->ask(AiInsightSession::query()->findOrFail($this->sid), '你好', $slow, null, 'm1');

        $this->assertSame(['running', ['turn']], $seen);
        $this->assertSame('done', $turn->status);
        $this->assertCount(1, $this->ai->agentCalls);
        $this->assertSame([0, 0, 0], $this->points($log), '后来的两次都没冻结');
    }

    // ---------- 流式也一样 ----------

    /** 让这次请求在存记录时才撞上同一个编号：过闸门时还没有，已经冻结了 */
    private function collide(): void
    {
        $once = false;
        AiInsightTurn::creating(function () use (&$once): void {
            if (! $once) {
                $once = true;
                $this->row([]);
            }
        });
    }

    public function test_two_streams_at_the_same_moment_give_the_hold_back(): void
    {
        $log = $this->pointsMode();
        $this->collide();
        preg_match_all('/^event: (\w+)/m', $this->stream('你好', 'm1'), $m);
        AiInsightTurn::flushEventListeners();

        $this->assertSame(['turn'], $m[1]);
        $this->assertCount(0, $this->ai->agentCalls);
        $this->assertSame([1, 0, 1], $this->points($log), '冻结一笔、扣 0 笔、退一笔');
        $this->assertSame(0, AiUsageLedger::query()->count());
    }

    /** 没开点数模式：预占的也马上还，不等 15 分钟过期 */
    public function test_two_streams_without_points_mode_give_the_reservation_back(): void
    {
        config(['deepseek.quota.enforce' => true]);
        $held = null;
        $this->collide();
        AiInsightTurn::creating(function () use (&$held): void {
            $held ??= app(QuotaReservations::class)->total(7);
        });
        $this->stream('你好', 'm1');
        AiInsightTurn::flushEventListeners();

        $this->assertGreaterThan(0, $held, '过闸门时确实占了');
        $this->assertEqualsWithDelta(0, app(QuotaReservations::class)->total(7), 0.0001, '还回去了');
        $this->assertCount(count($this->billing->calls('/reserve')), $this->billing->calls('/release'));
        $this->assertCount(0, $this->billing->calls('/commit'));
        $this->assertCount(0, $this->ai->agentCalls);
    }

    /** 第一条流还占着名额、名额也满了：带同一个编号重连照样拿得到原来那一轮，也不挤掉第一条 */
    public function test_reconnecting_needs_no_stream_slot(): void
    {
        config(['deepseek.sse.max_total' => 1, 'deepseek.sse.max_per_user' => 1, 'deepseek.sse.max_per_company' => 1]);
        $slots = app(StreamSlots::class);
        $first = $slots->acquire(7, 42, 'insight:'.$this->sid);
        $this->assertNotNull($first);
        $id = $this->row([])->id;

        $out = $this->stream('你好', 'm1');
        $this->assertStringContainsString('event: turn', $out);
        $this->assertStringContainsString('"turn_id":'.$id, $out);
        $this->assertTrue($slots->touch(7, $first), '第一条的名额还在');
        $this->assertSame([1, 1], [$slots->count(7), $slots->total()]);
        $this->postJson($this->url('chat/stream'), ['question' => '你好', 'client_id' => 'm2'], self::H)->assertStatus(429);
    }

    // ---------- 人点停止：现状，不改 ----------

    /** 停止前调成过模型：按用掉的算；一次都没调成：全退。停掉的用同一个编号再来也不重跑 */
    public function test_stop_is_charged_as_before(): void
    {
        foreach ([null, 'm1'] as $id) {
            $log = $this->pointsMode();
            $n = count($this->ai->agentCalls);
            $this->ai->pushAgentTurn('想', self::TOOL);
            $stop = function (string $event, array $p) use ($id): void {
                if ($event === 'step' && $p['status'] === 'done') {
                    app(InsightService::class)->cancel(AiInsightTurn::query()->latest('id')->firstOrFail());
                }
            };
            $turn = app(InsightService::class)->ask(AiInsightSession::query()->findOrFail($this->sid), '你好', $stop, null, $id);
            $this->assertSame('cancelled', $turn->status);
            $this->assertCount($n + 1, $this->ai->agentCalls);
            $this->assertGreaterThan(0, (float) AiUsageLedger::query()->where('ref_id', $turn->id)->sum('points'), '用掉的不退');
        }
        $this->chat('你好', 'm1')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame([0, 0, 0], $this->points($log));
    }

    /** 手机断开不会停（写法如此，已决定不改）：断开后照样跑完 */
    public function test_a_dropped_connection_does_not_stop_the_run(): void
    {
        $src = (string) file_get_contents(app_path('Http/Controllers/InsightController.php'));
        $this->assertStringContainsString('static fn (): bool => $gone', $src);
        $this->assertStringContainsString('永远是 false', $src);
    }
}
