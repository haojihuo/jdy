<?php

namespace Jdy2\LogClient\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Jdy2\LogClient\LogClient;
use Jdy2\LogClient\LogClientServiceProvider;
use Jdy2\LogClient\Outbox;
use Tests\TestCase;

/**
 * 端到端：客户端写 outbox → flush → 真的 log-service（同一个测试应用里的 /api/v1/internal/log/ingest）→ 库。
 * 由 log-service 的 phpunit「Client」套件跑（log-service composer.json 的 autoload-dev 映射了本包 src / tests）。
 */
class LogClientTest extends TestCase
{
    private bool $down = false;

    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->register(LogClientServiceProvider::class);
        config([
            'jdy_log.url' => 'http://log.test',
            'jdy_log.token' => 'test-log-internal-token',
            'jdy_log.service' => 'custops',
            'jdy_log.hash_key' => 'test-log-hash-key',
            'jdy_log.fallback_file' => sys_get_temp_dir().'/jdy-log-fallback-'.getmypid().'.jsonl',
        ]);
        @unlink((string) config('jdy_log.fallback_file'));
        $this->artisan('migrate', ['--path' => realpath(__DIR__.'/../database/migrations'), '--realpath' => true])->assertExitCode(0);

        // 把客户端的 HTTP 请求转给本应用里的 log-service
        Http::fake(function (ClientRequest $req) {
            $this->calls++;
            if ($this->down) {
                throw new ConnectionException('down');
            }
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
            foreach ($req->headers() as $k => $v) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = is_array($v) ? (string) ($v[0] ?? '') : (string) $v;
            }
            $resp = $this->call('POST', '/api/v1/internal/log/ingest', [], [], [], $server, $req->body());

            return Http::response($resp->getContent(), $resp->getStatusCode(), ['Content-Type' => 'application/json']);
        });
    }

    protected function tearDown(): void
    {
        @unlink((string) config('jdy_log.fallback_file'));
        parent::tearDown();
    }

    private function outbox(): Outbox
    {
        return app(Outbox::class);
    }

    public function test_record_only_writes_outbox_and_is_sanitized(): void
    {
        $this->assertTrue(LogClient::audit([
            'side' => 'platform', 'company_id' => 12, 'actor_user_id' => 900, 'module' => 'customer', 'action' => 'customer.view_detail',
            'target_type' => 'company', 'target_id' => '12', 'target_name' => '联系人 13812345678', 'result' => 'success',
            'diff' => ['password' => 'p@ss', 'contact' => ['mobile' => '13812345678']], 'token' => 'top-level-secret',
        ]));
        $this->assertSame(0, $this->calls, '记录时不发网络请求');
        $row = DB::table('jdy_log_outbox')->first();
        $this->assertSame('audit', $row->kind);
        $this->assertStringStartsWith('c-', $row->source_id);
        foreach (['p@ss', '13812345678', 'top-level-secret'] as $bad) {
            $this->assertStringNotContainsString($bad, $row->payload);
        }
        $p = json_decode($row->payload, true);
        $this->assertArrayNotHasKey('token', $p);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $p['at']);
    }

    public function test_flush_delivers_and_deletes_rows_idempotently(): void
    {
        LogClient::audit(['source_id' => 'cust-1', 'module' => 'customer', 'action' => 'customer.list', 'result' => 'success', 'company_id' => 3]);
        LogClient::event(['type' => 'customer.snapshot', 'company_id' => 3, 'qty' => 10]);
        LogClient::security(['type' => 'export_anomaly', 'severity' => 'high', 'detail' => ['rows' => 100000]]);
        LogClient::login(['account' => '+8613812345678', 'result' => 'fail', 'event' => 'login', 'method' => 'password', 'ip' => '1.2.3.4']);
        $s = $this->outbox()->flush();
        $this->assertSame([4, 0, 0], [$s['sent'], $s['rejected'], $s['failed']]);
        $this->assertSame(0, $this->outbox()->pending());
        $a = DB::table('audit_logs')->first();
        $this->assertSame(['custops', 'cust-1', 'customer.list'], [$a->source, $a->source_id, $a->action]);
        $l = DB::table('login_logs')->first();
        $this->assertSame('138****5678', $l->account_masked);
        $this->assertSame(hash_hmac('sha256', '13812345678', 'test-log-hash-key'), $l->account_hash);
        $this->assertSame(1, DB::table('event_index')->count());
        $this->assertSame(1, DB::table('security_events')->count());

        // 同一个 source_id 再记一次：outbox 层就去掉了；就算到了 log-service 也是 duplicate
        LogClient::audit(['source_id' => 'cust-1', 'module' => 'customer', 'action' => 'customer.list', 'result' => 'success']);
        $this->outbox()->flush();
        $this->assertSame(1, DB::table('audit_logs')->count());
    }

    public function test_service_down_keeps_rows_with_backoff_then_delivers(): void
    {
        $this->down = true;
        LogClient::audit(['module' => 'customer', 'action' => 'a', 'result' => 'success']);
        $s = $this->outbox()->flush();
        $this->assertSame(1, $s['failed']);
        $this->assertStringStartsWith('connect', (string) $s['error']);
        $row = DB::table('jdy_log_outbox')->first();
        $this->assertSame(1, (int) $row->attempts);
        $calls = $this->calls;
        $this->outbox()->flush();
        $this->assertSame($calls, $this->calls, '退避期内不重试');

        $this->down = false;
        $this->travel(2)->minutes();
        $this->assertSame(1, $this->outbox()->flush()['sent']);
        $this->assertSame(1, DB::table('audit_logs')->count());
        $this->assertSame(0, $this->outbox()->pending());
    }

    public function test_wrong_token_is_a_failure_not_a_drop(): void
    {
        config(['jdy_log.token' => 'wrong']);
        LogClient::audit(['module' => 'm', 'action' => 'a', 'result' => 'success']);
        $s = $this->outbox()->flush();
        $this->assertSame('http 403 LOG_FORBIDDEN', $s['error']);
        $this->assertSame(1, $this->outbox()->pending());

        config(['jdy_log.token' => '']);
        $calls = $this->calls;
        $this->travel(5)->minutes();
        $this->assertSame('token_not_configured', $this->outbox()->flush()['error']);
        $this->assertSame($calls, $this->calls);
    }

    public function test_rejected_records_are_dropped_not_retried(): void
    {
        LogClient::audit(['module' => 'customer', 'result' => 'success']); // 缺 action
        LogClient::audit(['module' => 'customer', 'action' => 'ok', 'result' => 'success']);
        $s = $this->outbox()->flush();
        $this->assertSame([1, 1], [$s['sent'], $s['rejected']]);
        $this->assertSame(0, $this->outbox()->pending());
    }

    public function test_outbox_table_unavailable_falls_back_to_file_then_recovers(): void
    {
        config(['jdy_log.table' => 'no_such_table']);
        $this->assertTrue(LogClient::audit(['source_id' => 'fb-1', 'module' => 'm', 'action' => 'a', 'result' => 'success']));
        $this->assertFileExists((string) config('jdy_log.fallback_file'));
        config(['jdy_log.table' => 'jdy_log_outbox']);
        $s = $this->outbox()->flush();
        $this->assertSame([1, 1], [$s['restored'], $s['sent']]);
        $this->assertSame('fb-1', DB::table('audit_logs')->value('source_id'));
    }

    public function test_disabled_writes_nothing_and_never_throws(): void
    {
        config(['jdy_log.enabled' => false]);
        $this->assertFalse(LogClient::audit(['module' => 'm', 'action' => 'a', 'result' => 'success']));
        $this->assertSame(0, $this->outbox()->pending());
        config(['jdy_log.enabled' => true, 'jdy_log.table' => 'no_such_table', 'jdy_log.fallback_file' => '/nonexistent-dir/x.jsonl']);
        $this->assertFalse(LogClient::audit(['module' => 'm', 'action' => 'a', 'result' => 'success']));
        $this->assertFalse(LogClient::record('bogus', []));
    }

    public function test_expired_rows_are_purged(): void
    {
        $this->down = true;
        LogClient::audit(['module' => 'm', 'action' => 'a', 'result' => 'success']);
        $this->travel(8)->days();
        $this->assertSame(1, $this->outbox()->flush()['expired']);
        $this->assertSame(0, $this->outbox()->pending());
    }

    public function test_audit_request_fills_actor_from_gateway_headers(): void
    {
        $req = Request::create('/api/v1/custops/customers/12', 'GET', [], [], [], [
            'HTTP_X_USER_ID' => '900', 'HTTP_X_COMPANY_ID' => '1', 'HTTP_X_PLATFORM_ADMIN' => '1', 'HTTP_X_REAL_IP' => '203.0.113.9',
            'HTTP_X_REQUEST_ID' => 'gw-req-1', 'HTTP_USER_AGENT' => 'UA/1.0',
        ]);
        LogClient::auditRequest($req, ['module' => 'customer', 'action' => 'customer.view_detail', 'company_id' => 12, 'target_id' => '12']);
        $this->outbox()->flush();
        $a = DB::table('audit_logs')->first();
        $this->assertSame([900, 1, 'platform', '203.0.113.9', 'gw-req-1', 'GET', '/api/v1/custops/customers/12', 'success', 12],
            [(int) $a->actor_user_id, (int) $a->actor_company_id, $a->side, $a->ip, $a->request_id, $a->method, $a->route, $a->result, (int) $a->company_id]);
    }

    public function test_flush_command_and_schedule_registration(): void
    {
        LogClient::audit(['module' => 'm', 'action' => 'a', 'result' => 'success']);
        $this->artisan('jdy-log:flush')->assertExitCode(0);
        $this->assertSame(0, $this->outbox()->pending());
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => $e->command)->implode(' ');
        $this->assertStringContainsString('jdy-log:flush', $events);
    }

    public function test_service_name_derivation(): void
    {
        config(['jdy_log.service' => '', 'app.name' => 'jdy2-custops']);
        $this->assertSame('custops', LogClient::serviceName());
        config(['app.name' => 'Weird Name!!']);
        $this->assertSame('weird-name', LogClient::serviceName());
    }
}
