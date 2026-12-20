<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IngestTest extends TestCase
{
    private function login(array $over = []): array
    {
        return $over + [
            'kind' => 'login', 'source_id' => 'L-'.bin2hex(random_bytes(6)), 'at' => '2026-12-08T03:00:00Z',
            'request_id' => 'req-1', 'company_id' => 5, 'user_id' => 9, 'account_masked' => '138****0000',
            'account_hash' => str_repeat('a', 64), 'event' => 'login', 'method' => 'password', 'client' => 'pc',
            'result' => 'success', 'ip' => '10.1.2.3', 'ua' => 'Mozilla/5.0',
        ];
    }

    private function audit(array $over = []): array
    {
        return $over + [
            'kind' => 'audit', 'source_id' => 'A-'.bin2hex(random_bytes(6)), 'at' => '2026-12-08T03:00:01.250Z',
            'side' => 'tenant', 'company_id' => 5, 'actor_user_id' => 9, 'actor_company_id' => 5, 'module' => 'form',
            'action' => 'form.design.save', 'target_type' => 'form_definition', 'target_id' => '77', 'method' => 'POST',
            'route' => 'forms/designer/definitions', 'status' => 200, 'result' => 'success', 'level' => 2, 'ip' => '10.1.2.3',
            'duration_ms' => 35,
        ];
    }

    public function test_requires_token_and_service_name(): void
    {
        $this->postJson('/api/v1/internal/log/ingest', ['records' => [$this->login()]])->assertStatus(403)->assertJsonPath('code', 'LOG_FORBIDDEN');
        $this->postJson('/api/v1/internal/log/ingest', ['records' => [$this->login()]], ['X-Log-Internal-Token' => 'wrong', 'X-Service-Name' => 'gateway'])->assertStatus(403);
        $this->postJson('/api/v1/internal/log/ingest', ['records' => [$this->login()]], ['X-Log-Internal-Token' => 'test-log-internal-token'])
            ->assertStatus(422)->assertJsonPath('code', 'LOG_SERVICE_NAME_REQUIRED');
        $this->postJson('/api/v1/internal/log/ingest', ['records' => [$this->login()]], ['X-Log-Internal-Token' => 'test-log-internal-token', 'X-Service-Name' => 'Bad Name!'])
            ->assertStatus(422);
        // 网关口令进不了写入口
        $this->postJson('/api/v1/internal/log/ingest', ['records' => [$this->login()]], ['X-Log-Internal-Token' => 'test-log-gateway-token', 'X-Service-Name' => 'gateway'])->assertStatus(403);
        $this->assertSame(0, DB::table('login_logs')->count());
    }

    public function test_token_not_configured_rejects_everything(): void
    {
        config(['logcenter.internal_token' => '']);
        $this->postJson('/api/v1/internal/log/ingest', ['records' => [$this->login()]], ['X-Log-Internal-Token' => '', 'X-Service-Name' => 'gateway'])->assertStatus(403);
    }

    public function test_batch_envelope_rules(): void
    {
        $this->ingest([])->assertStatus(422)->assertJsonPath('code', 'LOG_BATCH_INVALID');
        $this->postJson('/api/v1/internal/log/ingest', ['records' => ['a' => $this->login()]], $this->internal())->assertStatus(422);
        $this->postJson('/api/v1/internal/log/ingest', ['records' => 'x'], $this->internal())->assertStatus(422);
        $many = [];
        for ($i = 0; $i < 501; $i++) {
            $many[] = ['kind' => 'event', 'source_id' => 'e'.$i, 'type' => 'x.y'];
        }
        $this->ingest($many)->assertStatus(422)->assertJsonPath('code', 'LOG_BATCH_TOO_LARGE');
        array_pop($many);
        $this->ingest($many)->assertOk()->assertJsonPath('data.accepted', 500);
    }

    public function test_four_kinds_stored_with_source_from_header_and_utc_time(): void
    {
        $res = $this->ingest([
            $this->login(['source_id' => 'L1', 'source' => 'billing']),
            $this->audit(['source_id' => 'A1', 'at' => '2026-12-08 11:00:01+08:00']),
            ['kind' => 'event', 'source_id' => 'E1', 'at' => 1765162800123, 'type' => 'ai.usage', 'company_id' => 5, 'user_id' => 9, 'ref_service' => 'ai-service', 'ref_table' => 'ai_usage_ledger', 'ref_id' => '42', 'summary' => '生成表单', 'qty' => 1200],
            ['kind' => 'security', 'source_id' => 'S1', 'type' => 'platform_route_denied', 'severity' => 'high', 'ip' => '1.2.3.4', 'user_id' => 9, 'detail' => ['path' => 'platform/customers']],
        ], 'gateway');
        $res->assertOk()->assertJsonPath('code', 'OK')->assertJsonPath('data.accepted', 4)->assertJsonPath('data.duplicates', 0)->assertJsonPath('data.rejected', []);

        $l = DB::table('login_logs')->first();
        $this->assertSame('gateway', $l->source, '记录体自报的 source 不认，按 X-Service-Name');
        $this->assertSame('2026-12-08 03:00:00.000', substr((string) $l->at, 0, 23));
        $a = DB::table('audit_logs')->first();
        $this->assertSame('2026-12-08 03:00:01.000', substr((string) $a->at, 0, 23), '+08:00 转成 UTC');
        $this->assertSame('form.design.save', $a->action);
        $this->assertSame(2, (int) $a->level);
        $e = DB::table('event_index')->first();
        $this->assertSame('2025-12-08 03:00:00.123', substr((string) $e->at, 0, 23), '毫秒时间戳');
        $this->assertSame(1200, (int) $e->qty);
        $s = DB::table('security_events')->first();
        $this->assertSame('platform_route_denied', $s->type);
        $this->assertSame(['path' => 'platform/customers'], json_decode($s->detail_json, true));
    }

    public function test_idempotent_by_source_kind_source_id(): void
    {
        $rec = $this->audit(['source_id' => 'same-1']);
        $this->ingest([$rec])->assertJsonPath('data.accepted', 1);
        // 同一来源重投（哪怕 at 不同）= 重复
        $this->ingest([$rec, $rec + ['at' => '2026-12-09T00:00:00Z']])->assertJsonPath('data.accepted', 0)->assertJsonPath('data.duplicates', 2);
        // 另一个服务同号不算重复；同来源不同 kind 也不算
        $this->ingest([$rec], 'custops')->assertJsonPath('data.accepted', 1);
        $this->ingest([['kind' => 'event', 'source_id' => 'same-1', 'type' => 'x']])->assertJsonPath('data.accepted', 1);
        $this->assertSame(2, DB::table('audit_logs')->count());
        $this->assertSame(1, DB::table('event_index')->count());
    }

    public function test_invalid_records_rejected_individually(): void
    {
        $res = $this->ingest([
            'not-an-object',
            ['kind' => 'nope', 'source_id' => 'x1'],
            ['kind' => 'audit', 'source_id' => 'bad id with space', 'module' => 'a', 'action' => 'b', 'result' => 'success'],
            ['kind' => 'audit', 'source_id' => 'x3', 'module' => 'form', 'result' => 'success'],
            ['kind' => 'audit', 'source_id' => 'x4', 'module' => 'form', 'action' => 'a', 'result' => 'maybe'],
            ['kind' => 'login', 'source_id' => 'x5', 'result' => 'success', 'event' => 'hack'],
            ['kind' => 'event', 'source_id' => 'x6', 'type' => 'a.b', 'at' => '2099-01-01T00:00:00Z'],
            ['kind' => 'event', 'source_id' => 'x7', 'type' => 'a.b', 'at' => 'yesterday-ish?'],
            ['kind' => 'security', 'source_id' => 'x8'],
            ['kind' => 'event', 'source_id' => 'ok1', 'type' => 'a.b'],
        ]);
        $res->assertOk()->assertJsonPath('data.accepted', 1);
        $reasons = array_column($res->json('data.rejected'), 'reason', 'index');
        $this->assertSame([
            0 => 'not_object', 1 => 'kind_invalid', 2 => 'source_id_invalid', 3 => 'module_action_required', 4 => 'result_invalid',
            5 => 'event_invalid', 6 => 'at_in_future', 7 => 'at_invalid', 8 => 'type_required',
        ], $reasons);
        $this->assertSame(1, DB::table('event_index')->count());
    }

    public function test_d4_no_secrets_or_full_mobiles_reach_the_database(): void
    {
        $this->ingest([
            $this->audit([
                'source_id' => 'D4-1',
                'target_name' => '客户 13812345678 的表单',
                'reason' => 'Authorization: Bearer abc.def.ghi',
                'diff' => [
                    'password' => 'hunter2', 'new_password' => 'x', 'token' => 't', 'sms_code' => '123456', 'code' => '654321',
                    'error_code' => 'KEEP_ME', 'nested' => ['api_key' => 'k', 'mobile' => '13900001111', 'note' => '电话13900001111'],
                ],
            ]),
            $this->login(['source_id' => 'D4-2', 'account_masked' => '13812345678', 'ua' => 'ua 13812345678']),
            ['kind' => 'security', 'source_id' => 'D4-3', 'type' => 'x', 'detail' => ['Cookie' => 'sid=1', 'phone' => '+8613812345678']],
            ['kind' => 'event', 'source_id' => 'D4-4', 'type' => 'sms.send', 'summary' => '发给 13812345678 验证码'],
        ])->assertJsonPath('data.accepted', 4);

        $dump = json_encode([
            DB::table('audit_logs')->get(), DB::table('login_logs')->get(), DB::table('security_events')->get(), DB::table('event_index')->get(),
        ], JSON_UNESCAPED_UNICODE);
        foreach (['hunter2', '123456', '654321', 'abc.def.ghi', 'sid=1', '13812345678', '13900001111'] as $bad) {
            $this->assertStringNotContainsString($bad, $dump, "库里不该出现 {$bad}");
        }
        $this->assertStringContainsString('KEEP_ME', $dump);
        $this->assertStringContainsString('138****5678', $dump);
        $this->assertStringContainsString('[REDACTED]', $dump);
    }

    public function test_bruteforce_by_ip_and_by_account_raises_one_event_per_window(): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $fails = [];
        for ($i = 0; $i < 4; $i++) {
            $fails[] = $this->login(['source_id' => 'bf-'.$i, 'at' => $now, 'result' => 'fail', 'fail_reason' => 'bad_credentials', 'ip' => '9.9.9.9',
                'account_hash' => str_repeat($i < 3 ? 'b' : 'c', 64), 'user_id' => null]);
        }
        $this->ingest($fails)->assertJsonPath('data.accepted', 4);
        $types = DB::table('security_events')->pluck('type')->sort()->values()->all();
        $this->assertSame(['login_bruteforce_account', 'login_bruteforce_ip'], $types);
        // 同一窗口再失败一次：不重复报
        $this->ingest([$this->login(['source_id' => 'bf-9', 'at' => $now, 'result' => 'fail', 'ip' => '9.9.9.9', 'account_hash' => str_repeat('b', 64)])]);
        $this->assertSame(2, DB::table('security_events')->count());
        $ev = DB::table('security_events')->where('type', 'login_bruteforce_account')->first();
        $this->assertSame('log-service', $ev->source);
        $this->assertSame(3, json_decode($ev->detail_json, true)['threshold']);
        // 成功登录不计
        DB::table('security_events')->delete();
        DB::table('ingest_keys')->where('source', 'log-service')->delete();
        $ok = [];
        for ($i = 0; $i < 6; $i++) {
            $ok[] = $this->login(['source_id' => 'okl-'.$i, 'at' => $now, 'ip' => '8.8.8.8', 'account_hash' => str_repeat('d', 64)]);
        }
        $this->ingest($ok);
        $this->assertSame(0, DB::table('security_events')->count());
    }

    public function test_fail_reason_defaults_and_success_has_none(): void
    {
        $this->ingest([
            $this->login(['source_id' => 'fr1', 'result' => 'fail']),
            $this->login(['source_id' => 'fr2', 'result' => 'success', 'fail_reason' => 'bad_credentials']),
        ]);
        $this->assertSame('unknown', DB::table('login_logs')->where('source_id', 'fr1')->value('fail_reason'));
        $this->assertNull(DB::table('login_logs')->where('source_id', 'fr2')->value('fail_reason'));
    }

    public function test_health_says_nothing_secret(): void
    {
        $res = $this->getJson('/health')->assertOk()->assertJsonPath('db', true)->assertJsonPath('internal_token_configured', true);
        $this->assertStringNotContainsString('test-log', (string) $res->getContent());
        $this->get('/up')->assertOk();
    }
}
