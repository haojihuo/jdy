<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * X1：E4 口令与来源绑定、系统运行类记录（digest / job / health）只收 log-digest、/sys/* 查询。
 */
class SystemLogTest extends TestCase
{
    private function send(array $records, array $headers)
    {
        return $this->postJson('/api/v1/internal/log/ingest', ['records' => $records], $headers);
    }

    private function ev(string $id): array
    {
        return ['kind' => 'event', 'source_id' => $id, 'type' => 'x.y'];
    }

    public function test_source_bound_token(): void
    {
        // 专属口令：不带 X-Service-Name 也行，来源就是绑定名
        $this->send([$this->ev('e1')], ['X-Log-Internal-Token' => 'test-log-source-gateway'])->assertOk()->assertJsonPath('data.accepted', 1);
        $this->assertSame('gateway', DB::table('event_index')->value('source'));
        // 带了就必须一致
        $this->send([$this->ev('e2')], ['X-Log-Internal-Token' => 'test-log-source-gateway', 'X-Service-Name' => 'billing'])
            ->assertStatus(403)->assertJsonPath('code', 'LOG_SOURCE_MISMATCH');
        $this->send([$this->ev('e2')], ['X-Log-Internal-Token' => 'test-log-source-digest', 'X-Service-Name' => 'gateway'])
            ->assertStatus(403)->assertJsonPath('code', 'LOG_SOURCE_MISMATCH');
        $this->assertSame(1, DB::table('event_index')->count());
    }

    public function test_shared_token_cannot_claim_reserved_or_bound_sources(): void
    {
        foreach (['gateway', 'log-digest', 'log-service', 'log-anything', 'sync.x'] as $name) {
            $this->send([$this->ev('r-'.$name)], ['X-Log-Internal-Token' => 'test-log-internal-token', 'X-Service-Name' => $name])
                ->assertStatus(403)->assertJsonPath('code', 'LOG_SOURCE_RESERVED');
        }
        config(['logcenter.source_tokens' => config('logcenter.source_tokens') + [hash('sha256', 'custops-tok') => 'custops']]);
        $this->send([$this->ev('c1')], ['X-Log-Internal-Token' => 'test-log-internal-token', 'X-Service-Name' => 'custops'])
            ->assertStatus(403)->assertJsonPath('code', 'LOG_SOURCE_RESERVED');
        $this->send([$this->ev('c1')], ['X-Log-Internal-Token' => 'custops-tok', 'X-Service-Name' => 'custops'])->assertOk();
        // 没有专属口令的来源：compat 下照收
        $this->send([$this->ev('b1')], ['X-Log-Internal-Token' => 'test-log-internal-token', 'X-Service-Name' => 'billing'])->assertOk();
        $this->assertSame(['billing', 'custops'], DB::table('event_index')->orderBy('source')->pluck('source')->all());
    }

    public function test_shared_token_off_mode(): void
    {
        config(['logcenter.shared_token_mode' => 'off']);
        $this->send([$this->ev('b1')], ['X-Log-Internal-Token' => 'test-log-internal-token', 'X-Service-Name' => 'billing'])
            ->assertStatus(403)->assertJsonPath('code', 'LOG_FORBIDDEN');
        $this->send([$this->ev('g1')], ['X-Log-Internal-Token' => 'test-log-source-gateway'])->assertOk();
    }

