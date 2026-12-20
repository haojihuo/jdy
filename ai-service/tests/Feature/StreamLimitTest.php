<?php

namespace Tests\Feature;

use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Turn\TurnStream;
use App\Http\Support\StreamSlots;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 审计 Z-047：SSE 长连接的并发名额（同一用户同一会话只留一条、每人 / 每企业上限、过期自愈）。
 */
class StreamLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['deepseek.sse.max_per_user' => 2, 'deepseek.sse.max_per_company' => 3, 'deepseek.sse.max_total' => 0, 'deepseek.sse.slot_ttl' => 30]);
    }

    private function makeSession(): AiGenSession
    {
        return app(SessionService::class)->create(7, 42, '做一套安评机构的客户与项目管理', SessionMode::Studio);
    }

    public function test_same_user_same_scope_keeps_only_the_newest_connection(): void
    {
        $slots = app(StreamSlots::class);

        $old = $slots->acquire(7, 42, 'turn:1');
        $new = $slots->acquire(7, 42, 'turn:1');

        $this->assertNotNull($old);
        $this->assertNotNull($new);
        $this->assertFalse($slots->touch(7, $old), '旧连接应当发现自己被顶掉');
        $this->assertTrue($slots->touch(7, $new));
        $this->assertSame(1, $slots->count(7));
    }

    public function test_per_user_and_per_company_caps(): void
    {
        $slots = app(StreamSlots::class);

        $this->assertNotNull($slots->acquire(7, 42, 'turn:1'));
        $this->assertNotNull($slots->acquire(7, 42, 'turn:2'));
        $this->assertNull($slots->acquire(7, 42, 'turn:3'), '同一用户第 3 条应当被拒绝');

        $this->assertNotNull($slots->acquire(7, 43, 'turn:1'));
        $this->assertNull($slots->acquire(7, 44, 'turn:1'), '企业第 4 条应当被拒绝');

        // 别的企业不受影响
        $this->assertNotNull($slots->acquire(8, 42, 'turn:1'));
    }

    public function test_release_and_expiry_free_the_slot(): void
    {
        $slots = app(StreamSlots::class);

        $a = $slots->acquire(7, 42, 'turn:1');
        $slots->acquire(7, 42, 'turn:2');
        $slots->release(7, $a);
        $this->assertNotNull($slots->acquire(7, 42, 'turn:3'));
        $this->assertNull($slots->acquire(7, 42, 'turn:4'));

        // 进程被杀、来不及注销：过期后自动腾出来
        $this->travel(31)->seconds();
        $this->assertSame(0, $slots->count(7));
        $this->assertNotNull($slots->acquire(7, 42, 'turn:4'));
    }

    public function test_global_cap_spans_companies_and_heals(): void
    {
        // 复核 R2-20：每家企业各自没超，合起来也不能把 fpm 池占光
        config(['deepseek.sse.max_total' => 4]);
        $slots = app(StreamSlots::class);

        $tokens = [];
        foreach ([[7, 1], [7, 2], [8, 1], [9, 1]] as [$company, $user]) {
            $tokens[] = [$company, $slots->acquire($company, $user, 'turn:1')];
            $this->assertNotNull(end($tokens)[1]);
        }
        $this->assertSame(4, $slots->total());
        $this->assertNull($slots->acquire(10, 1, 'turn:1'), '全平台第 5 条应当被拒绝');
        $this->assertSame(0, $slots->count(10), '被全局上限拒绝的不该留在企业名单里');

        // 归还一条就能再进一条；续期的那几条不会被当成过期
        $slots->release($tokens[0][0], $tokens[0][1]);
        $this->assertNotNull($slots->acquire(10, 1, 'turn:1'));
        $this->travel(20)->seconds();
        $this->assertTrue($slots->touch($tokens[1][0], $tokens[1][1]));
        $this->travel(20)->seconds();
        $this->assertSame(1, $slots->total(), '没续期的过期自愈，续过期的还在');
    }

    public function test_per_company_refusal_does_not_leak_a_global_slot(): void
    {
        config(['deepseek.sse.max_total' => 10]);
        $slots = app(StreamSlots::class);
        $slots->acquire(7, 42, 'turn:1');
        $slots->acquire(7, 42, 'turn:2');
        $this->assertNull($slots->acquire(7, 42, 'turn:3'));
        $this->assertSame(2, $slots->total());
    }

    public function test_zero_means_unlimited(): void
    {
        config(['deepseek.sse.max_per_user' => 0, 'deepseek.sse.max_per_company' => 0]);
        $slots = app(StreamSlots::class);

        for ($i = 0; $i < 20; $i++) {
            $this->assertNotNull($slots->acquire(7, 42, 'turn:'.$i));
        }
    }

    public function test_turn_stream_endpoint_returns_429_over_the_cap_and_releases_when_done(): void
    {
        $session = $this->makeSession();
        $stream = TurnStream::begin($session, 'clarify');
        $stream->say('hi');
        $stream->finish();
        $headers = ['X-Company-Id' => 7, 'X-User-Id' => 42];
        $url = '/api/v1/ai/sessions/'.$session->id.'/events/stream';

        // 把这个用户的名额占满（别的会话）
        $slots = app(StreamSlots::class);
        $slots->acquire(7, 42, 'turn:9001');
        $slots->acquire(7, 42, 'turn:9002');

        $this->get($url, $headers)
            ->assertStatus(429)
            ->assertJsonPath('code', 'AI_STREAM_LIMIT')
            ->assertHeader('Retry-After');

        // 腾出一个之后能连上；回合已结束，流发完 end 就收尾并归还名额
        $this->travel(31)->seconds();
        $response = $this->get($url, $headers);
        $response->assertOk();
        $this->assertStringContainsString('event: end', $response->streamedContent());
        $this->assertSame(0, $slots->count(7));
    }
}
