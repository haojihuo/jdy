<?php

namespace Tests\Feature;

use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Generation\Turn\TurnNarrator;
use App\Domain\Generation\Turn\TurnStream;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use App\Models\AiGenTurnEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * 回合事件流：写端合并增量、落消息、结束清理；读端能从任意 id 接着尾随。
 */
class TurnStreamTest extends TestCase
{
    use RefreshDatabase;

    private function makeSession(): AiGenSession
    {
        return app(SessionService::class)->create(7, 42, '做一套安评机构的客户与项目管理', SessionMode::Studio);
    }

    public function test_deltas_are_coalesced_and_cleaned_up_after_finish(): void
    {
        $session = $this->makeSession();
        $stream = TurnStream::begin($session, 'clarify', ['label' => '理解需求']);

        $this->assertTrue(TurnStream::isRunning($session->refresh()));

        $stream->status('understand', TurnNarrator::UNDERSTANDING);
        $stream->status('expert', TurnNarrator::CALLING_EXPERT);

        // 小段小段地喂，应当被合并成少数几行而不是每字一行
        foreach (mb_str_split('用户的需求是一套安评机构的客户与项目管理系统，我需要问几个问题。', 3) as $piece) {
            $stream->thinkingDelta($piece);
        }

        $stream->jsonStart('crm', '客户管理');
        $stream->jsonDelta('crm', '{"app":');
        $stream->jsonDelta('crm', '{"name":"安评系统"}}');
        $stream->jsonEnd('crm');
        $stream->statusDone('expert', '调用专家能力分析完成');
        $stream->say(TurnNarrator::OUTLINE_READY);

        $deltaRows = AiGenTurnEvent::query()->where('turn_id', $stream->id)
            ->whereIn('event', [TurnStream::EV_THINKING, TurnStream::EV_JSON])->count();
        $this->assertGreaterThan(0, $deltaRows);
        $this->assertLessThan(10, $deltaRows, '增量应按 300ms/200 字合并，而不是逐 chunk 落行');

        $stream->finish(['ok' => true]);

        $session->refresh();
        $turn = TurnStream::present($session);
        $this->assertSame(TurnStream::DONE, $turn['status']);
        $this->assertFalse($turn['alive']);

        // 结束后增量行清掉，骨架事件留着
        $this->assertSame(0, AiGenTurnEvent::query()->where('turn_id', $stream->id)
            ->whereIn('event', [TurnStream::EV_THINKING, TurnStream::EV_JSON])->count());
        $events = AiGenTurnEvent::query()->where('turn_id', $stream->id)->orderBy('seq')->pluck('event')->all();
        $this->assertSame(['begin', 'status', 'status', 'json_start', 'json_end', 'status', 'say', 'done'], $events);

        // 对话流里能回放：状态行一条（含全部 lines）、思考一条、说的话一条
        $messages = AiGenMessage::query()->where('session_id', $session->id)->orderBy('id')->get();
        $this->assertSame(['status', 'thinking', 'say'], $messages->pluck('kind')->all());

        $status = $messages[0];
        $this->assertCount(2, $status->payload_json['lines']);
        $this->assertSame('done', $status->payload_json['lines'][0]['state'], '新状态行出现时旧的自动完成');
        $this->assertSame('调用专家能力分析完成', $status->payload_json['lines'][1]['text']);

        $this->assertStringContainsString('我需要问几个问题', $messages[1]->content);
        $this->assertSame(TurnNarrator::OUTLINE_READY, $messages[2]->content);
    }

    public function test_resume_continues_the_same_turn_and_messages(): void
    {
        $session = $this->makeSession();
        $stream = TurnStream::begin($session, 'outline');
        $stream->status('plan', TurnNarrator::PLANNING_OUTLINE);
        $stream->thinking('先想一下。');

        // 另一个进程（worker）接着写
        $resumed = TurnStream::resume(AiGenSession::query()->find($session->id));
        $this->assertNotNull($resumed);
        $this->assertSame($stream->id, $resumed->id);

        $resumed->thinking('再想一下。');
        $resumed->statusDone('plan', TurnNarrator::OUTLINE_PLANNED);
        $resumed->finish();

        $messages = AiGenMessage::query()->where('session_id', $session->id)->orderBy('id')->get();
        $this->assertSame(['status', 'thinking'], $messages->pluck('kind')->all(), '接着写不该另起消息');
        $this->assertSame("先想一下。\n\n再想一下。", $messages[1]->content, '系统写的两段思考各自成段');
        $this->assertSame(TurnNarrator::OUTLINE_PLANNED, $messages[0]->content);

        $seqs = AiGenTurnEvent::query()->where('turn_id', $stream->id)->orderBy('seq')->pluck('seq')->all();
        // 增量行结束后已清掉，所以不要求连续，但必须严格递增（两个进程没有撞号）
        $this->assertSame(array_values(array_unique($seqs)), $seqs, 'seq 必须唯一');
        $sorted = $seqs;
        sort($sorted);
        $this->assertSame($sorted, $seqs);
        $this->assertSame(1, $seqs[0]);
    }