    private function sysRecords(): array
    {
        $now = gmdate('Y-m-d\TH:i:s\Z', time() - 60);

        return [
            ['kind' => 'digest', 'source_id' => 'd1', 'at' => $now, 'service' => 'billing', 'file_key' => 'billing.laravel', 'level' => 'error',
                'signature' => str_repeat('a', 40), 'count' => 7, 'sample' => 'SQLSTATE fail token=abcdef1234567890abcdef 13800138000'],
            ['kind' => 'digest', 'source_id' => 'd2', 'at' => $now, 'service' => 'billing', 'level' => 'error', 'signature' => str_repeat('a', 40), 'count' => 3],
            ['kind' => 'digest', 'source_id' => 'd3', 'at' => $now, 'service' => 'nginx', 'level' => 'slow', 'signature' => str_repeat('b', 40), 'count' => 2],
            ['kind' => 'job', 'source_id' => 'j1', 'job' => 'billing-settle', 'run_user' => 'nginx', 'started_at' => $now, 'ended_at' => $now, 'exit_code' => 0, 'duration_ms' => 120, 'runs' => 5, 'fails' => 0],
            ['kind' => 'job', 'source_id' => 'j2', 'job' => 'billing-settle', 'run_user' => 'nginx', 'started_at' => $now, 'exit_code' => 1, 'duration_ms' => 50, 'error_sample' => 'password=hunter2 failed'],
            ['kind' => 'health', 'source_id' => 'h1', 'at' => $now, 'target' => 'http:127.0.0.1:9231/health', 'check_kind' => 'http', 'ok' => true, 'latency_ms' => 12],
            ['kind' => 'health', 'source_id' => 'h2', 'at' => $now, 'target' => 'disk:/', 'check_kind' => 'disk', 'ok' => false, 'value' => 93, 'detail' => 'used 93%'],
        ];
    }

    public function test_system_kinds_only_from_log_digest(): void
    {
        $recs = $this->sysRecords();
        $this->ingest($recs, 'gateway')->assertOk()->assertJsonPath('data.accepted', 0)->assertJsonPath('data.rejected.0.reason', 'kind_not_allowed');
        $this->send($recs, ['X-Log-Internal-Token' => 'test-log-internal-token', 'X-Service-Name' => 'billing'])->assertOk()->assertJsonPath('data.accepted', 0);
        $this->ingest($recs, 'log-digest')->assertOk()->assertJsonPath('data.accepted', 7)->assertJsonPath('data.rejected', []);
        $this->assertSame(3, DB::table('sys_digest')->count());
        $this->assertSame(2, DB::table('job_runs')->count());
        $this->assertSame(2, DB::table('health_checks')->count());
        $this->assertStringNotContainsString('13800138000', (string) DB::table('sys_digest')->where('source_id', 'd1')->value('sample'));
        $this->assertStringNotContainsString('hunter2', (string) DB::table('job_runs')->where('source_id', 'j2')->value('error_sample'));
        $this->assertSame(1, (int) DB::table('job_runs')->where('source_id', 'j2')->value('fails'));
        // 幂等
        $this->ingest($recs, 'log-digest')->assertJsonPath('data.duplicates', 7);
        // 校验
        $bad = [
            ['kind' => 'digest', 'source_id' => 'x1', 'service' => 'a', 'level' => 'error', 'signature' => 'nothex', 'count' => 1],
            ['kind' => 'digest', 'source_id' => 'x2', 'service' => 'ab', 'level' => 'error', 'signature' => str_repeat('c', 40), 'count' => 0],
            ['kind' => 'job', 'source_id' => 'x3', 'job' => 'a', 'exit_code' => 999],
            ['kind' => 'health', 'source_id' => 'x4', 'target' => 'disk:/', 'ok' => 'maybe'],
            ['kind' => 'health', 'source_id' => 'x5', 'target' => 'bad target!', 'ok' => true],
        ];
        $res = $this->ingest($bad, 'log-digest')->assertOk()->assertJsonPath('data.accepted', 0);
        $this->assertCount(5, $res->json('data.rejected'));
    }

