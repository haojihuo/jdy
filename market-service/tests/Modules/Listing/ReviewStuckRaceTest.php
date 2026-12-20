<?php

namespace Tests\Modules\Listing;

use App\Modules\Listing\Services\ReviewPipeline;
use Database\Seeders\PricingSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 真并发（只在 MySQL + pcntl 上跑）：签名结果与「建任务应答 → 写任务号」几乎同时发生，哪边先到都要发布，且只发布一次。
 */
final class ReviewStuckRaceTest extends TestCase
{
    use MbFakes;

    private ?\Closure $hook = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('只在 MySQL + pcntl 上跑');
        }
        DB::commit(); // 退出 RefreshDatabase 的事务，让子进程看得到数据
        $this->seed(PricingSeeder::class);
        Http::fake(fn (Request $r) => $this->hook ? ($this->hook)($r) : null);
        $this->fakeUpstreams();
        $this->partner(301, 31);
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'mysql') {
            foreach (DB::select("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name <> 'migrations'") as $row) {
                DB::table($row->t)->delete();
            }
            DB::beginTransaction();
        }
        parent::tearDown();
    }

    private function child(callable $fn): int
    {
        $pid = pcntl_fork();
        if ($pid === 0) {
            DB::purge();
            DB::reconnect();
            try {
                $fn();
            } catch (\Throwable) {
            }
            posix_kill(posix_getpid(), SIGKILL);
        }

        return $pid;
    }

    private function event(string $task, string $sha): void
    {
        $this->postJson('/api/v1/internal/market/installer-events', ['event_uid' => 'ins:'.$task.':sign.done', 'type' => 'sign.done', 'task_id' => $task, 'company_id' => 0,
            'data' => ['unsigned_sha256' => $sha, 'package_sha256' => hash('sha256', 'signed:'.$sha), 'key_id' => 'k1', 'content_hash' => 'ch-1']], $this->internal('installer'));
    }

    public function test_sign_result_racing_with_task_id_always_releases_once(): void
    {
        $this->quotaLimit = 1000;
        for ($i = 0; $i < 40; $i++) {
            $pid = $this->draftProduct(301, '竞态 '.$i);
            [$vid, $sha] = $this->buildPackage(301, $pid, '1.0.0', $this->inventory(['字段'.$i]), 'ch-'.$i);
            $this->postJson('/api/v1/market/partner/products/'.$pid.'/submit', [], $this->gw(301))->assertOk();
            $this->installerEvent('verify.done', $this->lastTask('package_verify')['task_id'], ['passed' => true]);
            $this->installerEvent('smoke.done', $this->lastTask('smoke_install')['task_id'], ['passed' => true]);
            $rid = (int) DB::table('mkl_reviews')->where('product_id', $pid)->value('id');
            $task = (string) (9100 + $i);
            $kids = [];
            $this->hook = function (Request $r) use ($task, $sha, $i, &$kids) {
                if ($r->method() !== 'POST' || ($r['task_type'] ?? '') !== 'package_sign') {
                    return null;
                }
                // 两个投递方（worker 自己冲刷 + 每分钟补投）同时送，错开几毫秒
                foreach ([0, 1] as $k) {
                    $kids[] = $this->child(function () use ($task, $sha, $i, $k) {
                        usleep(($i % 10) * 1500 + $k * 700);
                        $this->event($task, $sha);
                    });
                }
                DB::purge(); // fork 之后父进程换新连接，不和子进程共用
                DB::reconnect();
                usleep(($i % 7) * 2000);

                return Http::response(['code' => 'OK', 'data' => ['task_id' => $task, 'status' => 'PENDING']], 201);
            };
            $this->postJson('/api/v1/market/admin/reviews/'.$rid.'/approve', [], $this->admin())->assertOk();
            foreach ($kids as $k) {
                pcntl_waitpid($k, $st);
            }
            $this->hook = null;
            $this->assertSame('RELEASED', DB::table('mkt_product_versions')->where('id', $vid)->value('review_status'), '第 '.$i.' 轮没有发布');
            $this->assertSame('RELEASED', DB::table('mkl_reviews')->where('id', $rid)->value('status'));
            $this->assertSame(1, DB::table('mkt_product_status_log')->where('version_id', $vid)->where('to', 'RELEASED')->count(), '第 '.$i.' 轮发布了不止一次');
            $this->assertSame(0, DB::table('mkt_events')->where('status', 'FAILED')->count());
        }
        $this->assertSame(0, app(ReviewPipeline::class)->reconcile()['replayed']);
    }
}