    public function test_context_marks_turn_failed_when_callback_throws(): void
    {
        $session = $this->makeSession();
        $stream = TurnStream::begin($session, 'clarify');

        try {
            TurnContext::run($stream, function (): void {
                $this->assertNotNull(TurnContext::current());

                throw new \RuntimeException('模型没有返回有效 JSON');
            });
            $this->fail('异常应当继续往上抛');
        } catch (\RuntimeException) {
        }

        $this->assertNull(TurnContext::current());
        $turn = TurnStream::present($session->refresh());
        $this->assertSame(TurnStream::FAILED, $turn['status']);
        $this->assertSame('模型没有返回有效 JSON', $turn['message']);
        $this->assertSame('failed', AiGenTurnEvent::query()->where('turn_id', $stream->id)->orderByDesc('seq')->value('event'));
    }

    public function test_stale_running_turn_is_healed_by_reader(): void
    {
        $session = $this->makeSession();
        $stream = TurnStream::begin($session, 'chat');
        $stream->status('analyze', TurnNarrator::ANALYZING_INSTRUCTION);

        AiGenSession::query()->whereKey($session->id)->update([
            'heartbeat_at' => Carbon::now()->subSeconds(TurnStream::STALE_AFTER_SECONDS + 5),
        ]);

        $response = $this->getJson('/api/v1/ai/sessions/'.$session->id.'/events?after=0', [
            'X-Company-Id' => 7, 'X-User-Id' => 42,
        ]);

        $response->assertOk();
        $this->assertSame(TurnStream::FAILED, $response->json('data.turn.status'));
        $events = array_column($response->json('data.events'), 'event');
        $this->assertSame('failed', end($events));
    }

    /** worker 被强杀：判定失联后，会话状态和会话锁一起放开，重发才跑得起来 */
    public function test_healing_a_dead_turn_frees_the_session_and_its_lock(): void
    {
        $session = $this->makeSession();
        TurnStream::begin($session, 'clarify');
        \Illuminate\Support\Facades\Cache::lock('ai_gen:job:'.$session->id, 960)->get();
        AiGenSession::query()->whereKey($session->id)->update([
            'status' => 'generating',
            'heartbeat_at' => Carbon::now()->subSeconds(TurnStream::STALE_AFTER_SECONDS + 5),
        ]);

        $this->assertTrue(TurnStream::healStale($session->refresh()));

        $this->assertSame('active', $session->status->value);
        $this->assertTrue(\Illuminate\Support\Facades\Cache::lock('ai_gen:job:'.$session->id, 5)->get());
    }

    public function test_sse_tail_replays_from_after_and_ends_when_turn_finished(): void
    {
        $session = $this->makeSession();
        $stream = TurnStream::begin($session, 'clarify');
        $stream->status('understand', TurnNarrator::UNDERSTANDING);
        $firstId = (int) AiGenTurnEvent::query()->where('turn_id', $stream->id)->min('id');
        $stream->say('问题来了');
        $stream->finish();

        $response = $this->get('/api/v1/ai/sessions/'.$session->id.'/events/stream?after='.$firstId, [
            'X-Company-Id' => 7, 'X-User-Id' => 42,
        ]);

        $response->assertOk();
        $body = $response->streamedContent();

        $this->assertStringContainsString('event: turn', $body);
        $this->assertStringNotContainsString('event: begin', $body, 'after 之前的事件不该重放');
        $this->assertStringContainsString('event: status', $body);
        $this->assertStringContainsString('event: say', $body);
        $this->assertStringContainsString('event: done', $body);
        $this->assertStringContainsString('event: end', $body);
        $this->assertSame('no', $response->headers->get('X-Accel-Buffering'));
    }
}
