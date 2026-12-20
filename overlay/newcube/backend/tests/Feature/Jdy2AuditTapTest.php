<?php

namespace Tests\Feature;

use App\Http\Middleware\Jdy2AuditTap;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2LogSpool;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * jdy2 平台后台 W1（overlay 新增测试）：网关审计采集 Jdy2AuditTap（LG2）、登录日志（LG3）、spool 投递 jdy2:log-flush。
 * 跑法（网关目录下）：php vendor/bin/phpunit --filter Jdy2AuditTapTest（需要 87-log-center.mjs 打上 Provider 注册）。
 * users / log-service 全用 Http::fake 假装。不用 Http::swap：那会把各 Provider 挂的 globalRequestMiddleware 丢掉。
 */
class Jdy2AuditTapTest extends TestCase
{
    private string $spool;

    /** @var list<ClientRequest> */
    private array $users = [];

    /** @var list<ClientRequest> */
    private array $logCalls = [];

    /** log.stub 的应答方式：ok | down | 422 */
    private string $logMode = 'ok';

    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->spool = sys_get_temp_dir().'/jdy2-log-spool-'.bin2hex(random_bytes(4));
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_guard.throttle' => 'off',
            'jdy2_log.enabled' => true,
            'jdy2_log.spool_dir' => $this->spool,
            'jdy2_log.url' => 'http://log.stub',
            'jdy2_log.internal_token' => 'test-log-token',
            'jdy2_log.hash_key' => 'test-hash-key',
            'jdy2_log.spool_min_free_mb' => 0,
        ]);
        Http::fake(function (ClientRequest $r) {
            $url = $r->url();
            if (str_contains($url, 'log.stub')) {
                $this->logCalls[] = $r;
                if ($this->logMode === 'down') {
                    throw new ConnectionException('down');
                }
                if ($this->logMode === '422') {
                    return Http::response(['code' => 'LOG_BATCH_INVALID', 'message' => 'x'], 422);
                }

                return Http::response(['code' => 'OK', 'message' => 'ok', 'data' => ['accepted' => count($r->data()['records'] ?? []), 'duplicates' => 0, 'rejected' => []]], 200);
            }
            if (str_contains($url, 'users.stub')) {
                $this->users[] = $r;
                if (str_contains($url, '/auth/me')) {
                    return str_contains($r->header('Authorization')[0] ?? '', 'good')
                        ? Http::response(['user_id' => 77, 'company_id' => 5, 'username' => 'u77', 'identity' => ''], 200)
                        : Http::response(['message' => 'Unauthenticated.'], 401);
                }
                if (str_contains($url, '/auth/login')) {
                    return ($r->data()['password'] ?? '') === 'right-pass'
                        ? Http::response(['user_id' => 77, 'company_id' => 5, 'token' => 'secret-token-value', 'token_type' => 'Bearer'], 200)
                        : Http::response(['code' => 'INVALID_CREDENTIALS', 'message' => '账号或密码错误'], 422);
                }

                return Http::response(['id' => 9], 201);
            }

            return Http::response(['is_platform' => false, 'readonly' => false, 'status' => 'active'], 200);
        });

        // 测试专用路由（挂 api 组，Tap 在组里）：身份直接写进请求属性，免得牵扯整条鉴权链
        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            $as = static function (Request $r): void {
                $r->attributes->set('user_id', 900);
                $r->attributes->set('company_id', 1);
            };
            Route::post('zzw1/things/{id}', static function (Request $r, string $id) use ($as) {
                $as($r);

                return response()->json(['ok' => true, 'id' => $id]);
            });
            Route::get('zzw1/plain', static function (Request $r) use ($as) {
                $as($r);

                return response()->json(['ok' => true]);
            });
            Route::get('zzw1/export', static function (Request $r) use ($as) {
                $as($r);

                return response()->json(['ok' => true]);
            });
            Route::post('zzw1/delegated', static function (Request $r) use ($as) {
                $as($r);
                $r->attributes->set('jdy2_delegate', ['delegation_id' => 1]);

                return response()->json(['ok' => true]);
            });
            Route::post('zzw1/anon', static fn () => response()->json(['message' => 'Unauthenticated.'], 401));
            Route::post('platform/zzw1/denied', static function (Request $r) use ($as) {
                $as($r);

                return response()->json(['code' => 'PLATFORM_ONLY', 'message' => 'no'], 403);
            });
            Route::post('zzw1/boom', static function (Request $r) use ($as) {
                $as($r);
                throw new \RuntimeException('boom');
            });
        });
    }

    protected function tearDown(): void
    {
        foreach (glob($this->spool.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->spool);
        parent::tearDown();
    }

    /** @return list<array<string, mixed>> */
    private function spooled(): array
    {
        $out = [];
        foreach (glob($this->spool.'/log-*.jsonl') ?: [] as $f) {
            foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $out[] = json_decode($line, true);
            }
        }

        return $out;
    }

    private function raw(): string
    {
        return implode("\n", array_map('file_get_contents', glob($this->spool.'/*') ?: []));
    }

    public function test_request_id_issued_client_value_ignored_and_forwarded_to_internal_services(): void
    {
        $res = $this->postJson('/api/v1/auth/login', ['username' => 'u77', 'password' => 'right-pass', 'company_id' => 5], ['X-Request-Id' => 'forged-by-client']);
        $res->assertOk();
        $rid = (string) $res->headers->get('X-Request-Id');
        $this->assertMatchesRegularExpression('/^[0-9a-z]{26}$/', $rid);
        $this->assertNotSame('forged-by-client', $rid);
        $login = collect($this->users)->first(fn (ClientRequest $r) => str_contains($r->url(), '/auth/login'));
        $this->assertNotNull($login);
        $this->assertSame([$rid], $login->header('X-Request-Id'));
        $this->assertSame($rid, $this->spooled()[0]['request_id']);
    }

    public function test_failed_login_recorded_with_masked_account_and_never_the_password(): void
    {
        $this->postJson('/api/v1/auth/login', ['username' => '+86 13812345678', 'password' => 'Wr0ng-Secret!', 'company_id' => 5, 'client' => 'h5'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['username' => '13812345678', 'password' => 'right-pass', 'company_id' => 5])->assertOk();
        $rows = $this->spooled();
        $this->assertCount(2, $rows);
        [$fail, $ok] = $rows;
        $this->assertSame(['login', 'login', 'password', 'fail', 'invalid_credentials', '138****5678', 'h5'],
            [$fail['kind'], $fail['event'], $fail['method'], $fail['result'], $fail['fail_reason'], $fail['account_masked'], $fail['client']]);
        $this->assertSame(hash_hmac('sha256', '13812345678', 'test-hash-key'), $ok['account_hash']);
        $this->assertSame(['success', 77, 5], [$ok['result'], $ok['user_id'], $ok['company_id']]);
        $this->assertStringStartsWith('gw-', $ok['source_id']);
        $raw = $this->raw();
        foreach (['Wr0ng-Secret!', 'right-pass', 'secret-token-value', '13812345678'] as $bad) {
            $this->assertStringNotContainsString($bad, $raw);
        }
    }

    public function test_write_is_audited_with_route_map_and_actor(): void
    {
        config(['jdy2_log.route_map' => [['POST', 'zzw1/things/{id}', 'thing', 'thing.poke', 'thing', 'id', 2]]]);
        $this->postJson('/api/v1/zzw1/things/42', ['password' => 'nope'])->assertOk();
        $rows = $this->spooled();
        $this->assertCount(1, $rows);
        $a = $rows[0];
        $this->assertSame(['audit', 'tenant', 'thing', 'thing.poke', 'thing', '42', 2, 900, 1, 'POST', '/api/v1/zzw1/things/42', 200, 'success'],
            [$a['kind'], $a['side'], $a['module'], $a['action'], $a['target_type'], $a['target_id'], $a['level'], $a['actor_user_id'], $a['actor_company_id'], $a['method'], $a['route'], $a['status'], $a['result']]);
        $this->assertArrayHasKey('duration_ms', $a);
        $this->assertStringNotContainsString('nope', $this->raw(), '请求体不进审计');
    }

    public function test_unmapped_write_falls_back_to_http_method(): void
    {
        $this->postJson('/api/v1/zzw1/things/7')->assertOk();
        $a = $this->spooled()[0];
        $this->assertSame(['zzw1', 'http.post', 1], [$a['module'], $a['action'], $a['level']]);
    }

    public function test_reads_only_when_sensitive(): void
    {
        $this->getJson('/api/v1/zzw1/plain')->assertOk();
        $this->assertSame([], $this->spooled());
        $this->getJson('/api/v1/zzw1/export')->assertOk();
        $rows = $this->spooled();
        $this->assertCount(1, $rows);
        $this->assertSame(['GET', 'http.get', 2], [$rows[0]['method'], $rows[0]['action'], $rows[0]['level']]);
    }

    public function test_skips_delegated_anonymous_and_disabled(): void
    {
        $this->postJson('/api/v1/zzw1/delegated')->assertOk();
        $this->postJson('/api/v1/zzw1/anon')->assertStatus(401);
        config(['jdy2_log.enabled' => false]);
        $res = $this->postJson('/api/v1/zzw1/things/1')->assertOk();
        $this->assertNotEmpty($res->headers->get('X-Request-Id'), '关了采集照样签发 request_id');
        $this->assertSame([], $this->spooled());
    }

    public function test_platform_only_denial_adds_security_event(): void
    {
        $this->postJson('/api/v1/platform/zzw1/denied')->assertStatus(403);
        $rows = $this->spooled();
        $this->assertCount(2, $rows);
        $this->assertSame(['audit', 'platform', 'denied', 'PLATFORM_ONLY', 3], [$rows[0]['kind'], $rows[0]['side'], $rows[0]['result'], $rows[0]['error_code'], $rows[0]['level']]);
        $this->assertSame(['security', 'platform_route_denied', 900], [$rows[1]['kind'], $rows[1]['type'], $rows[1]['user_id']]);
    }

    public function test_server_error_still_audited(): void
    {
        $this->postJson('/api/v1/zzw1/boom')->assertStatus(500);
        $a = $this->spooled()[0];
        $this->assertSame([500, 'fail'], [$a['status'], $a['result']]);
    }

    public function test_fail_open_when_spool_unwritable(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'jdy2nodir');
        config(['jdy2_log.spool_dir' => $file.'/sub']); // 父路径是个文件：建不了目录
        try {
            $this->postJson('/api/v1/zzw1/things/1')->assertOk();
            $this->postJson('/api/v1/auth/login', ['username' => 'u', 'password' => 'x', 'company_id' => 5])->assertStatus(422);
            $this->assertFalse(Jdy2LogSpool::record('audit', ['module' => 'm', 'action' => 'a', 'result' => 'success']));
        } finally {
            @unlink($file);
        }
    }

    public function test_route_map_matching(): void
    {
        $this->assertSame(['role', 'role.update', 'role', '12', 2], Jdy2AuditTap::map('PUT', 'role/12'));
        $this->assertSame(['column', 'column.publish', 'column', '31', 2], Jdy2AuditTap::map('PUT', 'system-apps/3/columns/31/publish'));
        $this->assertSame(['customer', 'customer.change_plan', 'company', '88', 3], Jdy2AuditTap::map('POST', 'platform/customers/88/change-plan'));
        $this->assertSame(['billing', 'billing.admin.write', null, null, 3], Jdy2AuditTap::map('PATCH', 'billing/admin/orders/5'));
        $this->assertSame(['permission', 'perm.admin.view', 'admin_perm', null, 2], Jdy2AuditTap::map('GET', 'admin-perm/staff'));
        $this->assertSame(['platform', 'http.delete', null, null, 3], Jdy2AuditTap::map('DELETE', 'platform/whatever/1'));
        $this->assertTrue(Jdy2AuditTap::isPlatformPath('customer-center/companies'));
        $this->assertFalse(Jdy2AuditTap::isPlatformPath('platformish/x'));
        $this->assertSame('138****5678', Jdy2AuditTap::maskAccount('+8613812345678'));
        $this->assertSame('a***@x.com', Jdy2AuditTap::maskAccount('alice@x.com'));
        $this->assertSame('13812345678', Jdy2AuditTap::canonicalAccount(' +8613812345678 '));
    }

    public function test_flush_delivers_past_minutes_and_deletes_files(): void
    {
        @mkdir($this->spool, 0750, true);
        $old = $this->spool.'/log-'.gmdate('YmdHi', time() - 120).'.jsonl';
        file_put_contents($old, json_encode(['kind' => 'audit', 'source_id' => 'gw-1', 'module' => 'm', 'action' => 'a', 'result' => 'success'])."\n");
        Jdy2LogSpool::record('audit', ['module' => 'm', 'action' => 'b', 'result' => 'success']); // 当前分钟

        $this->artisan('jdy2:log-flush')->assertExitCode(0);
        $this->assertCount(1, $this->logCalls);
        $call = $this->logCalls[0];
        $this->assertSame('http://log.stub/api/v1/internal/log/ingest', $call->url());
        $this->assertSame(['test-log-token'], $call->header('X-Log-Internal-Token'));
        $this->assertSame(['gateway'], $call->header('X-Service-Name'));
        $this->assertSame('gw-1', $call->data()['records'][0]['source_id']);
        $this->assertFileDoesNotExist($old);
        $this->assertCount(1, glob($this->spool.'/log-*.jsonl'), '当前分钟的文件不动');

        $this->artisan('jdy2:log-flush', ['--all' => true])->assertExitCode(0);
        $this->assertCount(0, glob($this->spool.'/log-*.jsonl'));
    }

    public function test_flush_keeps_files_when_down_and_quarantines_poison(): void
    {
        Jdy2LogSpool::record('audit', ['module' => 'm', 'action' => 'a', 'result' => 'success']);
        $this->logMode = 'down';
        $s = Jdy2LogSpool::flush(true);
        $this->assertSame(1, $s['failed_files']);
        $this->assertStringStartsWith('connect', (string) $s['error']);
        $this->assertCount(1, glob($this->spool.'/log-*.jsonl'));

        $this->logMode = '422';
        $s = Jdy2LogSpool::flush(true);
        $this->assertSame(1, $s['quarantined']);
        $this->assertCount(0, glob($this->spool.'/log-*.jsonl'));
        $this->assertCount(1, glob($this->spool.'/bad-log-*.jsonl'));

        config(['jdy2_log.internal_token' => '']);
        Jdy2LogSpool::record('audit', ['module' => 'm', 'action' => 'a', 'result' => 'success']);
        $calls = count($this->logCalls);
        $this->assertSame('token_not_configured', Jdy2LogSpool::flush(true)['error']);
        $this->assertSame($calls, count($this->logCalls));
    }

    public function test_spool_over_age_is_dropped_with_security_event(): void
    {
        @mkdir($this->spool, 0750, true);
        $old = $this->spool.'/log-'.gmdate('YmdHi', time() - 86400 * 20).'.jsonl';
        file_put_contents($old, json_encode(['kind' => 'audit', 'source_id' => 'gw-old', 'module' => 'm', 'action' => 'a', 'result' => 'success'])."\n");
        touch($old, time() - 86400 * 20);
        $s = Jdy2LogSpool::flush(true);
        $this->assertSame(1, $s['dropped_files']);
        $types = collect($this->logCalls)->flatMap(fn (ClientRequest $r) => $r->data()['records'])->pluck('type')->filter()->values()->all();
        $this->assertSame(['audit_spool_dropped'], $types);
    }

    public function test_flush_command_scheduled(): void
    {
        $cmds = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command)->implode(' ');
        $this->assertStringContainsString('jdy2:log-flush', $cmds);
    }
}
