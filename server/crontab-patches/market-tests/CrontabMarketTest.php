<?php
/**
 * jdy2-market: MG：crontab 侧 configs/jdy2_market.php、jdy2_market_codec.php 的测试。
 * 不连真库：企业库（每家一个）和平台库 timingtask 都用 sqlite 内存库，cron 刷新换成计数器（$GLOBALS 注入）。
 * 跑法：vendor/bin/phpunit server/crontab-patches/market-tests/CrontabMarketTest.php（任一带 phpunit 的 vendor 都行）。
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/market-files/configs/jdy2_market.php';

class CrontabMarketTest extends TestCase
{
    private string $dir;

    /** @var array<int, PDO> */
    private array $companies = [];

    private PDO $platform;

    private int $refreshes = 0;

    private ?array $billingDenial = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/jdy2-market-' . uniqid();
        $GLOBALS['jdy2_market_config_override'] = ['token' => 'mk', 'runtime_dir' => $this->dir];
        $this->companies = [1 => $this->companyDb(), 2 => $this->companyDb()];
        $this->platform = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->platform->exec("CREATE TABLE timingtask (t_id INTEGER PRIMARY KEY AUTOINCREMENT, t_adminid TEXT, t_tasktype TEXT, t_cid TEXT, t_title TEXT,
            t_serverip TEXT, t_platformid TEXT, t_platform TEXT, t_task TEXT, t_taskid TEXT, t_jobid TEXT, t_tasktitle TEXT, t_type TEXT,
            t_month TEXT, t_day TEXT, t_hour TEXT, t_minute TEXT, t_week TEXT, t_status TEXT)");
        $this->refreshes = 0;
        $this->billingDenial = null;
        $GLOBALS['jdy2_market_store'] = [
            'company_pdo' => function ($cid) {
                if (!isset($this->companies[$cid])) {
                    throw new RuntimeException('company_db_not_found');
                }
                return $this->companies[$cid];
            },
            'platform_pdo' => fn () => $this->platform,
            'refresh_cron' => function () {
                $this->refreshes++;
                return true;
            },
            'server_ip' => fn () => '10.0.0.1',
            'crontab_root' => fn () => '/opt/jdy2/crontab',
            'billing' => fn ($cid, $current, $qty, $uid) => $this->billingDenial,
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['jdy2_market_config_override'], $GLOBALS['jdy2_market_store']);
        if (is_dir($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    private function companyDb(bool $withSendtype = false): PDO
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $cols = '';
        foreach (array_merge(jdy2_market_fields(), ['sendmanopenids', 'readend', 'confirmendids', 'status', 'sendtime', 'isdel'], $withSendtype ? ['sendtype'] : []) as $c) {
            $cols .= ", `$c` TEXT";
        }
        $pdo->exec("CREATE TABLE taskmessage (id INTEGER PRIMARY KEY AUTOINCREMENT$cols)");
        $pdo->exec('CREATE TABLE taskmessagejob (job_id INTEGER PRIMARY KEY AUTOINCREMENT, taskmessage_id TEXT, fire_at TEXT, status TEXT)');
        return $pdo;
    }

    private function call(string $action, array $body = [], int $cid = 1, array $headers = [], string $method = 'POST', array $query = []): array
    {
        $server = ['REQUEST_METHOD' => $method];
        foreach ($headers + ['X-Market-Internal-Token' => 'mk', 'X-Company-Id' => (string)$cid, 'X-User-Id' => '7'] as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }
        return jdy2_market_handle($server, json_encode($body), $query + ['action' => $action]);
    }

    private function task(int $cid, array $over = []): int
    {
        $row = $over + ['title' => '整改到期提醒', 'types' => 'auto', 'sendmantype' => 'specifial', 'sendman' => 'specified_users',
            'sendmanids' => '11,12', 'sendmanopenids' => 'oA,oB', 'systemid' => '4', 'projectid' => '185', 'content' => '请处理 {{h_no}}',
            'sendmonth' => '*', 'sendday' => '*', 'sendhour' => '9', 'sendminute' => '0', 'sendweek' => '*', 'status' => '停用', 'isdel' => '0',
            'readend' => '11', 'confirmendids' => '11', 'sendmandeptid' => '', 'filter_rules' => ''];
        $names = array_keys($row);
        $this->companies[$cid]->prepare('INSERT INTO taskmessage (' . implode(',', array_map(fn ($c) => "`$c`", $names)) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')')
            ->execute(array_values($row));
        return (int)$this->companies[$cid]->lastInsertId();
    }

    private function timing(int $cid, int $taskId, string $status, string $type = 'auto', string $job = ''): int
    {
        $this->platform->prepare("INSERT INTO timingtask (t_cid, t_taskid, t_platform, t_tasktype, t_status, t_jobid) VALUES (?, ?, 'crontab', ?, ?, ?)")
            ->execute([(string)$cid, (string)$taskId, $type, $status, $job]);
        return (int)$this->platform->lastInsertId();
    }

    private function statusOf(int $cid, int $id): string
    {
        $st = $this->companies[$cid]->prepare('SELECT status FROM taskmessage WHERE id = ?');
        $st->execute([$id]);
        return (string)$st->fetchColumn();
    }

    private function tstatus(int $tid): string
    {
        $st = $this->platform->prepare('SELECT t_status FROM timingtask WHERE t_id = ?');
        $st->execute([$tid]);
        return (string)$st->fetchColumn();
    }

    public function test_tokens_company_header_and_proxy(): void
    {
        $this->assertSame(403, $this->call('suspend', ['ids' => [1]], 1, ['X-Market-Internal-Token' => ''])[0]);
        $r = $this->call('suspend', ['ids' => [1]], 1, ['X-Market-Internal-Token' => 'bad']);
        $this->assertSame([403, 'FORBIDDEN'], [$r[0], $r[1]['code']]);
        $GLOBALS['jdy2_market_config_override'] = ['token' => '', 'runtime_dir' => $this->dir];
        $r = $this->call('suspend', ['ids' => [1]], 1, ['X-Market-Internal-Token' => '']);
        $this->assertSame([403, 'MARKET_TOKEN_NOT_CONFIGURED'], [$r[0], $r[1]['code']]);
        $GLOBALS['jdy2_market_config_override'] = ['token' => 'mk', 'runtime_dir' => $this->dir];
        $r = $this->call('suspend', ['ids' => [1]], 0);
        $this->assertSame([422, 'VALIDATION_FAILED'], [$r[0], $r[1]['code']]);
        $this->assertSame(422, $this->call('suspend', ['ids' => [1]], 1, ['X-Company-Id' => '1abc'])[0]);
        foreach (['X-Forwarded-Prefix' => '/crontab', 'X-Forwarded-For' => '1.2.3.4', 'X-Real-Ip' => '1.2.3.4', 'X-Forwarded-Host' => 'a.example', 'Forwarded' => 'for=1.2.3.4'] as $h => $v) {
            $this->assertSame(404, $this->call('suspend', ['ids' => [1]], 1, [$h => $v])[0], $h);
        }
        $this->assertSame(404, $this->call('nope')[0]);
        $this->assertSame(405, $this->call('export', [], 1, [], 'POST')[0]);
        // 企业库不存在
        $this->assertSame(409, $this->call('suspend', ['ids' => [1]], 99)[0]);
    }

    public function test_ping(): void
    {
        $r = $this->call('', [], 0, [], 'GET', ['ping' => '1']);
        $this->assertSame(200, $r[0]);
        $this->assertTrue($r[1]['data']['ping']);
        $this->assertSame(403, $this->call('', [], 0, ['X-Market-Internal-Token' => 'x'], 'GET', ['ping' => '1'])[0]);
    }

    public function test_export_replaces_members_departments_and_drops_runtime_state(): void
    {
        $a = $this->task(1, ['filter_rules' => json_encode(['systemId' => 4, 'columnId' => 185, 'conditions' => [
            ['fieldKey' => 'owner', 'operator' => 'in', 'value' => '11,99', 'memberRefs' => [['id' => '11', 'name' => '张三'], ['id' => '99', 'name' => '李四']]],
        ]], JSON_UNESCAPED_UNICODE)]);
        $b = $this->task(1, ['sendmantype' => 'organization', 'sendman' => 'org_tree', 'sendmandeptid' => '31,32', 'sendmanids' => '11,12,13']);
        $other = $this->task(2);
        [$s, $out] = $this->call('export', [], 1, [], 'GET', ['ids' => "$a,$b,$other,404"]);
        $this->assertSame(200, $s);
        $tasks = $out['data']['tasks'];
        $this->assertCount(2, $tasks);   // 企业 2 那条在企业 1 的库里查不到；同号的企业 1 任务另算
        $this->assertSame(['format' => 'plain', 'members' => ['role:msg_m1', 'role:msg_m2'], 'departments' => [], 'fields' => []], $tasks[0]['fields']['sendmanids']);
        $cond = $tasks[0]['fields']['filter_rules']['conditions'][0];
        $this->assertSame('role:msg_m1,role:msg_m3', $cond['value']);
        $this->assertSame([['id' => 'role:msg_m1', 'name' => 'role:msg_m1'], ['id' => 'role:msg_m3', 'name' => 'role:msg_m3']], $cond['memberRefs']);
        // 组织范围：sendmanids 是发送时的快照，不导出；部门换占位
        $this->assertSame([], $tasks[1]['fields']['sendmanids']['members']);
        $this->assertSame(['dept:msg_d1', 'dept:msg_d2'], $tasks[1]['fields']['sendmandeptid']);
        $json = json_encode($out, JSON_UNESCAPED_UNICODE);
        foreach (['张三', '李四', 'oA', 'readend', 'sendmanopenids', 'confirmendids', '"11"'] as $leak) {
            $this->assertStringNotContainsString($leak, $json, $leak);
        }
        $refs = array_column($out['data']['placeholders'], 'kind', 'ref');
        $this->assertSame('member', $refs['role:msg_m1']);
        $this->assertSame('department', $refs['dept:msg_d1']);
        // 按系统导出
        $this->assertCount(2, $this->call('export', [], 1, [], 'GET', ['system_id' => '4'])[1]['data']['tasks']);
        $this->assertSame(422, $this->call('export', [], 1, [], 'GET')[0]);
    }

    public function test_sendtype_meta_codec_roundtrip(): void
    {
        $meta = ['version' => 1, 'systemId' => 4, 'columnId' => 185, 'operator' => '王五', 'createdAt' => '2026-12-01 10:00:00',
            'receiveScope' => ['specifiedUsers' => true, 'recipientMembers' => [['id' => '11', 'name' => '张三']], 'recipientDepartments' => [['id' => '31', 'name' => '安全部']], 'formMemberFields' => []],
            'filterConditions' => [['fieldKey' => 'owner', 'value' => '11', 'memberRefs' => [['id' => '11', 'name' => '张三']], 'departmentRefs' => []]]];
        $raw = '安全系统 / 隐患::__meta=' . rawurlencode(json_encode($meta, JSON_UNESCAPED_UNICODE));
        $d = jdy2_market_sendtype_decode($raw);
        $this->assertSame('安全系统 / 隐患', $d['label']);
        $book = jdy2_market_book_new();
        $out = jdy2_market_meta_export($d['meta'], $book, 5);
        $this->assertArrayNotHasKey('operator', $out);
        $this->assertArrayNotHasKey('createdAt', $out);
        $this->assertSame('role:msg_m1', $out['receiveScope']['recipientMembers'][0]['id']);
        $this->assertSame('dept:msg_d1', $out['receiveScope']['recipientDepartments'][0]['id']);
        $this->assertSame('role:msg_m1', $out['filterConditions'][0]['value']);
        $this->assertStringNotContainsString('张三', json_encode($out, JSON_UNESCAPED_UNICODE));

        $missing = [];
        $back = jdy2_market_meta_import($out, ['role:msg_m1' => ['id' => '501', 'name' => '新人'], 'dept:msg_d1' => '61'], $missing, 0);
        $this->assertSame([], $missing);
        $this->assertSame(['id' => '501', 'name' => '新人'], $back['receiveScope']['recipientMembers'][0]);
        $this->assertSame('61', $back['receiveScope']['recipientDepartments'][0]['id']);
        $this->assertSame('501', $back['filterConditions'][0]['value']);
        $enc = jdy2_market_sendtype_encode('安全系统 / 隐患', $back);
        $this->assertSame($back, jdy2_market_sendtype_decode($enc)['meta']);
        // 缺绑定
        $missing = [];
        jdy2_market_meta_import($out, [], $missing);
        $this->assertContains('role:msg_m1', $missing);
        // sendmanids 编解码
        $this->assertSame(['format' => 'structured', 'members' => ['1', '2'], 'departments' => ['3'], 'fields' => ['rectifier']], jdy2_market_sendmanids_decode('m:1,2;d:3;f:rectifier', false));
        $this->assertSame('m:1,2;d:3;f:rectifier', jdy2_market_sendmanids_encode(jdy2_market_sendmanids_decode('m:1,2;d:3;f:rectifier', false)));
        $this->assertSame([], jdy2_market_sendmanids_decode('1,2', false)['members']);
    }

    public function test_sendtype_column_exported_and_written_back_when_present(): void
    {
        $this->companies[1] = $this->companyDb(true);
        $meta = ['version' => 1, 'receiveScope' => ['recipientMembers' => [['id' => '11', 'name' => '张三']]], 'operator' => '王五'];
        $id = $this->task(1, ['sendtype' => '系统 / 表单::__meta=' . rawurlencode(json_encode($meta, JSON_UNESCAPED_UNICODE))]);
        $t = $this->call('export', [], 1, [], 'GET', ['ids' => (string)$id])[1]['data']['tasks'][0];
        $this->assertSame('系统 / 表单', $t['sendtype']['label']);
        $this->assertSame('role:msg_m1', $t['sendtype']['meta']['receiveScope']['recipientMembers'][0]['id']);
        [$s, $o] = $this->call('import', ['items' => [['key' => 'msg:a'] + $t], 'bindings' => ['role:msg_m1' => '77', 'role:msg_m2' => '78']]);
        $this->assertSame(201, $s);
        $this->assertTrue($o['data']['sendtype_stored']);
        $st = $this->companies[1]->query('SELECT sendtype, sendmanids FROM taskmessage WHERE id = ' . $o['data']['map']['msg:a'])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('77', jdy2_market_sendtype_decode($st['sendtype'])['meta']['receiveScope']['recipientMembers'][0]['id']);
        $this->assertSame('77,78', $st['sendmanids']);
    }

    public function test_import_is_disabled_idempotent_bound_and_company_scoped(): void
    {
        $src = $this->task(1, ['status' => '启用']);
        $t = $this->call('export', [], 1, [], 'GET', ['ids' => (string)$src])[1]['data']['tasks'][0];
        $item = ['key' => 'msg:a', 'fields' => $t['fields']];

        $r = $this->call('import', ['items' => [$item], 'idempotency_key' => 'ins-1'], 2);
        $this->assertSame(422, $r[0]);
        $this->assertSame(['role:msg_m1', 'role:msg_m2'], $r[1]['data']['missing_bindings']);
        // 包里出现真实成员号：拒绝
        $bad = $item;
        $bad['fields']['sendmanids'] = '11,12';
        $this->assertSame(422, $this->call('import', ['items' => [$bad]], 2)[0]);
        $bad = $item;
        $bad['fields']['sendmanids']['members'] = ['11'];
        $this->assertSame(422, $this->call('import', ['items' => [$bad], 'bindings' => ['role:msg_m2' => '1']], 2)[0]);

        $body = ['items' => [$item], 'bindings' => ['role:msg_m1' => '501', 'role:msg_m2' => '502'], 'idempotency_key' => 'ins-1'];
        [$s, $o] = $this->call('import', $body, 2);
        $this->assertSame(201, $s);
        $newId = $o['data']['map']['msg:a'];
        $row = $this->companies[2]->query("SELECT * FROM taskmessage WHERE id = $newId")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('停用', $row['status']);
        $this->assertSame('501,502', $row['sendmanids']);
        $this->assertSame('', $row['sendmanopenids']);
        $this->assertSame('0', $row['readend']);
        $this->assertSame(1, (int)$this->companies[2]->query('SELECT COUNT(*) FROM taskmessage')->fetchColumn());
        // 同一个键再来：同一个 map，不多建
        [$s2, $o2] = $this->call('import', $body, 2);
        $this->assertSame([200, $o['data']['map'], true], [$s2, $o2['data']['map'], $o2['data']['duplicate']]);
        $this->assertSame(1, (int)$this->companies[2]->query('SELECT COUNT(*) FROM taskmessage')->fetchColumn());
        // 别的企业用同一个键：各算各的
        $this->assertSame(201, $this->call('import', $body, 1)[0]);
        $this->assertSame(2, (int)$this->companies[1]->query('SELECT COUNT(*) FROM taskmessage')->fetchColumn());
        // 校验
        $bad = $item;
        $bad['fields']['types'] = 'evil';
        $bad['fields']['sendurl'] = 'javascript:alert(1)';
        $r = $this->call('import', ['items' => [$bad], 'bindings' => $body['bindings']], 2);
        $this->assertSame(422, $r[0]);
        $this->assertArrayHasKey('items.0.fields.sendurl', $r[1]['data']['errors']);
    }

    public function test_import_billing_denial_passes_through(): void
    {
        $this->billingDenial = ['status' => 402, 'body' => ['code' => 'QUOTA_EXCEEDED', 'message' => '任务数到上限', 'data' => ['meter' => 'crontab_tasks']]];
        $item = ['key' => 'k', 'fields' => ['title' => 't', 'types' => 'auto']];
        $r = $this->call('import', ['items' => [$item]]);
        $this->assertSame([402, 'QUOTA_EXCEEDED'], [$r[0], $r[1]['code']]);
        $this->assertSame(0, (int)$this->companies[1]->query('SELECT COUNT(*) FROM taskmessage')->fetchColumn());
    }

    public function test_enable_creates_timingtask_like_upstream(): void
    {
        $id = $this->task(1);
        [$s, $o] = $this->call('enable', ['ids' => [$id, 999]]);
        $this->assertSame(200, $s);
        $this->assertSame([$id], $o['data']['enabled']);
        $this->assertSame([999], $o['data']['missing']);
        $this->assertSame('启用', $this->statusOf(1, $id));
        $t = $this->platform->query("SELECT * FROM timingtask WHERE t_taskid = '$id'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['auto', '1', '9', '0', '启用', '/opt/jdy2/crontab/sendcompanymessage.php', '10.0.0.1', '7'],
            [$t['t_tasktype'], $t['t_cid'], $t['t_hour'], $t['t_minute'], $t['t_status'], $t['t_task'], $t['t_serverip'], $t['t_adminid']]);
        $this->assertSame(1, $this->refreshes);
        // 再启用一次不多建行
        $this->call('enable', ['ids' => [$id]]);
        $this->assertSame(1, (int)$this->platform->query('SELECT COUNT(*) FROM timingtask')->fetchColumn());
    }

    public function test_suspend_resume_restores_exactly(): void
    {
        $on = $this->task(1, ['status' => '启用']);
        $tOn = $this->timing(1, $on, '启用');
        $tOld = $this->timing(1, $on, '停用', 'form');   // 当时就停着的行：还原后也不能被打开
        $off = $this->task(1, ['status' => '停用']);
        $tOff = $this->timing(1, $off, '停用');
        $form = $this->task(1, ['status' => '启用', 'types' => 'form']);
        $this->companies[1]->exec("INSERT INTO taskmessagejob (job_id, taskmessage_id, fire_at, status) VALUES (1, '$form', '2099-01-01 00:00:00', 'pending'), (2, '$form', '2020-01-01 00:00:00', 'sent'), (3, '$form', '2099-02-01 00:00:00', 'pending')");
        $tJob1 = $this->timing(1, $form, '启用', 'form', '1');
        $tJob2 = $this->timing(1, $form, '停用', 'form', '2');

        [$s, $o] = $this->call('suspend', ['ids' => [$on, $off, $form, 404]]);
        $this->assertSame(200, $s);
        $prev = array_column($o['data']['suspended'], 'prev_state', 'id');
        $this->assertSame(['status' => '启用', 'timingtask_ids' => [$tOn], 'after_t_id' => $tOld], $prev[$on]);
        $this->assertSame(['status' => '停用'], $prev[$off]);
        $this->assertSame([404], $o['data']['missing']);
        $this->assertSame('停用', $this->statusOf(1, $on));
        $this->assertSame('停用', $this->tstatus($tOn));
        $this->assertSame('停用', $this->tstatus($tJob1));
        // 停用期间 forms 回调又排了一个作业（排成停用）
        $tJob3 = $this->timing(1, $form, '停用', 'form', '3');
        // 重复停用：回第一次的原状态
        $again = $this->call('suspend', ['ids' => [$on]])[1]['data']['suspended'][0]['prev_state'];
        $this->assertSame($prev[$on], $again);

        $items = array_map(fn ($id) => ['id' => $id, 'prev_state' => $prev[$id]], [$on, $off, $form]);
        [$s, $o] = $this->call('resume', ['items' => $items]);
        $this->assertSame(200, $s);
        $this->assertSame([$on, $form], $o['data']['resumed']);
        $this->assertSame('启用', $this->statusOf(1, $on));
        $this->assertSame('启用', $this->tstatus($tOn));
        $this->assertSame('停用', $this->tstatus($tOld));
        $this->assertSame('停用', $this->statusOf(1, $off));   // 原来就停着的不打开
        $this->assertSame('停用', $this->tstatus($tOff));
        $this->assertSame('启用', $this->tstatus($tJob1));
        $this->assertSame('停用', $this->tstatus($tJob2));      // 已经发过的作业不再打开
        $this->assertSame('启用', $this->tstatus($tJob3));      // 停用期间新排、还没到点的作业打开
        // 幂等
        $this->assertSame([$on, $form], $this->call('resume', ['items' => $items])[1]['data']['resumed']);
        $this->assertSame('启用', $this->tstatus($tOn));
        $this->assertGreaterThanOrEqual(3, $this->refreshes);
    }

    public function test_resume_by_ids_uses_marker(): void
    {
        $on = $this->task(1, ['status' => '启用']);
        $t = $this->timing(1, $on, '启用');
        $this->call('suspend', ['ids' => [$on]]);
        $this->assertSame([$on], $this->call('resume', ['ids' => [$on]])[1]['data']['resumed']);
        $this->assertSame('启用', $this->tstatus($t));
    }

    public function test_cross_company_cannot_touch(): void
    {
        $a = $this->task(1, ['status' => '启用']);
        $t = $this->timing(1, $a, '启用');
        // 企业 2 拿着企业 1 的任务号：企业 2 的库里没有这条
        $o = $this->call('suspend', ['ids' => [$a], 'cid' => 1, 'company_id' => 1], 2)[1];
        $this->assertSame([], $o['data']['suspended']);
        $this->assertSame('启用', $this->statusOf(1, $a));
        $this->assertSame('启用', $this->tstatus($t));
        // 企业 2 里同号的任务停掉时，也不会碰企业 1 的 timingtask
        $b = $this->task(2, ['status' => '启用']);
        $this->assertSame($a, $b);
        $this->call('suspend', ['ids' => [$b]], 2);
        $this->assertSame('启用', $this->tstatus($t));
        $this->call('delete', ['ids' => [$b]], 2);
        $this->assertSame('启用', $this->statusOf(1, $a));
        $this->assertSame('启用', $this->tstatus($t));
        $this->assertSame([], $this->call('export', [], 2, [], 'GET', ['ids' => (string)$a])[1]['data']['tasks']);
    }

    public function test_delete_soft_deletes_and_stops_timing(): void
    {
        $a = $this->task(1, ['status' => '启用']);
        $b = $this->task(1, ['status' => '启用']);
        $ta = $this->timing(1, $a, '启用');
        $tb = $this->timing(1, $b, '启用');
        $o = $this->call('delete', ['ids' => [$a]])[1];
        $this->assertSame([$a], $o['data']['deleted']);
        $this->assertSame('1', (string)$this->companies[1]->query("SELECT isdel FROM taskmessage WHERE id = $a")->fetchColumn());
        $this->assertSame('停用', $this->tstatus($ta));
        $this->assertSame('启用', $this->tstatus($tb));
        $this->assertSame([$a], $this->call('delete', ['ids' => [$a]])[1]['data']['missing']);
    }

    /** kit MessagePort 对齐：listMessages 原样 → addMessage 收真实号 → setEnabled → deleteMessage */
    public function test_raw_mode_matches_kit_message_port(): void
    {
        $this->companies[1] = $this->companyDb(true);
        $st = '系统 / 表单::__meta=' . rawurlencode(json_encode(['version' => 1, 'receiveScope' => ['recipientMembers' => [['id' => '11', 'name' => '张三']]]], JSON_UNESCAPED_UNICODE));
        $a = $this->task(1, ['sendmantype' => 'form', 'sendman' => 'specified_users,form_designer', 'sendmanids' => 'm:11,12;f:rectifier', 'sendtype' => $st]);
        $this->task(1, ['systemid' => '5']);
        $this->task(2);
        [$s, $o] = $this->call('list', [], 1, [], 'GET', ['system_id' => '4']);
        $this->assertSame(200, $s);
        $this->assertCount(1, $o['data']['messages']);
        $m = $o['data']['messages'][0];
        $this->assertSame($a, $m['id']);
        $this->assertSame('m:11,12;f:rectifier', $m['sendmanids']);   // 原串
        $this->assertSame($st, $m['sendtype']);                       // 原串
        $this->assertSame(['4', '185', '停用', '整改到期提醒'], [$m['systemid'], $m['projectid'], $m['status'], $m['title']]);
        $this->assertSame(['conditions' => []], $m['filterRules']);
        $k = $this->call('list', [], 1, [], 'GET', ['system_id' => '4', 'sendmanids_format' => 'kit'])[1]['data']['messages'][0];
        $this->assertSame('m:11,m:12,f:rectifier', $k['sendmanids']);
        $this->assertSame(422, $this->call('list', [], 1, [], 'GET')[0]);

        // kit 安装：原始行去掉 id/status 等，成员已换成目标企业真实号；前端请求名也认
        $msg = array_diff_key($m, array_flip(['id', 'status'])) + ['imageUr1' => '/img/a.png', 'clickAetionWrl' => '/x'];
        unset($msg['image'], $msg['sendurl']);
        $msg['sendmanids'] = 'm:501,m:502,f:rectifier';
        [$s, $o] = $this->call('add', ['message' => $msg, 'idempotency_key' => 'k1'], 2);
        $this->assertSame(201, $s, json_encode($o));
        $id = $o['data']['id'];
        $row = $this->companies[2]->query("SELECT * FROM taskmessage WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['停用', 'm:501,m:502,f:rectifier', '/img/a.png', '/x', '0', ''], [$row['status'], $row['sendmanids'], $row['image'], $row['sendurl'], $row['readend'], $row['sendmanopenids']]);
        $this->assertSame([200, $id], [$this->call('add', ['message' => $msg, 'idempotency_key' => 'k1'], 2)[0], $this->call('add', ['message' => $msg, 'idempotency_key' => 'k1'], 2)[1]['data']['id']]);
        // 指定人员：照上游存纯成员号
        $spec = $msg;
        $spec['sendmantype'] = 'specifial';
        $id2 = $this->call('add', ['message' => $spec], 2)[1]['data']['id'];
        $this->assertSame('501,502', (string)$this->companies[2]->query("SELECT sendmanids FROM taskmessage WHERE id = $id2")->fetchColumn());
        $this->assertSame(422, $this->call('add', ['message' => ['title' => '']], 2)[0]);

        // setEnabled(true/false)；停用会清掉市场停用记号，之后 resume(ids) 不会再打开
        $r = $this->call('set_enabled', ['id' => $id2, 'enabled' => true], 2);
        $this->assertSame([200, '启用'], [$r[0], $r[1]['data']['status']]);
        $tid = (int)$this->platform->query("SELECT t_id FROM timingtask WHERE t_cid = '2' AND t_taskid = '$id2'")->fetchColumn();
        $this->assertSame('启用', $this->tstatus($tid));
        $this->call('suspend', ['ids' => [$id2]], 2);
        $this->call('set_enabled', ['id' => $id2, 'enabled' => false], 2);
        $this->assertSame('prev_not_enabled', $this->call('resume', ['ids' => [$id2]], 2)[1]['data']['skipped'][0]['reason']);
        $this->assertSame('停用', $this->tstatus($tid));
        $this->assertSame(404, $this->call('set_enabled', ['id' => 999, 'enabled' => true], 2)[0]);
        $this->assertSame(422, $this->call('set_enabled', ['id' => $id2, 'enabled' => 'yes'], 2)[0]);
        // deleteMessage
        $this->assertSame([$id2], $this->call('delete', ['ids' => [$id2]], 2)[1]['data']['deleted']);
    }
}
