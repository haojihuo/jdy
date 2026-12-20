<?php

namespace Tests\Feature;

use App\Support\Jdy2\Delegation\DelegateSessionReporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（委托第二批 W3，F §5 第 21 条）：委托会话上报失败进重试队列、补报保序、退避、过期清理。
 */
class Jdy2DelegationSessionOutboxTest extends TestCase
{
    use RefreshDatabase;

    private bool $partnerUp = true;

    /** @var list<array<string, mixed>> partner 实际收到的事件（按到达顺序） */
    private array $received = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2_delegation.partner_url' => 'http://partner.test', 'jdy2_delegation.partner_internal_token' => 'ptok']);
        Http::fake(['http://partner.test/*' => function ($req) {
            if (! $this->partnerUp) {
                return Http::response('down', 502);
            }
            $this->received[] = $req->data();

            return Http::response(['code' => 'OK']);
        }]);
    }

    private function ev(string $event, int $token, int $dlg = 1, int $user = 7): array
    {
        return ['event' => $event, 'delegation_id' => $dlg, 'user_id' => $user, 'token_id' => $token, 'target_kind' => 'production', 'at' => now()->toIso8601String()];
    }

    private function outbox(): int
    {
        return DB::table(DelegateSessionReporter::OUTBOX)->count();
    }

    public function test_success_goes_straight_through(): void
    {
        DelegateSessionReporter::report($this->ev('issued', 1));
        $this->assertSame(0, $this->outbox());
        $this->assertCount(1, $this->received);
        Http::assertSent(fn ($r) => $r->url() === 'http://partner.test/api/v1/internal/partner/delegation-sessions' && $r->header('X-Partner-Internal-Token')[0] === 'ptok');
    }

    public function test_failure_is_queued_and_replayed_in_order(): void
    {
        $this->partnerUp = false;
        DelegateSessionReporter::report($this->ev('issued', 1));
        $this->assertSame(1, $this->outbox());

        // partner 恢复了，但这一组前面还有没送出去的：新事件不抢先发，排在后面
        $this->partnerUp = true;
        DB::table(DelegateSessionReporter::OUTBOX)->update(['next_attempt_at' => now()->addMinutes(5)]); // 第一条还在退避中
        DelegateSessionReporter::report($this->ev('exited', 1));
        DelegateSessionReporter::report($this->ev('issued', 2));
        $this->assertSame(3, $this->outbox());
        $this->assertSame([], $this->received);

        // 别的组不受影响
        DelegateSessionReporter::report($this->ev('issued', 9, 2, 8));
        $this->assertSame([9], array_column($this->received, 'token_id'));

        // 退避到期，命令按原顺序补报
        DB::table(DelegateSessionReporter::OUTBOX)->update(['next_attempt_at' => null]);
        $this->received = [];
        Artisan::call('jdy2:delegation-session-flush');
        $this->assertSame(0, $this->outbox());
        $this->assertSame([['issued', 1], ['exited', 1], ['issued', 2]], array_map(fn ($r) => [$r['event'], $r['token_id']], $this->received));
        $this->assertTrue((bool) $this->received[0]['replayed']);
    }

    public function test_failed_replay_backs_off_and_blocks_rest_of_group(): void
    {
        $this->partnerUp = false;
        DelegateSessionReporter::report($this->ev('issued', 1));
        DelegateSessionReporter::report($this->ev('exited', 1));
        $this->assertSame(2, $this->outbox());

        $r = DelegateSessionReporter::flush();
        $this->assertSame(0, $r['sent']);
        $first = DB::table(DelegateSessionReporter::OUTBOX)->orderBy('id')->first();
        $second = DB::table(DelegateSessionReporter::OUTBOX)->orderBy('id')->skip(1)->first();
        $this->assertSame(1, (int) $first->attempts);
        $this->assertNotNull($first->next_attempt_at);
        $this->assertSame(0, (int) $second->attempts); // 同组后一条本轮没发（保序）
    }

    public function test_flush_is_skipped_while_another_process_holds_the_lock(): void
    {
        // XB2（RB2 P2-9）：cron 正在补报时，请求里顺带的补报直接跳过，不会把同一行再发一次
        $this->partnerUp = false;
        DelegateSessionReporter::report($this->ev('issued', 1));
        $this->partnerUp = true;
        $fh = fopen(storage_path('framework/jdy2-delegate-session-flush.lock'), 'c');
        $this->assertTrue(flock($fh, LOCK_EX | LOCK_NB));
        try {
            $this->assertSame(['sent' => 0, 'waiting' => 0, 'dropped' => 0], DelegateSessionReporter::flush());
            DelegateSessionReporter::report($this->ev('exited', 1)); // 排在积压后面，顺带补报也拿不到锁
            $this->assertSame([], $this->received);
            $this->assertSame(2, $this->outbox());
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        $this->assertSame(2, DelegateSessionReporter::flush()['sent']);
        $this->assertSame([['issued', 1], ['exited', 1]], array_map(fn ($r) => [$r['event'], $r['token_id']], $this->received));
    }

    public function test_expired_rows_are_dropped(): void
    {
        $this->partnerUp = false;
        DelegateSessionReporter::report($this->ev('issued', 1));
        DB::table(DelegateSessionReporter::OUTBOX)->update(['created_at' => now()->subDays(8)]);
        $this->assertSame(1, DelegateSessionReporter::flush()['dropped']);
        $this->assertSame(0, $this->outbox());
    }

    public function test_not_configured_means_no_report_and_no_queue(): void
    {
        config(['jdy2_delegation.partner_url' => '']);
        DelegateSessionReporter::report($this->ev('issued', 1));
        $this->assertSame(0, $this->outbox());
        Http::assertNothingSent();
    }
}
