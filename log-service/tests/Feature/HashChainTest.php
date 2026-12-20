<?php

namespace Tests\Feature;

use App\Log\LogChain;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Y5 / F6：日志哈希链 —— 写入即上链、篡改 / 删除 / 绕过写入口 / 断链都查得出、每日锚点与归档（库外文件）、校验命令、查询接口。
 * sqlite 跑；锚点与归档目录在 sys_get_temp_dir() 下，测试完删除。
 */
class HashChainTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/jdy2-y5-chain-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
        config(['logcenter.chain.anchor_dir' => $this->dir.'/anchors', 'logcenter.chain.archive_dir' => $this->dir.'/archive']);
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && str_starts_with($this->dir, sys_get_temp_dir().'/jdy2-y5-chain-')) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    private function audit(string $id, array $over = []): array
    {
        return $over + ['kind' => 'audit', 'source_id' => $id, 'at' => '2026-12-08T03:00:01.250Z', 'side' => 'platform', 'company_id' => 5,
            'actor_user_id' => 9, 'module' => 'ops_config', 'action' => 'config.change.submit', 'result' => 'success', 'level' => 3,
            'diff' => ['key' => 'JDY2_AI_WORKERS', 'before' => '2', 'after' => '3']];
    }

    private function seedChain(): void
    {
        $this->ingest([
            $this->audit('a1'),
            ['kind' => 'login', 'source_id' => 'l1', 'event' => 'login', 'method' => 'password', 'result' => 'success', 'user_id' => 9, 'company_id' => 5],
            ['kind' => 'event', 'source_id' => 'e1', 'type' => 'billing.charge'],
            $this->audit('a2', ['action' => 'config.change.approve']),
        ])->assertOk()->assertJsonPath('data.accepted', 4);
        $this->ingest([$this->audit('a3')])->assertOk();
    }

    /** 第 n 节（从 1 数）的 seq：MySQL 上自增值不随测试事务回滚而复位，不能写死 */
    private function seqAt(int $n): int
    {
        return (int) DB::table('log_chain')->orderBy('seq')->offset($n - 1)->limit(1)->value('seq');
    }

    public function test_every_chained_row_gets_a_link_in_write_order(): void
    {
        $this->seedChain();
        $links = DB::table('log_chain')->orderBy('seq')->get();
        $this->assertCount(4, $links, '3 条审计 + 1 条登录；业务事件不上链');
        $this->assertSame(['audit_logs', 'login_logs', 'audit_logs', 'audit_logs'], $links->pluck('tbl')->all());
        $this->assertSame(LogChain::GENESIS, $links[0]->prev_hash);
        for ($i = 1; $i < 4; $i++) {
            $this->assertSame($links[$i - 1]->hash, $links[$i]->prev_hash);
        }
        // hash = sha256(prev + "\n" + canonical(库里读回的行))
        $row = (array) DB::table('audit_logs')->where('id', $links[0]->row_id)->first();
        $this->assertSame(hash('sha256', LogChain::GENESIS."\n".LogChain::canonical('audit_logs', $row)), $links[0]->hash);
        // 重投不重复上链
        $this->ingest([$this->audit('a1')])->assertJsonPath('data.duplicates', 1);
        $this->assertSame(4, DB::table('log_chain')->count());
        $r = LogChain::verify();
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame(4, $r['checked']);
    }

    public function test_security_events_raised_by_the_service_are_chained_and_handled_columns_ignored(): void
    {
        $fails = [];
        for ($i = 0; $i < 4; $i++) {
            $fails[] = ['kind' => 'login', 'source_id' => 'f'.$i, 'event' => 'login', 'method' => 'password', 'result' => 'fail', 'ip' => '10.9.9.9'];
        }
        $this->ingest($fails)->assertOk();
        $this->assertSame(1, DB::table('security_events')->count());
        $this->assertSame(1, DB::table('log_chain')->where('tbl', 'security_events')->count());
        DB::table('security_events')->update(['handled_by' => 7, 'handled_at' => '2026-12-08 05:00:00']);   // 处理状态不算篡改
        $this->assertTrue(LogChain::verify()['ok']);
        DB::table('security_events')->update(['severity' => 'low']);
        $this->assertFalse(LogChain::verify()['ok']);
    }

    public function test_tamper_delete_insert_and_relink_are_detected(): void
    {
        $this->seedChain();
        [$s3, $s4] = [$this->seqAt(3), $this->seqAt(4)];
        $id2 = (int) DB::table('log_chain')->where('seq', $s3)->value('row_id');

        DB::table('audit_logs')->where('id', $id2)->update(['result' => 'fail']);
        $r = LogChain::verify();
        $this->assertFalse($r['ok']);
        $this->assertSame(1, $r['mismatches']);
        $this->assertSame($s3, $r['first_problem_seq']);
        $this->assertSame('row_changed', $r['problems'][0]['what']);
        DB::table('audit_logs')->where('id', $id2)->update(['result' => 'success']);
        $this->assertTrue(LogChain::verify()['ok'], '改回原样即恢复');

        // 改了行又把这一节的 hash 重算 → 下一节的 prev_hash 对不上
        DB::table('audit_logs')->where('id', $id2)->update(['reason' => 'x']);
        $row = (array) DB::table('audit_logs')->where('id', $id2)->first();
        $prev = (string) DB::table('log_chain')->where('seq', $s3)->value('prev_hash');
        DB::table('log_chain')->where('seq', $s3)->update(['hash' => LogChain::hash($prev, 'audit_logs', $row)]);
        $r = LogChain::verify();
        $this->assertSame(0, $r['mismatches']);
        $this->assertSame(1, $r['broken_links']);
        $this->assertSame($s4, $r['first_problem_seq']);
    }

    public function test_deleted_rows_and_rows_inserted_around_the_writer(): void
    {
        $this->seedChain();
        $s1 = $this->seqAt(1);
        $id1 = (int) DB::table('log_chain')->where('seq', $s1)->value('row_id');
        DB::table('audit_logs')->where('id', $id1)->delete();
        $r = LogChain::verify();
        $this->assertSame(1, $r['missing']);
        $this->assertFalse($r['ok']);
        // 早于保留期的行被删 = pruned，不算问题
        DB::table('log_chain')->where('seq', $s1)->update(['row_at' => '2020-01-01 00:00:00.000']);
        $r = LogChain::verify();
        $this->assertSame([0, 1], [$r['missing'], $r['pruned']]);
        $this->assertTrue($r['ok']);
        // 绕过写入口直接插库
        DB::table('audit_logs')->insert(['at' => '2026-12-08 04:00:00.000', 'source' => 'x', 'source_id' => 'sneak', 'side' => 'platform', 'module' => 'm',
            'action' => 'a', 'result' => 'success', 'level' => 1, 'created_at' => CarbonImmutable::now('UTC')->addSecond()->format('Y-m-d H:i:s')]);
        $r = LogChain::verify();
        $this->assertSame(1, $r['unchained']);
        $this->assertFalse($r['ok']);
    }

    public function test_daily_anchor_and_archive_are_written_once_and_checked(): void
    {
        $this->seedChain();
        // 把链节挪到「昨天」（UTC），模拟前一天的数据
        $y = CarbonImmutable::now('UTC')->subDay()->startOfDay()->addHours(3);
        DB::table('log_chain')->update(['created_at' => $y->format('Y-m-d H:i:s')]);
        $day = $y->format('Y-m-d');

        $this->artisan('log:chain', ['action' => 'anchor'])->assertExitCode(0);
        $af = $this->dir.'/anchors/'.$y->format('Y').'/anchor-'.$day.'.json';
        $zf = $this->dir.'/archive/'.$y->format('Y').'/chain-'.$day.'.ndjson.gz';
        $this->assertFileExists($af);
        $this->assertFileExists($zf);
        $a = json_decode((string) file_get_contents($af), true);
        $head = LogChain::head();
        $this->assertSame([$day, $this->seqAt(4), $head['hash'], 4], [$a['day'], $a['last_seq'], $a['last_hash'], $a['entries_day']]);
        $lines = array_values(array_filter(explode("\n", (string) gzdecode((string) file_get_contents($zf)))));
        $this->assertCount(4, $lines);
        $this->assertStringNotContainsString('config.change', implode('', $lines), '归档只有链节，没有正文');
        $this->assertSame(1, count(file($this->dir.'/anchors/anchors.log')));

        // 幂等：再跑一次不重写
        $this->artisan('log:chain', ['action' => 'anchor'])->assertExitCode(0);
        $this->assertSame(1, count(file($this->dir.'/anchors/anchors.log')));
        $this->assertTrue(LogChain::verify()['ok']);
        $this->assertSame(1, LogChain::verify()['anchors_checked']);

        // 链尾被整段重算（改正文 + 重算本节 hash）也逃不过锚点
        $last = DB::table('log_chain')->where('seq', $this->seqAt(4))->first();
        DB::table('audit_logs')->where('id', $last->row_id)->update(['reason' => 'forged']);
        $row = (array) DB::table('audit_logs')->where('id', $last->row_id)->first();
        DB::table('log_chain')->where('seq', $last->seq)->update(['hash' => LogChain::hash($last->prev_hash, 'audit_logs', $row)]);
        $r = LogChain::verify();
        $this->assertSame([0, 0, 1], [$r['broken_links'], $r['mismatches'], $r['anchor_mismatches']]);
        $this->assertFalse($r['ok']);
        // 已有锚点与现在的链对不上 → 不覆盖，报 conflict
        $this->artisan('log:chain', ['action' => 'anchor'])->assertExitCode(1);
        $this->assertSame($a['last_hash'], json_decode((string) file_get_contents($af), true)['last_hash']);
    }

    public function test_anchor_files_are_chained_to_each_other(): void
    {
        $this->seedChain();
        $d1 = CarbonImmutable::now('UTC')->subDays(2)->startOfDay();
        $d2 = $d1->addDay();
        $s2 = $this->seqAt(2);
        DB::table('log_chain')->where('seq', '<=', $s2)->update(['created_at' => $d1->addHour()->format('Y-m-d H:i:s')]);
        DB::table('log_chain')->where('seq', '>', $s2)->update(['created_at' => $d2->addHour()->format('Y-m-d H:i:s')]);
        $this->artisan('log:chain', ['action' => 'anchor', '--day' => $d1->format('Y-m-d')])->assertExitCode(0);
        $this->artisan('log:chain', ['action' => 'anchor', '--day' => $d2->format('Y-m-d')])->assertExitCode(0);
        $f1 = $this->dir.'/anchors/'.$d1->format('Y').'/anchor-'.$d1->format('Y-m-d').'.json';
        $f2 = $this->dir.'/anchors/'.$d2->format('Y').'/anchor-'.$d2->format('Y-m-d').'.json';
        $a2 = json_decode((string) file_get_contents($f2), true);
        $this->assertSame(hash('sha256', (string) file_get_contents($f1)), $a2['prev_sha256']);
        $this->assertSame($s2, json_decode((string) file_get_contents($f1), true)['last_seq']);
        $this->assertSame(2, LogChain::verify()['anchors_checked']);
        $this->assertTrue(LogChain::verify()['ok']);
        // 改旧锚点 → 后一个锚点的 prev_sha256 对不上
        @chmod($f1, 0640);
        file_put_contents($f1, str_replace('"entries_day": 2', '"entries_day": 3', (string) file_get_contents($f1)));
        $r = LogChain::verify();
        $this->assertFalse($r['ok']);
        $this->assertSame('anchor_sequence_broken', $r['problems'][0]['what']);
        // 今天还没过完不能锚
        $this->artisan('log:chain', ['action' => 'anchor', '--day' => CarbonImmutable::now('UTC')->format('Y-m-d')])->assertExitCode(1);
        $this->artisan('log:chain', ['action' => 'anchor', '--day' => '2026-13-40'])->assertExitCode(1);
    }

    public function test_verify_command_records_and_incremental_continues(): void
    {
        $this->seedChain();
        $this->artisan('log:chain', ['action' => 'verify'])->assertExitCode(0);
        $c = DB::table('log_chain_checks')->first();
        $this->assertSame(['full', 1, $this->seqAt(4), 4], [$c->mode, (int) $c->ok, (int) $c->to_seq, (int) $c->checked]);
        $this->ingest([$this->audit('a9')])->assertOk();
        $this->artisan('log:chain', ['action' => 'verify', '--incremental' => true])->assertExitCode(0);
        $c = DB::table('log_chain_checks')->orderByDesc('id')->first();
        $this->assertSame(['incremental', $this->seqAt(4), $this->seqAt(5), 2], [$c->mode, (int) $c->from_seq, (int) $c->to_seq, (int) $c->checked]);
        DB::table('log_chain')->where('seq', $this->seqAt(5))->update(['prev_hash' => str_repeat('f', 64)]);
        $this->artisan('log:chain', ['action' => 'verify', '--incremental' => true])->assertExitCode(1);
        $this->assertSame(0, (int) DB::table('log_chain_checks')->orderByDesc('id')->value('ok'));
        $this->artisan('log:chain', ['action' => 'status'])->assertExitCode(0);
    }

    public function test_admin_chain_endpoint_is_read_only_and_audited(): void
    {
        $this->seedChain();
        $this->artisan('log:chain', ['action' => 'verify'])->assertExitCode(0);
        $this->getJson('/api/v1/log/admin/chain')->assertStatus(403);
        $this->getJson('/api/v1/log/admin/chain', $this->admin(900, false))->assertStatus(403);
        $r = $this->getJson('/api/v1/log/admin/chain', $this->admin())->assertOk()
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.head.seq', $this->seqAt(4))->assertJsonPath('data.head.entries', 4)
            ->assertJsonPath('data.checks.0.ok', true)->assertJsonPath('data.anchors.count', 0);
        $this->assertStringNotContainsString('config.change', $r->getContent());
        $this->assertSame(1, DB::table('log_access_audit')->where('endpoint', 'chain')->count());
        $this->postJson('/api/v1/log/admin/chain', [], $this->admin())->assertStatus(405);
    }

    public function test_chain_can_be_switched_off(): void
    {
        config(['logcenter.chain.enabled' => false]);
        $this->ingest([$this->audit('z1')])->assertOk();
        $this->assertSame(0, DB::table('log_chain')->count());
        $this->assertSame(1, DB::table('audit_logs')->count());
    }
}
