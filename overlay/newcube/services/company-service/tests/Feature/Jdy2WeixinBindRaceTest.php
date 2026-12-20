<?php

namespace Tests\Feature;

use App\Jdy2Weixin\BindTickets;
use App\Jdy2Weixin\TokenStore;
use App\Models\Company;
use App\Models\CompanyWeixinConfig;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 契约 product/31：真正的并发 —— 多个独立 PHP 进程同一时刻发请求，共用一个 sqlite 文件、一个文件缓存和一个假微信。
 * （线上是 MySQL + Redis；这里验证的是锁、version 和一次性票据的写法，不是这两个组件。）
 */
class Jdy2WeixinBindRaceTest extends TestCase
{
    private const APPID = 'wx0123456789abcdef';

    private const N = 6;

    private string $dir = '';

    private string $wx = '';

    private int $cid = 0;

    /** @var resource|null */
    private $server = null;

    private string $secret = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = str_repeat('a', 32);
        $this->dir = sys_get_temp_dir().'/jdy2-wxrace-'.bin2hex(random_bytes(5));
        mkdir($this->dir.'/cache', 0700, true);
        touch($this->dir.'/race.sqlite');
        config([
            'database.connections.sqlite.database' => $this->dir.'/race.sqlite', 'cache.default' => 'file',
            'cache.stores.file.path' => $this->dir.'/cache', 'cache.stores.file.lock_path' => $this->dir.'/cache',
        ]);
        DB::purge('sqlite');
        Cache::forgetDriver('file');
        Artisan::call('migrate', ['--force' => true]);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $this->wx = 'http://127.0.0.1:'.$port;
        $this->server = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, base_path('tests/Support/jdy2_weixin_race_worker.php')],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null,
            ['WX_LOG' => $this->dir.'/wx.log', 'PHP_CLI_SERVER_WORKERS' => '8', 'PATH' => (string) getenv('PATH')]);
        for ($i = 0; $i < 100 && ! ($s = @fsockopen('127.0.0.1', $port, $e, $m, 0.1)); $i++) {
            usleep(50_000);
        }
        $this->assertNotFalse($s ?? false, '假微信没有起来');
        fclose($s);

        $this->cid = (int) Company::query()->create(['name' => 'R', 'code' => 'RACE', 'status' => 'active'])->id;
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        DB::disconnect('sqlite');
        // 先确认是自己建的目录再删（product/36 第 5 条）：setUp 没走完时 dir 是空串
        if (str_starts_with($this->dir, sys_get_temp_dir().'/jdy2-wxrace-') && is_dir($this->dir)) {
            (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->dir);
        }
        parent::tearDown();
    }

    /**
     * @param  list<array<string, mixed>>  $jobs
     * @return list<array{status: int, body: mixed}>
     */
    private function race(array $jobs): array
    {
        $at = microtime(true) + 2.5;
        $procs = [];
        foreach ($jobs as $job) {
            $p = proc_open([PHP_BINARY, base_path('tests/Support/jdy2_weixin_race_worker.php'), json_encode($job + ['dir' => $this->dir, 'wx' => $this->wx, 'cid' => $this->cid, 'at' => $at])],
                [1 => ['pipe', 'w'], 2 => ['file', $this->dir.'/stderr.log', 'a']], $pipes);
            $procs[] = [$p, $pipes[1]];
        }
        $out = [];
        foreach ($procs as [$p, $pipe]) {
            $raw = (string) stream_get_contents($pipe);
            proc_close($p);
            $json = json_decode($raw, true);
            $this->assertIsArray($json, $raw.@file_get_contents($this->dir.'/stderr.log'));
            $out[] = $json;
        }

        return $out;
    }

    private function wxCount(string $part): int
    {
        return substr_count((string) @file_get_contents($this->dir.'/wx.log'), $part);
    }

    private function credentialsDone(): void
    {
        CompanyWeixinConfig::query()->create(['company_id' => $this->cid, 'appid' => self::APPID, 'appsecret' => $this->secret]);
        DB::table('jdy2_weixin_bind')->insert(['company_id' => $this->cid, 'credentials_ok_at' => now(), 'credentials_hash' => TokenStore::fingerprint(self::APPID, $this->secret),
            'domain_ok_at' => now(), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** 同时点「发布菜单」：只发一次，所有人都看到成功 */
    public function test_publishing_at_the_same_time_publishes_once(): void
    {
        $this->credentialsDone();
        $out = $this->race(array_fill(0, self::N, ['path' => '/api/v1/weixin/bind/menu', 'body' => ['mode' => 'default', 'version' => 1]]));
        $this->assertSame(array_fill(0, self::N, 200), array_column($out, 'status'), json_encode($out, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $this->wxCount('/menu/create'));
        $this->assertSame(2, (int) DB::table('jdy2_weixin_bind')->value('version'));
    }

    /** 同时保存不同的密钥：只有一个成，其余提示刷新；库里的密钥和指纹是同一份 */
    public function test_saving_credentials_at_the_same_time_keeps_one(): void
    {
        $jobs = [];
        foreach (range(0, self::N - 1) as $i) {
            $jobs[] = ['path' => '/api/v1/weixin/bind/credentials', 'body' => ['appid' => self::APPID, 'appsecret' => str_repeat((string) $i, 32), 'version' => 0]];
        }
        $out = $this->race($jobs);
        $count = array_count_values(array_column($out, 'status'));
        $this->assertSame(1, $count[200] ?? 0, json_encode($out, JSON_UNESCAPED_UNICODE));
        $this->assertSame(self::N - 1, $count[409] ?? 0);
        $this->assertSame(1, DB::table('jdy2_weixin_bind')->count());
        $cfg = CompanyWeixinConfig::query()->where('company_id', $this->cid)->first();
        $this->assertSame(TokenStore::fingerprint($cfg->appid, $cfg->appsecret), DB::table('jdy2_weixin_bind')->value('credentials_hash'));
    }

    /** 同一张票据同时确认几次：只有一次算数，只问一次微信 */
    public function test_one_ticket_confirms_once(): void
    {
        $this->credentialsDone();
        $t = app(BindTickets::class)->issue($this->cid, TokenStore::fingerprint(self::APPID, $this->secret));
        $out = $this->race(array_fill(0, self::N, ['path' => '/api/v1/weixin/bind/test-confirm', 'body' => ['ticket' => $t['secret'], 'code' => 'C']]));
        $count = array_count_values(array_column($out, 'status'));
        $this->assertSame([1, self::N - 1], [$count[200] ?? 0, $count[410] ?? 0], json_encode($out, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $this->wxCount('/sns/oauth2/access_token'));
        $this->assertSame('success', app(BindTickets::class)->status($t['id'], $this->cid)['status']);
    }

    /** 令牌过期的一瞬间很多请求同时来：只去微信取一次 */
    public function test_token_is_fetched_once(): void
    {
        $this->credentialsDone();
        $out = $this->race(array_fill(0, self::N, ['token_for' => $this->cid]));
        $this->assertSame(array_fill(0, self::N, 'AT'), array_column($out, 'body'));
        $this->assertSame(1, $this->wxCount('/stable_token'));
    }
}
