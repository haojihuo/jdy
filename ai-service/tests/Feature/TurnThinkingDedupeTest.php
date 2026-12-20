<?php

namespace Tests\Feature;

use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Turn\TurnStream;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use App\Models\AiGenTurnEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 服务端思考去重：一个回合里模型被调好几次，同一段「我理解您要……」只发一次；
 * 断线重连带着 Last-Event-ID 时，收过的事件不再推第二遍。
 */
class TurnThinkingDedupeTest extends TestCase
{
    use RefreshDatabase;

    private const SAME = '用户想在隐患整改单里加一个复查人，整改完成后由复查人确认。';

    private function makeSession(): AiGenSession
    {
        return app(SessionService::class)->create(7, 42, '隐患排查', SessionMode::Studio);
    }

    /** 像模型那样几个字几个字地流 */
    private function stream(TurnStream $stream, string $text, ?string $scope = null): void
    {
        $stream->expectThinking($scope);
        foreach (mb_str_split($text, 4) as $piece) {
            $stream->thinkingDelta($piece, $scope);
        }
    }

    private function persisted(TurnStream $stream, ?string $scope = null): string
    {
        $message = AiGenMessage::query()->where('turn_id', $stream->id)->where('kind', 'thinking')->firstOrFail();
        foreach ($message->payload_json['scopes'] ?? [] as $s) {
            if (($s['scope'] ?? null) === $scope) {
                return (string) $s['text'];
            }
        }

        return '';
    }

    private function streamed(TurnStream $stream): string
    {
        return AiGenTurnEvent::query()->where('turn_id', $stream->id)->where('event', TurnStream::EV_THINKING)
            ->orderBy('id')->get()->map(fn (AiGenTurnEvent $e) => (string) ($e->payload_json['text'] ?? ''))->implode('');
    }

    public function test_the_same_paragraph_from_three_model_calls_is_sent_once(): void
    {
        $stream = TurnStream::begin($this->makeSession(), 'chat');

        $this->stream($stream, self::SAME);
        $this->stream($stream, self::SAME);
        $this->stream($stream, '复查人从成员里选，复查不通过就退回整改人。');
        $this->stream($stream, self::SAME);
        $stream->flush();
        // 收尾时增量行会被清掉，先读
        $sent = $this->streamed($stream);
        $stream->finish();

        $expected = self::SAME."\n\n复查人从成员里选，复查不通过就退回整改人。";
        $this->assertSame($expected, $this->persisted($stream));
        $this->assertSame($expected, $sent, '推给前端的增量和落库的一致，不出现第二遍');
    }

    public function test_a_paragraph_that_only_starts_the_same_is_kept_whole(): void
    {
        $stream = TurnStream::begin($this->makeSession(), 'chat');
        $other = '用户想在隐患整改单里加一个复查期限，超期要标红。';

        $this->stream($stream, self::SAME);
        $this->stream($stream, $other);
        $stream->flush();
        $sent = $this->streamed($stream);
        $stream->finish();

        $this->assertSame(self::SAME."\n\n".$other, $this->persisted($stream));
        $this->assertSame(self::SAME."\n\n".$other, $sent);
    }

    public function test_system_paragraphs_and_scopes_are_checked_separately(): void
    {
        $stream = TurnStream::begin($this->makeSession(), 'chat');

        $stream->thinking('先看一下现在的整改单。');
        $stream->thinking('先看一下现在的整改单！');
        $this->stream($stream, self::SAME, 'safety');
        $this->stream($stream, self::SAME, 'quality');
        $stream->finish();

        $this->assertSame('先看一下现在的整改单。', $this->persisted($stream));
        $this->assertSame(self::SAME, $this->persisted($stream, 'safety'));
        $this->assertSame(self::SAME, $this->persisted($stream, 'quality'), '不同专家各写各的，不互相去重');
    }

    public function test_a_worker_that_takes_over_the_turn_does_not_repeat_what_was_already_shown(): void
    {
        $session = $this->makeSession();
        $first = TurnStream::begin($session, 'chat');
        $this->stream($first, self::SAME);
        $first->flush();

        $second = TurnStream::resume($session->refresh());
        $this->assertNotNull($second);
        $this->stream($second, self::SAME);
        $this->stream($second, '这次只加一项。');
        $second->finish();

        $this->assertSame(self::SAME."\n\n这次只加一项。", $this->persisted($second));
    }

    public function test_reconnect_with_last_event_id_does_not_resend(): void
    {
        $session = $this->makeSession();
        $stream = TurnStream::begin($session, 'chat');
        $stream->status('understand', '正在理解您的要求');
        $seen = (int) AiGenTurnEvent::query()->where('turn_id', $stream->id)->max('id');
        $stream->say('好的');
        $stream->finish();

        // 地址里还是第一次连时的 after=0，浏览器重连只多带了 Last-Event-ID
        $body = $this->get('/api/v1/ai/sessions/'.$session->id.'/events/stream?after=0', [
            'X-Company-Id' => 7, 'X-User-Id' => 42, 'Last-Event-ID' => (string) $seen,
        ])->streamedContent();

        $this->assertStringNotContainsString('event: begin', $body);
        $this->assertStringNotContainsString('event: status', $body);
        $this->assertStringContainsString('event: say', $body);
        $this->assertMatchesRegularExpression('/^id: \d+$/m', $body, '每帧带事件号，下次重连浏览器才带得回来');
    }
}
