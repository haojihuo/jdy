<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\Sequence;
use App\Modules\License\Services\Licenses;
use App\Modules\Trade\Services\Checkout;
use App\Modules\Trade\Services\Orders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 真并发（行锁 / CAS / 唯一键）：只在 MySQL 上跑，sqlite 自动跳过。手工：
 *   DB_CONNECTION=mysql DB_DATABASE=jdy2_tmp_mkt_ma DB_USERNAME=... php vendor/bin/phpunit --filter ConcurrencyTest
 * 子进程 fork 后各自重连数据库同时动手，最后只看库里的结果。
 */
class ConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('只在 MySQL + pcntl 上跑');
        }
        DB::commit(); // 退出 RefreshDatabase 的事务，让子进程看得到数据
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'mysql') {
            // fork 子进程的写入已提交，清空全部业务表（不只是本测试用到的），免得污染后续测试
            foreach (DB::select("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name <> 'migrations'") as $row) {
                DB::table($row->t)->delete();
            }
            DB::beginTransaction();
        }
        parent::tearDown();
    }

    private function race(int $n, callable $fn): void
    {
        $pids = [];
        for ($i = 0; $i < $n; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge();
                DB::reconnect();
                try {
                    $fn($i);
                } catch (\Throwable) {
                }
                posix_kill(posix_getpid(), SIGKILL);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $p) {
            pcntl_waitpid($p, $status);
        }
        DB::purge();
        DB::reconnect();
    }

    public function test_same_submit_token_creates_one_order(): void
    {
        [, $sid] = $this->makeProduct([], ['pricing_mode' => 'FREE', 'license_type' => 'FREE', 'list_price_cents' => 0]);
        $q = app(Checkout::class)->quote(5, 10, ['items' => [['sku_id' => $sid]]]);
        $token = app(Checkout::class)->issueToken(5, 10, $q);
        $this->race(6, fn () => app(Orders::class)->submit($token, 5, 10));
        $this->assertSame(1, DB::table('mkt_orders')->count());
        $this->assertSame(1, DB::table('lic_licenses')->count());
    }

    public function test_same_source_ref_grants_once(): void
    {
        [$pid] = $this->makeProduct();
        $this->race(6, fn () => app(Licenses::class)->grant(['company_id' => 5, 'product_id' => $pid, 'type' => 'PERPETUAL', 'mode' => 'COPY', 'source' => 'ORDER', 'source_ref' => 'race']));
        $this->assertSame(1, DB::table('lic_licenses')->count());
    }

    /** 某种单号第一次被用到时（表里还没有那一行）多人同时取号：都要成功、连续不重复，不能死锁 */
    public function test_first_use_of_a_number_prefix_does_not_deadlock(): void
    {
        for ($round = 0; $round < 8; $round++) {
            $at = microtime(true) + 0.2;
            $this->race(8, function () use ($round, $at) {
                while (microtime(true) < $at) {
                    usleep(100);
                }
                DB::transaction(function () use ($round) {
                    $no = app(Sequence::class)->next('R'.$round);
                    DB::table('mkt_settings')->insert(['key' => $no, 'value' => '1']);
                });
            });
            $nos = DB::table('mkt_settings')->where('key', 'like', 'R'.$round.'%')->orderBy('key')->pluck('key')->map(fn ($k) => (int) substr($k, -6))->all();
            $this->assertSame(range(1, 8), $nos, '第 '.$round.' 轮有人取号失败');
        }
    }

    public function test_dual_review_executes_once(): void
    {
        [$pid] = $this->makeProduct();
        $req = Request::create('/x', 'POST');
        $req->attributes->add(['platform_admin' => true, 'user_id' => 900, 'company_id' => 1]);
        $rid = app(DualReview::class)->request($req, 'LICENSE_GRANT', 'company', '5:'.$pid, ['company_id' => 5, 'product_id' => $pid, 'type' => 'FREE', 'mode' => 'COPY'], '补发');
        $this->race(5, function ($i) use ($rid) {
            $r = Request::create('/x', 'POST');
            $r->attributes->add(['platform_admin' => true, 'user_id' => 901 + $i, 'company_id' => 1]);
            app(DualReview::class)->approve($r, $rid);
        });
        $this->assertSame('EXECUTED', DB::table('mkt_dual_reviews')->where('id', $rid)->value('status'));
        $this->assertSame(1, DB::table('lic_licenses')->count());
    }
}
