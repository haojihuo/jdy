<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeSources;
use Tests\TestCase;

/**
 * 审计（契约 D2；X3 起按契约 23 E1 走 jdy-log-client）：
 *   业务请求写本地 cs_audit_outbox（「平台操作记录」页签）并交给 jdy-log-client（jdy_log_outbox，source_id = 本地行号）；
 *   jdy-log:flush 以 X-Service-Name: custops 投 log-service；交不出去的由 custops:audit-flush 补交；任何失败都不阻塞业务。
 */
class AuditFlushTest extends TestCase
{
    private function makeAudit(): void
    {
        FakeSources::standard()->install();
        $this->artisan('custops:snapshot')->assertSuccessful();
        $this->getJson('/api/v1/platform/customer-center/customers/12/overview', $this->gw())->assertOk();
        $this->getJson('/api/v1/platform/customer-center/customers?keyword=13812345678', $this->gw())->assertOk();
    }

    /** @return list<array<string, mixed>> jdy_log_outbox 里的记录（payload） */
    private function clientRecords(): array
    {
        return DB::table('jdy_log_outbox')->orderBy('id')->get()->map(fn ($r) => json_decode($r->payload, true) + ['_source_id' => $r->source_id])->all();
    }

    public function test_audit_is_handed_to_log_client_with_w1_fields(): void
    {
        $this->makeAudit();
        $local = DB::table('cs_audit_outbox')->orderBy('id')->get();
        $this->assertCount(2, $local);
        $this->assertSame(0, DB::table('cs_audit_outbox')->whereNull('sent_at')->count(), '交给 jdy-log-client 后本地行标为已交');
        $recs = $this->clientRecords();
        $this->assertCount(2, $recs);
        $this->assertSame((string) $local[0]->id, $recs[0]['_source_id'], 'source_id = 本地行号（与第一波直投时一致，幂等）');
        $this->assertSame('audit', $recs[0]['kind']);
        $this->assertArrayNotHasKey('source', $recs[0], 'source 由 X-Service-Name 决定，记录里不自报');
        $this->assertSame('platform', $recs[0]['side']);
        $this->assertSame('customer-center', $recs[0]['module']);
        $this->assertSame('customer.detail.view', $recs[0]['action']);
        $this->assertSame(12, $recs[0]['company_id']);
        $this->assertSame(900, $recs[0]['actor_user_id']);
        $this->assertSame(1, $recs[0]['level'], 'L0 → W1 level 1');
        $this->assertSame('req-test-0001', $recs[0]['request_id']);
        $this->assertStringEndsWith('Z', $recs[0]['at']);
        $this->assertSame('customer.list.view', $recs[1]['action']);
        // 关键词按摘要记了，但手机号不能以完整形式出现在交给日志客户端的内容里
        $this->assertStringNotContainsString('13812345678', json_encode($recs));
        $this->assertStringNotContainsString('13812345678', json_encode(DB::table('cs_audit_outbox')->pluck('detail')->all()));
    }

    public function test_log_client_flush_posts_as_custops(): void
    {
        $this->makeAudit();
        $sent = [];
        Http::fake(['log.test/*' => function ($req) use (&$sent) {
            $sent[] = $req;

            return Http::response(['code' => 'OK', 'data' => ['accepted' => 2, 'rejected' => []]], 200);
        }]);
        $this->artisan('jdy-log:flush')->assertSuccessful();
        $this->assertCount(1, $sent);
        $this->assertSame('http://log.test/api/v1/internal/log/ingest', $sent[0]->url());
        $this->assertSame(['tok-log'], $sent[0]->header('X-Log-Internal-Token'));
        $this->assertSame(['custops'], $sent[0]->header('X-Service-Name'));
        $this->assertCount(2, $sent[0]->data()['records']);
        $this->assertSame(0, DB::table('jdy_log_outbox')->count(), '投递成功的行从客户端 outbox 删掉');
        $this->assertSame(2, DB::table('cs_audit_outbox')->count(), '本地行保留给「平台操作记录」页签');
    }

    public function test_log_center_disabled_keeps_local_rows_and_audit_flush_hands_off_later(): void
    {
        config(['jdy_log.enabled' => false]);
        $this->makeAudit();
        $this->assertSame(2, DB::table('cs_audit_outbox')->whereNull('sent_at')->count());
        $this->assertSame(0, DB::table('jdy_log_outbox')->count());
        $this->artisan('custops:audit-flush')->expectsOutputToContain('日志中心已关闭')->assertSuccessful();
        $this->assertSame(2, DB::table('cs_audit_outbox')->whereNull('sent_at')->count());

        config(['jdy_log.enabled' => true]);
        $this->artisan('custops:audit-flush')->expectsOutputToContain('sent=2')->assertSuccessful();
        $this->assertSame(0, DB::table('cs_audit_outbox')->whereNull('sent_at')->count());
        $this->assertSame(2, DB::table('jdy_log_outbox')->count());
        // 再交一次也不会重复（source_id 唯一）
        DB::table('cs_audit_outbox')->update(['sent_at' => null]);
        $this->artisan('custops:audit-flush')->assertSuccessful();
        $this->assertSame(2, DB::table('jdy_log_outbox')->count());
    }

    public function test_audit_failure_does_not_block_request(): void
    {
        FakeSources::standard()->install();
        $this->artisan('custops:snapshot')->assertSuccessful();
        \Illuminate\Support\Facades\Schema::drop('cs_audit_outbox');
        \Illuminate\Support\Facades\Schema::drop('jdy_log_outbox');
        $this->getJson('/api/v1/platform/customer-center/customers', $this->gw())->assertOk();
    }
}
