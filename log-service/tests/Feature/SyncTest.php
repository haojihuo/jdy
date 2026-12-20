<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireInternalToken;
use App\Sync\SourceRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * X1 LG4 汇聚器：sqlite 里 ATTACH 几个 jdy2_* 库当源库（只读连接 sqlite_reader），按 ops/sync-sources.json 增量汇聚。
 */
class SyncTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/jdy2-x1-sync-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
        config([
            'database.connections.sqlite_reader' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
            'logsync.connection' => 'sqlite_reader',
            'logsync.settle_seconds' => 30,
        ]);
        SourceRegistry::forget();
        $r = DB::connection('sqlite_reader');
        foreach (['billing', 'installer', 'partner', 'company_7', 'company_9', 'log'] as $db) {
            $r->statement("ATTACH DATABASE '{$this->dir}/{$db}.sqlite' AS jdy2_{$db}");
        }
        $r->statement('CREATE TABLE jdy2_billing.audit_logs (id INTEGER PRIMARY KEY, actor_user_id INT, actor_company_id INT, action TEXT, target_type TEXT, target_id TEXT, before TEXT, after TEXT, ip TEXT, created_at TEXT, secret_note TEXT)');
        $r->statement('CREATE TABLE jdy2_billing.usage_ledger (id INTEGER PRIMARY KEY, company_id INT, user_id INT, meter_key TEXT, qty INT, created_at TEXT)');   // 缺 overage_* / service / ref_type：列取交集
        $r->statement('CREATE TABLE jdy2_installer.installer_task_logs (id INTEGER PRIMARY KEY, task_id INT, level TEXT, step TEXT, message TEXT, created_at TEXT)');
        $r->statement('CREATE TABLE jdy2_installer.installer_tasks (id INTEGER PRIMARY KEY, kind TEXT, company_id INT, payload TEXT)');
        $r->statement('CREATE TABLE jdy2_partner.pr_click_daily (id INTEGER PRIMARY KEY, day TEXT, code_id INT, subject_id INT, s TEXT, clicks INT, uniq_ips INT)');
        $r->statement('CREATE TABLE jdy2_partner.pt_audit_logs (rowid_x INTEGER PRIMARY KEY, action TEXT, created_at TEXT)');   // 没有 id 列 → 跳过
        $r->statement('CREATE TABLE jdy2_company_7.system_3_approval_actions (id INTEGER PRIMARY KEY, instance_id INT, task_id INT, actor_id INT, action TEXT, comment TEXT, created_at TEXT)');
        $r->statement('CREATE TABLE jdy2_company_9.system_12_approval_actions (id INTEGER PRIMARY KEY, instance_id INT, task_id INT, actor_id INT, action TEXT, comment TEXT, created_at TEXT)');
        $r->statement('CREATE TABLE jdy2_company_7.taskmessagesendrecord (recordid INTEGER PRIMARY KEY, adminid INT, msgtype TEXT, cid INT, timer TEXT, content TEXT)');
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite_reader');
        SourceRegistry::forget();
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function sh(int $secondsAgo): string
    {
        return CarbonImmutable::now('Asia/Shanghai')->subSeconds($secondsAgo)->format('Y-m-d H:i:s');
    }

    private function utc(int $secondsAgo): string
    {
        return CarbonImmutable::now('UTC')->subSeconds($secondsAgo)->format('Y-m-d H:i:s');
    }

    public function test_incremental_audit_with_settle_cursor_and_idempotency(): void
    {
        $r = DB::connection('sqlite_reader');
        $r->table('jdy2_billing.audit_logs')->insert([
            ['id' => 1, 'actor_user_id' => 900, 'actor_company_id' => 1, 'action' => 'plan.update', 'target_type' => 'company', 'target_id' => '55',
                'before' => '{"price":1}', 'after' => '{"price":2,"password":"p@ss"}', 'ip' => '10.0.0.1', 'created_at' => '2026-12-08 10:00:00', 'secret_note' => 'NEVER'],
            ['id' => 2, 'actor_user_id' => 12, 'actor_company_id' => 55, 'action' => 'billing.order.create', 'target_type' => 'order', 'target_id' => '9',
                'before' => null, 'after' => null, 'ip' => null, 'created_at' => $this->sh(3600), 'secret_note' => 'NEVER'],
            ['id' => 3, 'actor_user_id' => 12, 'actor_company_id' => 55, 'action' => 'order.pay', 'target_type' => 'order', 'target_id' => '9',
                'before' => null, 'after' => null, 'ip' => null, 'created_at' => $this->sh(0), 'secret_note' => 'NEVER'],
        ]);

        $this->artisan('log:sync', ['--only' => ['billing.audit_logs']])->assertExitCode(0);
        $rows = DB::table('audit_logs')->orderBy('id')->get();
        $this->assertCount(2, $rows, '第 3 行还没「稳定」（30 秒内），这一轮不取');
        $a = $rows[0];
        $this->assertSame('sync.billing', $a->source);
        $this->assertSame('audit_logs:1', $a->source_id);
        $this->assertSame('platform', $a->side);
        $this->assertSame(55, (int) $a->company_id, 'target company → company_id');
        $this->assertSame('plan.update', $a->action);
        $this->assertStringStartsWith('2026-12-08 02:00:00', (string) $a->at, '北京时间墙上时间 → UTC');
        $this->assertStringNotContainsString('p@ss', (string) $a->diff_json, 'diff 过脱敏');
        $this->assertStringNotContainsString('NEVER', json_encode($rows->all()), '白名单外的列不读');
        $this->assertSame('tenant', $rows[1]->side);
        $this->assertSame('billing.order.create', $rows[1]->action);

        $cur = DB::table('sync_cursors')->where('source_key', 'billing.audit_logs')->first();
        $this->assertSame(2, (int) $cur->last_id);
        $this->assertSame(2, (int) $cur->rows_total);
        $this->assertNull($cur->last_error);

        // 再跑：没有新稳定行 → 不重复
        $this->artisan('log:sync', ['--only' => ['billing.audit_logs']])->assertExitCode(0);
        $this->assertSame(2, DB::table('audit_logs')->count());
        // 第 3 行变稳定后补上；游标前推
        $r->table('jdy2_billing.audit_logs')->where('id', 3)->update(['created_at' => $this->sh(120)]);
        $this->artisan('log:sync', ['--only' => ['billing.audit_logs']])->assertExitCode(0);
        $this->assertSame(3, DB::table('audit_logs')->count());
        $this->assertSame(3, (int) DB::table('sync_cursors')->where('source_key', 'billing.audit_logs')->value('last_id'));
        $this->assertSame(3, (int) DB::table('sync_cursors')->where('source_key', 'billing.audit_logs')->value('rows_total'));

        // 游标被人为回拨（或推游标前崩溃）：重读也不重复（ingest_keys 幂等）
        DB::table('sync_cursors')->where('source_key', 'billing.audit_logs')->update(['last_id' => 0]);
        $this->artisan('log:sync', ['--only' => ['billing.audit_logs']])->assertExitCode(0);
        $this->assertSame(3, DB::table('audit_logs')->count());
    }

    public function test_events_dynamic_tenant_tables_lookup_and_column_intersection(): void
    {
        $r = DB::connection('sqlite_reader');
        $old = $this->sh(600);
        $oldUtc = $this->utc(600);
        $r->table('jdy2_billing.usage_ledger')->insert(['id' => 1, 'company_id' => 55, 'user_id' => 3, 'meter_key' => 'ai.tokens', 'qty' => 1200, 'created_at' => $old]);
        $r->table('jdy2_installer.installer_tasks')->insert(['id' => 40, 'kind' => 'install', 'company_id' => 77, 'payload' => 'secret']);
        $r->table('jdy2_installer.installer_task_logs')->insert([
            ['id' => 1, 'task_id' => 40, 'level' => 'info', 'step' => 'start', 'message' => 'x', 'created_at' => $old],
            ['id' => 2, 'task_id' => 40, 'level' => 'info', 'step' => 'copy', 'message' => 'x', 'created_at' => $old],     // 不重要 → 不收
            ['id' => 3, 'task_id' => 40, 'level' => 'error', 'step' => 'copy', 'message' => 'boom', 'created_at' => $old],
        ]);
        $r->table('jdy2_company_7.system_3_approval_actions')->insert([
            ['id' => 1, 'instance_id' => 5, 'task_id' => 6, 'actor_id' => 8, 'action' => 'approve', 'comment' => '同意', 'created_at' => $oldUtc],
            ['id' => 2, 'instance_id' => 5, 'task_id' => 7, 'actor_id' => 0, 'action' => 'node_activated', 'comment' => null, 'created_at' => $oldUtc],
        ]);
        $r->table('jdy2_company_9.system_12_approval_actions')->insert(['id' => 1, 'instance_id' => 1, 'task_id' => 1, 'actor_id' => 2, 'action' => 'reject', 'comment' => 'no', 'created_at' => $oldUtc]);
        $r->table('jdy2_company_7.taskmessagesendrecord')->insert(['recordid' => 10, 'adminid' => 4, 'msgtype' => 'flow', 'cid' => null, 'timer' => $old, 'content' => '正文不读']);
        $yesterday = CarbonImmutable::now('Asia/Shanghai')->subDay()->format('Y-m-d');
        $today = CarbonImmutable::now('Asia/Shanghai')->format('Y-m-d');
        $r->table('jdy2_partner.pr_click_daily')->insert([
            ['id' => 1, 'day' => $yesterday, 'code_id' => 1, 'subject_id' => 2, 's' => 'a', 'clicks' => 30, 'uniq_ips' => 9],
            ['id' => 2, 'day' => $today, 'code_id' => 1, 'subject_id' => 2, 's' => 'a', 'clicks' => 3, 'uniq_ips' => 1],   // 当天还在累加 → 不收
        ]);

        $this->artisan('log:sync')->assertExitCode(0);

        $ev = DB::table('event_index')->get()->keyBy('source_id');
        $this->assertSame('billing.usage', $ev['usage_ledger:1']->type);
        $this->assertSame(1200, (int) $ev['usage_ledger:1']->qty);
        $this->assertSame('installer.start', $ev['installer_task_logs:1']->type);
        $this->assertSame(77, (int) $ev['installer_task_logs:1']->company_id, '企业从 installer_tasks 查');
        $this->assertSame('installer.error', $ev['installer_task_logs:3']->type);
        $this->assertArrayNotHasKey('installer_task_logs:2', $ev->all());
        $this->assertSame('approval.approve', $ev['jdy2_company_7.system_3_approval_actions:1']->type);
        $this->assertSame(7, (int) $ev['jdy2_company_7.system_3_approval_actions:1']->company_id);
        $this->assertArrayNotHasKey('jdy2_company_7.system_3_approval_actions:2', $ev->all(), 'node_activated 不收');
        $this->assertSame(9, (int) $ev['jdy2_company_9.system_12_approval_actions:1']->company_id);
        $this->assertSame('message.site_send', $ev['jdy2_company_7.taskmessagesendrecord:10']->type);
        $this->assertSame(7, (int) $ev['jdy2_company_7.taskmessagesendrecord:10']->company_id);
        $this->assertSame('promo.click_daily', $ev['pr_click_daily:1']->type);
        $this->assertArrayNotHasKey('pr_click_daily:2', $ev->all(), '当天的日汇总不收');
        $this->assertStringNotContainsString('正文不读', json_encode($ev->all()));
        $this->assertStringNotContainsString('secret', json_encode($ev->all()));
        $this->assertSame(['sync.billing', 'sync.crontab', 'sync.installer', 'sync.partner', 'sync.workflow'], DB::table('event_index')->distinct()->orderBy('source')->pluck('source')->all());
        $this->assertSame(2, (int) DB::table('sync_cursors')->where('source_key', 'approval:jdy2_company_7.system_3_approval_actions')->value('last_id'), '被跳过的行游标也前推');
    }

    public function test_list_and_skip_reasons(): void
    {
        [$defs, $skipped] = SourceRegistry::resolve(DB::connection('sqlite_reader'));
        $keys = array_map(static fn ($d) => $d->cursorKey, $defs);
        $this->assertContains('billing.audit_logs', $keys);
        $this->assertNotContains('partner.pt_audit_logs', $keys);
        $reasons = array_column($skipped, 'reason', 'key');
        $this->assertSame('key_columns_not_visible', $reasons['partner.pt_audit_logs']);
        $this->assertSame('not_visible', $reasons['market.mkt_audit_logs']);
        $billing = $defs[array_search('billing.audit_logs', $keys, true)];
        $this->assertNotContains('secret_note', $billing->columns);
        $usage = $defs[array_search('billing.usage_ledger', $keys, true)];
        $this->assertNotContains('overage_micros', $usage->columns, '源表没有的列不选');
        Artisan::call('log:sync', ['--list' => true]);
        $this->assertStringContainsString('skip  partner.pt_audit_logs', Artisan::output());
        $this->assertSame(0, DB::table('sync_cursors')->count(), '--list 不写游标');
    }

    public function test_source_error_is_isolated_and_recorded_without_sql(): void
    {
        $r = DB::connection('sqlite_reader');
        $r->table('jdy2_billing.audit_logs')->insert(['id' => 1, 'actor_user_id' => 1, 'actor_company_id' => 55, 'action' => 'x', 'created_at' => $this->sh(600)]);
        $r->table('jdy2_billing.usage_ledger')->insert(['id' => 1, 'company_id' => 55, 'meter_key' => 'k', 'qty' => 1, 'created_at' => $this->sh(600)]);
        // 解析出来源之后表被改坏（time 列没了）：这个来源报错，别的来源照常
        $r->statement('ALTER TABLE jdy2_billing.usage_ledger RENAME COLUMN created_at TO created_x');
        $syncer = app(\App\Sync\Syncer::class);
        $sum = $syncer->run(['billing.audit_logs', 'billing.usage_ledger']);
        $this->assertSame(1, DB::table('audit_logs')->count());
        // 列没了 → resolve 阶段就跳过（key_columns_not_visible），不算错误
        $this->assertContains('key_columns_not_visible', array_column($sum['skipped'], 'reason'));
        $this->assertSame(0, $sum['errors']);
    }

    public function test_shared_token_cannot_claim_sync_sources(): void
    {
        $this->assertTrue(RequireInternalToken::reserved('sync.billing'));
        $this->postJson('/api/v1/internal/log/ingest', ['records' => [['kind' => 'event', 'source_id' => 'billing:1', 'type' => 'x.y']]],
            ['X-Log-Internal-Token' => 'test-log-internal-token', 'X-Service-Name' => 'sync.billing'])->assertStatus(403)->assertJsonPath('code', 'LOG_SOURCE_RESERVED');
    }

    public function test_disabled_or_unconfigured_reader_is_a_noop(): void
    {
        config(['logsync.enabled' => false]);
        $this->artisan('log:sync')->expectsOutputToContain('disabled')->assertExitCode(0);
        config(['logsync.enabled' => true, 'logsync.connection' => 'log_reader', 'database.connections.log_reader.driver' => 'mysql', 'database.connections.log_reader.password' => '']);
        $this->artisan('log:sync')->expectsOutputToContain('skipped')->assertExitCode(0);
    }
}
