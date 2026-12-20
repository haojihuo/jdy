<?php

namespace Tests\Concurrency;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * 真并发公共部分：fork 多个进程同一时刻动手；假 billing 的状态放在带锁的文件里，各进程看到的是同一份。
 * 只在 MySQL 临时库（库名含 tmp）上跑，sqlite 没有行锁，默认跳过：
 *   PARTNER_CONCURRENCY=1 DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=wrap_<包名>_tmp_x DB_USERNAME=… DB_PASSWORD=… \
 *     php vendor/bin/phpunit tests/Concurrency
 * 不能用 RefreshDatabase 的外层事务（子进程看不到未提交数据），改成 migrate:fresh 真提交。
 */
trait RacesOnMysql
{
    /** 假 billing 的状态文件（tempnam 建的单个文件，收尾只删它自己） */
    private string $store = '';

    /** 建单后隔多久才给应答（毫秒） */
    private int $createReplyDelay = 0;

    protected function setUp(): void
    {
        if (getenv('PARTNER_CONCURRENCY') !== '1' || ! function_exists('pcntl_fork') || getenv('DB_CONNECTION') !== 'mysql' || ! str_contains((string) getenv('DB_DATABASE'), 'tmp')) {
            $this->markTestSkipped('需要 PARTNER_CONCURRENCY=1、pcntl 和名字带 tmp 的 MySQL 临时库');
        }
        parent::setUp();
        $this->store = (string) tempnam(sys_get_temp_dir(), 'ptrace-');
        $this->billing(fn (array $s) => ['orders' => [], 'calls' => []]);
        $this->billingHook = fn (string $m, string $p, array $b, int $cid) => $this->sharedBilling($m, $p, $b, $cid);
    }

    protected function tearDown(): void
    {
        if ($this->store !== '' && is_file($this->store)) {
            unlink($this->store);
        }
        parent::tearDown();
    }

    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    /** 加锁读改写假 billing 的状态；$fn 返回新状态，返回 null 只读 @return array{orders:array, calls:list<string>} */
    private function billing(?callable $fn = null): array
    {
        $h = fopen($this->store, 'c+');
        flock($h, LOCK_EX);
        $s = json_decode((string) stream_get_contents($h), true) ?: ['orders' => [], 'calls' => []];
        $new = $fn !== null ? $fn($s) : null;
        if ($new !== null) {
            $s = $new;
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, json_encode($s));
            fflush($h);
        }
        flock($h, LOCK_UN);
        fclose($h);

        return $s;
    }

    private function sharedBilling(string $method, string $path, array $body, int $companyId): mixed
    {
        $ok = fn (array $d) => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => $d]);
        $res = null;
        $created = false;
        $this->billing(function (array $s) use ($method, $path, $body, $companyId, $ok, &$res, &$created) {
            $s['calls'][] = $method.' '.$path;
            $find = fn () => collect($s['orders'])->first(fn ($o) => $o['idempotency_key'] === ($body['idempotency_key'] ?? ''));
            if ($method === 'GET' && $path === '/orders-by-key') {
                $o = $find();
                $res = $ok(['found' => $o !== null, 'order' => $o]);
            } elseif ($method === 'POST' && $path === '/orders') {
                $o = $find();
                if ($o === null) {
                    $no = 'BO'.str_pad((string) (count($s['orders']) + 1), 6, '0', STR_PAD_LEFT);
                    $o = ['order_no' => $no, 'company_id' => (int) ($body['company_id'] ?? $companyId), 'type' => $body['type'], 'amount_cents' => (int) $body['amount_cents'], 'status' => 'PENDING',
                        'refunded_cents' => 0, 'idempotency_key' => $body['idempotency_key'], 'ref_type' => $body['ref_type'], 'ref_id' => (string) $body['ref_id']];
                    $s['orders'][$no] = $o;
                    $created = true;
                }
                $res = $ok($o);
            } elseif (preg_match('#^/orders/(BO\d+)(/close)?$#', $path, $mm) && isset($s['orders'][$mm[1]])) {
                if (($mm[2] ?? '') !== '' && $s['orders'][$mm[1]]['status'] === 'PAID') {
                    $res = Http::response(['code' => 'STATE_CONFLICT', 'message' => '只有待支付的订单能关闭'], 409);
                } else {
                    if (($mm[2] ?? '') !== '') {
                        $s['orders'][$mm[1]]['status'] = 'CLOSED';
                    }
                    $res = $ok($s['orders'][$mm[1]]);
                }
            }

            return $s;
        });
        if ($created && $this->createReplyDelay > 0) {
            usleep($this->createReplyDelay * 1000);
        }

        return $res;
    }

    /** 直接在 billing 里把单标成某状态（企业付款） */
    private function remote(string $no, string $status): void
    {
        $this->billing(function (array $s) use ($no, $status) {
            $s['orders'][$no]['status'] = $status;

            return $s;
        });
    }

    private function remoteStatus(string $no): string
    {
        return (string) $this->billing()['orders'][$no]['status'];
    }

    private function countCalls(string $line): int
    {
        return count(array_filter($this->billing()['calls'], fn ($c) => $c === $line));
    }

    private function callbackOf(string $no): int
    {
        $o = $this->billing()['orders'][$no];

        return $this->postJson('/api/v1/internal/partner/billing-callback', ['event_key' => $no.':'.$o['status'], 'order_no' => $no, 'status' => $o['status'], 'type' => $o['type'],
            'company_id' => $o['company_id'], 'amount_cents' => $o['amount_cents'], 'ref_type' => $o['ref_type'], 'ref_id' => $o['ref_id'], 'idempotency_key' => $o['idempotency_key']], $this->callbackHeaders())->status();
    }

    /** 这个进程里第一次读到某张表之后停一会儿，把「读完还没锁」的空档撑开 */
    private function pauseAfterFirstRead(string $table, int $ms): void
    {
        $done = false;
        DB::listen(function ($q) use ($table, $ms, &$done): void {
            if (! $done && str_starts_with($q->sql, 'select * from `'.$table.'`')) {
                $done = true;
                usleep($ms * 1000);
            }
        });
    }

    /**
     * 每个动作一个进程，同一时刻开始（键为毫秒延迟时按延迟错开）。
     *
     * @param list<array{0:callable():mixed, 1?:int}> $jobs @return list<string> ok / HTTP 状态码 / 错误码
     */
    private function raceAll(array $jobs): array
    {
        $at = microtime(true) + 0.5;
        $files = $pids = [];
        DB::disconnect();
        foreach ($jobs as $k => $job) {
            $files[$k] = (string) tempnam(sys_get_temp_dir(), 'ptres-');
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge();
                while (microtime(true) < $at + ($job[1] ?? 0) / 1000) {
                    usleep(200);
                }
                try {
                    $r = ($job[0])();
                    $res = is_int($r) ? (string) $r : 'ok';
                } catch (\Throwable $e) {
                    $res = property_exists($e, 'errorCode') ? (string) $e->errorCode : get_class($e).': '.mb_substr($e->getMessage(), 0, 200);
                }
                file_put_contents($files[$k], $res);
                posix_kill(getmypid(), SIGKILL); // 不跑 PHPUnit 的收尾
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $st);
        }
        DB::reconnect();
        $out = [];
        foreach ($files as $f) {
            $out[] = (string) file_get_contents($f);
            unlink($f);
        }

        return $out;
    }
}