    public function test_sys_queries(): void
    {
        $this->ingest($this->sysRecords(), 'log-digest')->assertJsonPath('data.accepted', 7);
        $this->getJson('/api/v1/log/admin/sys/top')->assertStatus(403);
        $this->getJson('/api/v1/log/admin/sys/top', $this->admin(900, false))->assertStatus(403);

        $top = $this->getJson('/api/v1/log/admin/sys/top', $this->admin())->assertOk();
        $this->assertSame('billing', $top->json('data.items.0.service'));
        $this->assertSame(10, $top->json('data.items.0.count'));
        $this->assertCount(1, $top->json('data.items'), '默认只看 error 及以上');
        $slow = $this->getJson('/api/v1/log/admin/sys/top?level=slow', $this->admin())->assertOk();
        $this->assertSame('nginx', $slow->json('data.items.0.service'));

        $this->getJson('/api/v1/log/admin/sys/digest?service=billing', $this->admin())->assertOk()->assertJsonCount(2, 'data.items');
        $this->getJson('/api/v1/log/admin/sys/digest?service=Bad!', $this->admin())->assertStatus(422);
        $trend = $this->getJson('/api/v1/log/admin/sys/trend', $this->admin())->assertOk();
        $this->assertSame(10, $trend->json('data.items.0.total'));

        $jobs = $this->getJson('/api/v1/log/admin/sys/jobs', $this->admin())->assertOk();
        $this->assertSame('billing-settle', $jobs->json('data.items.0.job'));
        $this->assertSame(6, $jobs->json('data.items.0.runs'));
        $this->assertSame(1, $jobs->json('data.items.0.fails'));
        $this->assertSame(1, $jobs->json('data.items.0.last_fail_exit_code'));
        $this->getJson('/api/v1/log/admin/sys/job-runs?failed=1', $this->admin())->assertOk()->assertJsonCount(1, 'data.items');

        $h = $this->getJson('/api/v1/log/admin/sys/health', $this->admin())->assertOk();
        $this->assertCount(2, $h->json('data.items'));
        $this->getJson('/api/v1/log/admin/sys/health?check_kind=disk', $this->admin())->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson('/api/v1/log/admin/sys/health?check_kind=evil', $this->admin())->assertStatus(422);
        $this->getJson('/api/v1/log/admin/sys/health?target='.rawurlencode('disk:/'), $this->admin())->assertOk()->assertJsonCount(1, 'data.items');   // 测试助手会去掉 URL 末尾的 /

        $this->getJson('/api/v1/log/admin/sys/sync', $this->admin())->assertOk()->assertJsonPath('data.items', []);
        $this->assertGreaterThanOrEqual(9, DB::table('log_access_audit')->where('endpoint', 'like', 'sys.%')->count(), '每次查询都留痕');
    }

    public function test_tail_reads_only_snapshot_dir_and_no_symlinks(): void
    {
        $dir = sys_get_temp_dir().'/jdy2-x1-tail-'.bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        config(['logcenter.logtail_dir' => $dir]);
        file_put_contents($dir.'/index.json', json_encode(['updated_at' => '2026-12-08T10:00:00+08:00', 'items' => [
            ['key' => 'nginx.error', 'group' => 'nginx', 'lines' => 2], ['key' => '../etc/passwd', 'lines' => 1],
        ]]));
        file_put_contents($dir.'/nginx.error.txt', "line one\nAuthorization: Bearer abcdefghijklmnopqrstuvwxyz0123456789\n");
        $secret = $dir.'/outside.txt';
        file_put_contents($secret, 'TOPSECRET');
        symlink($secret, $dir.'/linked.txt');
        try {
            $idx = $this->getJson('/api/v1/log/admin/sys/tail', $this->admin())->assertOk();
            $this->assertSame(['nginx.error'], array_column($idx->json('data.items'), 'key'));
            $t = $this->getJson('/api/v1/log/admin/sys/tail/nginx.error', $this->admin())->assertOk();
            $this->assertSame('line one', $t->json('data.lines.0'));
            $this->assertStringNotContainsString('abcdefghijklmnopqrstuvwxyz0123456789', json_encode($t->json()));
            $this->getJson('/api/v1/log/admin/sys/tail/linked', $this->admin())->assertStatus(404);
            $this->getJson('/api/v1/log/admin/sys/tail/missing', $this->admin())->assertStatus(404);
            $this->getJson('/api/v1/log/admin/sys/tail/..%2Foutside', $this->admin())->assertStatus(404);
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
            @unlink($dir.'/linked.txt');
            @rmdir($dir);
        }
    }

    public function test_health_endpoint_reports_token_names_not_values(): void
    {
        $h = $this->getJson('/health')->assertOk();
        $body = $h->getContent();
        $this->assertStringContainsString('gateway', $body);
        $this->assertStringNotContainsString('10135a51cb8d6b5ace4a51a6cb52a9ba68b98862e0606d0c862b5be3c70676fc', $body);
        $this->assertStringNotContainsString('test-log-source-gateway', $body);
    }
}
