<?php

namespace App\Market\Tests;

use App\Market\Http\MarketController;
use App\Market\Support\AutoUninstall;
use App\Market\Support\ClosedForms;
use App\Market\Tests\Support\ScriptedWriters;
use App\Tasks\TaskRunner;
use App\Tenant\HttpProductionWriter;
use App\Tenant\WriterFactory;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Merge\ProductionWriter;

/** 退款、撤销授权发起的卸载没有「点按钮的人」：借谁的权限删、什么时候一样都不能删、留痕写谁 */
final class UninstallOperatorTest extends MarketTestBase
{
    /** @var list<int> 每次开写口用的是谁 */
    public array $operators = [];

    /** 开写口那一刻要做的事（模拟数完以后、删之前客户又填了数据） */
    public ?\Closure $onMake = null;

    /** true = 写口像真的企业服务一样，名单里有冻结的、查不到状态的，整份不收 */
    public bool $strict = false;

    /** 每次发布之前要做的事，参数是第几次（模拟放回的一刻才冻结） */
    public ?\Closure $onPublish = null;

    /** @var list<list<array<string, mixed>>> 企业服务收到过的发布范围，包括没收的 */
    public array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $spy = new class($this->tenants, $this->writers, $this) extends WriterFactory
        {
            public function __construct($tenants, private readonly ScriptedWriters $inner, private readonly UninstallOperatorTest $t)
            {
                parent::__construct($tenants);
            }

            public function make(int $companyId, int $operatorUserId): ProductionWriter
            {
                $this->t->operators[] = $operatorUserId;
                $this->t->onMake !== null && ($this->t->onMake)();

                return $this->t->strict ? $this->t->strictWriter($companyId, $operatorUserId) : $this->inner->make($companyId, $operatorUserId);
            }
        };
        $this->app->instance(WriterFactory::class, $spy);
    }

    public function strictWriter(int $company, int $user): ProductionWriter
    {
        return new class($company, $user, $this->tenants->db($company), $this->tenants->names(), $this, $this->emu($company), $this->ports) extends HttpProductionWriter
        {
            public function __construct(int $c, int $u, $db, $names, private readonly UninstallOperatorTest $t, private readonly ProductionWriter $w, private readonly \App\Market\Tests\Support\FakePorts $p)
            {
                parent::__construct($c, $u, $db, $names);
            }

            public function publishVersion(int $app, int $column, array $scopes, ?int $def): void
            {
                $this->t->sent[] = $scopes;
                $this->t->onPublish !== null && ($this->t->onPublish)(count($this->t->sent));
                foreach ($scopes as $s) {
                    foreach ($s['iam_user_ids'] ?? [] as $id) {
                        $st = array_key_exists($id, $this->p->status) ? $this->p->status[$id] : 'active';
                        $st === 'active' || throw new \Jdy2\TenantKit\Merge\WriteFailure('publish', (string) $column, $st === null ? '无法确认成员状态，请稍后重试' : '成员已冻结，不能授予权限', 422);
                    }
                    if ($s['member_scope'] === 'custom' && ($s['iam_user_ids'] ?? []) === []) {
                        throw new \Jdy2\TenantKit\Merge\WriteFailure('publish', (string) $column, 'iam_user_ids is required', 422);
                    }
                }
                $this->w->publishForm($app, $column, $scopes);
            }
        };
    }

    private function installedBy(int $user): int
    {
        [, $signed] = $this->release();
        $id = (int) $this->installSigned($signed)->result['installation_id'];
        DB::table('ins_installations')->where('id', $id)->update(['created_by' => $user]);
        $this->operators = [];

        return $id;
    }

    private function sql(string $sql): void
    {
        $this->tenants->db(self::TGT)->exec($sql);
    }

    private function auto(int $id): array
    {
        $t = $this->run_('uninstall', self::TGT, ['installation_id' => $id, 'uninstall_mode' => 'delete_now', 'reason' => '订单退款']);

        return [$t->status, (array) $t->result, implode("\n", DB::table('installer_task_logs')->where('task_id', $t->id)->pluck('msg')->all())];
    }

    private function used(): array
    {
        return array_values(array_unique($this->operators));
    }

    private function sys(int $id): int
    {
        return (int) DB::table('ins_installations')->find($id)->system_id;
    }

    private function systems(int $sys): int
    {
        return (int) $this->tenants->db(self::TGT)->first('SELECT COUNT(*) AS n FROM system_apps WHERE id = ?', [$sys])['n'];
    }

    /** @return list<int> 还看得见的栏目 */
    private function cols(int $sys): array
    {
        return array_map('intval', array_column($this->tenants->db(self::TGT)->select('SELECT id FROM system_columns WHERE system_app_id = ? AND deleted_at IS NULL ORDER BY id', [$sys]), 'id'));
    }

    private function fill(int $sys, int $col, string $id = 'cust1'): void
    {
        $this->tenants->db(self::TGT)->insert('form_instances_index', ['mongo_instance_id' => $id, 'system_id' => $sys, 'column_id' => $col, 'status' => 'submitted']);
    }

    public function test_uses_the_installer_while_still_super_admin_and_says_it_was_the_system(): void
    {
        $id = $this->installedBy(4321);
        $sys = $this->sys($id);
        [$st, $res, $log] = $this->auto($id);
        $this->assertSame('SUCCEEDED', $st, json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertSame('succeeded', $res['outcome'], json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertSame([[4321], 0, []], [$this->used(), $this->systems($sys), $this->cols($sys)]);
        $this->assertSame(['SYSTEM', '订单退款'], [$res['by'], $res['reason']]);
        $this->assertStringContainsString('系统因「订单退款」自动卸载，不是企业的人点的', $log);
        $this->assertSame('SYSTEM', $this->market->ofType('installation.uninstalled')[0]['data']['by']);
    }

    public function test_installer_left_the_company(): void
    {
        $id = $this->installedBy(4321);
        $this->sql('UPDATE iam_user SET employment_status = 2 WHERE user_id = 4321');
        $this->assertSame('SUCCEEDED', $this->auto($id)[0]);
        $this->assertSame([900], $this->used());
    }

    public function test_installer_is_no_longer_an_admin(): void
    {
        $id = $this->installedBy(4321);
        $this->sql("UPDATE iam_user SET permission_level = 'employee' WHERE user_id = 4321");
        $this->assertSame('SUCCEEDED', $this->auto($id)[0]);
        $this->assertSame([900], $this->used());
    }

    public function test_company_changed_its_super_admin(): void
    {
        $id = $this->installedBy(900);
        $this->sql("UPDATE iam_user SET permission_level = 'employee' WHERE user_id = 900");
        $this->sql("UPDATE iam_user SET deleted_at = '2026-01-01' WHERE user_id = 4321");
        $this->sql("UPDATE iam_user SET permission_level = 'super_admin' WHERE user_id = 4400");
        $this->assertSame('SUCCEEDED', $this->auto($id)[0]);
        $this->assertSame([4400], $this->used());
    }

    public function test_no_super_admin_stops_without_touching_anything(): void
    {
        $id = $this->installedBy(4321);
        $sys = $this->sys($id);
        $this->sql("UPDATE iam_user SET permission_level = 'admin'");
        [$st, $res] = $this->auto($id);
        $this->assertSame(['FAILED', 'NO_OPERATOR'], [$st, $res['error']]);
        $this->assertSame([[], 1, 0], [$this->used(), $this->systems($sys), DB::table('ins_residuals')->count()]);
        $this->assertSame('ACTIVE', DB::table('ins_installations')->find($id)->status);
        $this->assertSame([], $this->market->ofType('installation.failed'), '不能让商城当成装坏了');
        $this->sql("UPDATE iam_user SET permission_level = 'super_admin' WHERE user_id = 4400");
        $this->assertSame('SUCCEEDED', $this->auto($id)[0], '设好超级管理员就能接着卸');
        $this->assertSame(0, $this->systems($sys));
    }

    public function test_customer_data_stops_everything(): void
    {
        $id = $this->installedBy(4321);
        $sys = $this->sys($id);
        $before = $this->cols($sys);
        $this->fill($sys, $before[count($before) - 1]);
        [$st, $res] = $this->auto($id);
        $this->assertSame(['FAILED', 'HAS_DATA', 1], [$st, $res['error'], $res['rows']]);
        $this->assertSame([[], 1, $before], [$this->used(), $this->systems($sys), $this->cols($sys)], '栏目一个都没删，客户还看得见自己的数据');
        $this->assertNotSame([], $this->ports->rulesOf(self::TGT)->messages, '消息这些也没动');
        $this->sql("UPDATE form_instances_index SET status = 'deleted'");
        $this->assertSame('SUCCEEDED', $this->auto($id)[0]);
        $this->assertSame(0, $this->systems($sys));
    }

    public function test_cannot_count_is_treated_as_having_data(): void
    {
        $id = $this->installedBy(4321);
        $sys = $this->sys($id);
        $before = $this->cols($sys);
        $this->sql('ALTER TABLE form_instances_index RENAME TO gone_index');
        [$st, $res] = $this->auto($id);
        $this->assertSame(['FAILED', 'COUNT_FAILED'], [$st, $res['error']]);
        $this->assertSame([[], 1, $before], [$this->used(), $this->systems($sys), $this->cols($sys)]);
        $this->sql('ALTER TABLE gone_index RENAME TO form_instances_index');
        $this->sql('ALTER TABLE form_instances_index RENAME COLUMN status TO status2'); // 查到一半报错
        $this->assertSame('COUNT_FAILED', $this->auto($id)[1]['error']);
        $this->assertSame($before, $this->cols($sys));
        $rid = DB::table('ins_residuals')->insertGetId(['installation_id' => $id, 'task_id' => 1, 'company_id' => self::TGT, 'label' => 'kit:column_created', 'message' => 'x',
            'entry_json' => json_encode(['op' => 'column_created', 'app' => $sys, 'col' => $before[0]]), 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
        $r = app(MarketController::class)->residualRetry($rid, $this->ports, app(WriterFactory::class))->getData(true)['data'];
        $this->assertSame(['OPEN', $before], [$r['status'], $this->cols($sys)]);
        $this->assertStringContainsString('数不清', $r['incomplete'][0]);
        $this->sql('ALTER TABLE form_instances_index RENAME COLUMN status2 TO status');
        $this->assertSame('SUCCEEDED', $this->auto($id)[0]);
    }

    public function test_data_filled_after_the_count_keeps_columns_and_system(): void
    {
        $id = $this->installedBy(4321);
        $sys = $this->sys($id);
        $before = $this->cols($sys);
        // 收回填写权限那一刻填进来的：停下，一样都没删
        $this->onMake = function () use ($sys, $before) {
            $this->onMake = null;
            $this->fill($sys, $before[0], 'late');
        };
        [$st, $res] = $this->auto($id);
        $this->assertSame(['FAILED', 'HAS_DATA', $before, 0], [$st, $res['error'], $this->cols($sys), DB::table('ins_residuals')->where('status', '<>', 'RESOLVED')->count()]);
        $this->assertNotSame([], $this->ports->rulesOf(self::TGT)->messages, '消息这些也没动');
        $this->sql("DELETE FROM form_instances_index WHERE mongo_instance_id = 'late'");
        // 撤打印模板的时候才冒出来的：栏目和系统都留下
        $this->sql('CREATE TRIGGER t4 AFTER UPDATE ON '.$this->tenants->names()->printTemplates($sys)." BEGIN INSERT INTO form_instances_index (mongo_instance_id, system_id, column_id, status) VALUES ('late', {$sys}, {$before[0]}, 'submitted'); END");
        [$st, $res] = $this->auto($id);
        $this->assertSame(['SUCCEEDED', 'partial'], [$st, $res['outcome']]);
        $this->assertSame([1, $before], [$this->systems($sys), $this->cols($sys)], '栏目和系统都还在，数据没有被藏起来');
        $this->assertGreaterThan(0, (int) $this->tenants->db(self::TGT)->first("SELECT COUNT(*) AS n FROM form_instances_index WHERE mongo_instance_id = 'late'")['n']);
        $this->assertSame(['kit:app_created', 'kit:column_created'], DB::table('ins_residuals')->where('message', 'like', '%现在已有 % 条数据%')->distinct()->orderBy('label')->pluck('label')->all());
    }

    public function test_demo_rows_are_not_customer_data(): void
    {
        $id = $this->installedBy(4321);
        $sys = $this->sys($id);
        [$c1, $c2] = $this->cols($sys);
        $db = $this->tenants->db(self::TGT);
        $names = $this->tenants->names();
        $this->fill($sys, $c1, 'demo1');
        $j = json_decode(DB::table('ins_installations')->find($id)->journal_json, true);
        $this->assertSame(1, AutoUninstall::customerRows($db, $names, $j));
        $j[] = ['adapter' => 'demo', 'op' => 'demo_created', 'sys' => $sys, 'col' => $c1, 'mongo' => 'demo1'];
        $this->assertSame(0, AutoUninstall::customerRows($db, $names, $j));
        $this->sql("UPDATE form_instances_index SET created_at = '2026-12-01 10:00:00', updated_at = '2026-12-01 10:00:03'"); // 装的时候几秒内写完
        $this->assertSame(0, AutoUninstall::customerRows($db, $names, $j));
        $this->sql("UPDATE form_instances_index SET updated_at = '2026-12-02 09:00:00'"); // 客户改过示例数据
        $this->assertSame(1, AutoUninstall::customerRows($db, $names, $j));
        $this->sql('UPDATE form_instances_index SET updated_at = created_at');
        $this->sql('ALTER TABLE form_instances_index ADD COLUMN version INTEGER NOT NULL DEFAULT 0');
        $this->assertSame(0, AutoUninstall::customerRows($db, $names, $j));
        $this->sql('UPDATE form_instances_index SET version = 1');
        $this->assertSame(1, AutoUninstall::customerRows($db, $names, $j));
        $this->sql('UPDATE form_instances_index SET version = 0');
        // 装进客户已有系统的：客户原来的表单有数据不碍事，只看装出来的栏目
        $this->assertSame(0, AutoUninstall::customerRows($db, $names, [['op' => 'column_created', 'app' => $sys, 'col' => $c2]]));
        $this->assertSame(1, AutoUninstall::customerRows($db, $names, [['op' => 'column_created', 'app' => $sys, 'col' => $c1]]));
    }

    /** 草稿和正式提交的在同一张表里，一样算客户的 */
    public function test_drafts_count_as_customer_data(): void
    {
        $id = $this->installedBy(4321);
        $sys = $this->sys($id);
        $this->fill($sys, $this->cols($sys)[0], 'draft1');
        $this->sql("UPDATE form_instances_index SET status = 'draft'");
        $this->assertSame(['HAS_DATA', 1], [$this->auto($id)[1]['error'], $this->systems($sys)]);
    }

    /** 客户没填数据，但在里面搭了自己的东西：一样都不动 */
    public function test_things_the_customer_built_stop_everything(): void
    {
        $id = $this->installedBy(4321);
        $sys = $this->sys($id);
        $db = $this->tenants->db(self::TGT);
        $names = $this->tenants->names();
        $col = (int) $db->first('SELECT column_id FROM form_designer_definitions WHERE system_id = ? ORDER BY id LIMIT 1', [$sys])['column_id'];
        $page = (int) $db->first('SELECT column_id FROM dashboard_definitions WHERE system_app_id = ? ORDER BY id LIMIT 1', [$sys])['column_id'];
        $none = fn () => [];
        $db->exec('CREATE TABLE IF NOT EXISTS jdy2_form_rules (id TEXT, system_id INTEGER, column_id INTEGER)');
        $j = json_decode(DB::table('ins_installations')->find($id)->journal_json, true);
        $this->assertSame([], AutoUninstall::customerBuilt($db, $names, $j, $none), '刚装好、客户什么都没动，不能误报');
        $flows = $names->approvalFlows($sys);
        $prints = $names->printTemplates($sys);
        \Jdy2\TenantKit\Tests\Support\SqliteTenant::createAppTables($db, $sys);
        foreach ([
            '自己建的栏目' => ['system_columns', ['system_app_id' => $sys, 'node_type' => 'form', 'name' => '客户自己的表单']],
            '改过的表单' => ['form_designer_definitions', ['system_id' => $sys, 'column_id' => $col, 'version' => 9]],
            '改过的审批流程' => [$flows, ['system_id' => $sys, 'column_id' => $col, 'version' => 9]],
            '改过的看板' => ['dashboard_definitions', ['system_app_id' => $sys, 'column_id' => $page, 'version' => 9]],
            '自己加的打印模板' => [$prints, ['system_id' => $sys, 'column_id' => $col, 'name' => 'x']],
            '自己加的校验规则' => ['jdy2_form_rules', ['id' => 'r1', 'system_id' => $sys, 'column_id' => $col]],
        ] as $what => [$table, $row]) {
            $before = $this->cols($sys);
            $rid = $db->insert($table, $row);
            $all = $this->cols($sys);
            [$st, $res, $log] = $this->auto($id);
            $this->assertSame(['FAILED', 'HAS_BUILT', $what.' 1 个'], [$st, $res['error'], $res['built'] ?? null], $what);
            $this->assertStringContainsString('自己搭的内容', $res['message']);
            $this->assertSame([[], 1, $all], [$this->used(), $this->systems($sys), $this->cols($sys)], $what.'：一样都没动');
            $db->exec('DELETE FROM '.$table.' WHERE '.($table === 'jdy2_form_rules' ? "id = 'r1'" : 'id = '.$rid));
            $this->assertSame($before, $this->cols($sys));
        }
        $rules = $this->ports->rulesOf(self::TGT);
        $df = $this->ports->df(self::TGT);
        $all = $this->cols($sys);
        foreach (['自己加的消息提醒' => [fn () => $rules->addMessage(['systemid' => $sys, 'name' => 'x']), function ($n) use ($rules) { unset($rules->messages[$n]); }],
            '自己加的单据转换' => [fn () => $rules->createRule(['source_system_id' => $sys, 'target_system_id' => $sys, 'name' => 'x']), function ($n) use ($rules) { unset($rules->rules[$n]); }],
            '自己加的数据流' => [fn () => $df->saveFlow($sys, 'x', [], []), function ($n) use ($df) { unset($df->flows[$n]); }]] as $what => [$make, $drop]) {
            $n = $make();
            [$st, $res] = $this->auto($id);
            $this->assertSame(['FAILED', 'HAS_BUILT', $what.' 1 个', $all], [$st, $res['error'], $res['built'] ?? null, $this->cols($sys)], $what);
            $drop($n);
        }
        $this->ports->linksDown = true;
        $this->assertSame(['COUNT_FAILED', $all], [$this->auto($id)[1]['error'], $this->cols($sys)], '问不到就停下');
        $this->ports->linksDown = false;
        $this->assertSame('SUCCEEDED', $this->auto($id)[0], '客户自己删掉以后能接着卸');
        $this->assertSame(0, $this->systems($sys));
    }

    /** 查完以后、收回填写权限之前，客户又建了一个栏目 */
    public function test_built_between_the_checks_keeps_columns_and_system(): void
    {
        $id = $this->installedBy(4321);
        $sys = $this->sys($id);
        $before = $this->cols($sys);
        $w = $this->emu(self::TGT);
        $scopes = fn () => array_filter(array_map(fn ($c) => $w->currentPublishScopes($sys, $c), array_combine($before, $before)));
        $was = $scopes();
        $this->assertNotSame([], $was);
        $this->onMake = function () use ($sys) {
            $this->onMake = null;
            $this->tenants->db(self::TGT)->insert('system_columns', ['system_app_id' => $sys, 'node_type' => 'form', 'name' => '刚建的']);
        };
        $this->assertSame('HAS_BUILT', $this->auto($id)[1]['error']);
        $this->assertSame([1, count($before) + 1], [$this->systems($sys), count($this->cols($sys))]);
        $this->assertSame($was, $scopes(), '没删成，填写权限要原样放回去');
    }

    /** 装好的系统：[安装号, 系统号, 现在的发布范围（函数）, 收回（函数，返回收了哪些栏目）] */
    private function closable(): array
    {
        $id = $this->installedBy(4321);
        $sys = $this->sys($id);
        $j = json_decode(DB::table('ins_installations')->find($id)->journal_json, true);
        $db = $this->tenants->db(self::TGT);
        $all = fn () => array_filter(array_map(fn ($c) => ClosedForms::published($db, $sys, $c), array_combine($this->cols($sys), $this->cols($sys))));
        $close = function (int $task = 1) use ($id, $j): array {
            $n = app(ClosedForms::class)->close($this->emu(self::TGT), $j, self::TGT, $id, $task, 4321);
            $row = $this->closedRow($id);
            $cols = array_column(json_decode($row->entry_json, true), 'col');
            $this->assertSame(['HOLD', $n], [$row->status, count($cols)]);

            return $cols;
        };

        return [$id, $sys, $all, $close];
    }

    private function closedRow(int $id): object
    {
        return DB::table('ins_residuals')->where('installation_id', $id)->where('label', ClosedForms::LABEL)->orderByDesc('id')->first();
    }

    /** 收回填写权限：只剩借用的超管；放回去一字不差；收一半出错的全放回去 */
    public function test_forms_are_closed_before_deleting(): void
    {
        [$id, $sys, $all, $close] = $this->closable();
        $was = $all();
        $cols = $close();
        $this->assertNotSame([], $cols);
        foreach ($cols as $c) {
            $this->assertSame([['data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => [2]]], $all()[$c]['scopes']);
        }
        $this->assertSame([], app(ClosedForms::class)->reopen(self::TGT, $id));
        $this->assertSame([$was, 'RESOLVED'], [$all(), $this->closedRow($id)->status]);
        $pub = (int) $this->tenants->db(self::TGT)->first('SELECT id FROM form_publish WHERE column_id IN ('.implode(',', $cols).') AND id NOT IN (SELECT publish_id FROM form_publish_scope_member) ORDER BY id DESC')['id'];
        $this->sql("CREATE TRIGGER t3 BEFORE DELETE ON form_publish_scope WHEN OLD.publish_id = {$pub} BEGIN SELECT RAISE(ABORT, 'no'); END");
        [$st, $res] = $this->auto($id);
        $this->assertSame(['FAILED', 'CLOSE_FAILED', 1], [$st, $res['error'] ?? null, $this->systems($sys)]);
        $this->assertSame($was, $all(), '收一半出错，全放回去，一样都没删');
        $this->sql('DROP TRIGGER t3');
        $this->assertSame(['SUCCEEDED', 'RESOLVED'], [$this->auto($id)[0], $this->closedRow($id)->status]);
    }

    /** 收完立刻被强杀：恢复任务时先放回去；放不回去的记着、每分钟再试，没放好之前不许接着卸 */
    public function test_killed_right_after_closing(): void
    {
        [$id, $sys, $all, $close] = $this->closable();
        $was = $all();
        $die = function () use ($id, $close): object {
            $t = \App\Models\Task::query()->findOrFail((int) $this->task('uninstall', self::TGT, ['installation_id' => $id, 'uninstall_mode' => 'delete_now', 'reason' => '订单退款']));
            $t->forceFill(['status' => 'RUNNING'])->save();
            $close((int) $t->id);

            return $t;
        };
        $t = $die();
        $this->assertNotSame($was, $all());
        app(TaskRunner::class)->recover($t);
        $this->assertSame(['FAILED', $was, 'RESOLVED'], [$t->refresh()->status, $all(), $this->closedRow($id)->status]);

        $t = $die();
        $this->sql("CREATE TRIGGER t5 BEFORE DELETE ON form_publish_scope_member BEGIN SELECT RAISE(ABORT, '服务报错'); END");
        app(TaskRunner::class)->recover($t);
        $row = $this->closedRow($id);
        $this->assertSame(['FAILED', 'OPEN', 1], [$t->refresh()->status, $row->status, (int) $row->attempts]);
        $this->assertStringContainsString('服务报错', $row->last_error);
        $list = app(MarketController::class)->residuals(\Illuminate\Http\Request::create('/', 'GET', ['status' => 'OPEN', 'label' => ClosedForms::LABEL]))->getData(true)['data'];
        $this->assertSame([1, (string) $row->id], [$list['total'], $list['items'][0]['id']], '平台看得到');
        [$st, $res] = $this->auto($id);
        $this->assertSame(['FAILED', 'REOPEN_FAILED', 1], [$st, $res['error'], $this->systems($sys)], '没放好之前不接着卸');
        $this->assertNotSame([], $this->cols($sys));
        $this->sql('DROP TRIGGER t5');
        $this->artisan('installer:market-events');
        $this->assertSame('OPEN', $this->closedRow($id)->status, '还没到再试的时间');
        DB::table('ins_residuals')->where('id', $row->id)->update(['updated_at' => now()->subHours(2)]);
        DB::table('installer_company_locks')->insert(['company_id' => self::TGT, 'task_id' => 999, 'locked_at' => now()]);
        $this->artisan('installer:market-events');
        $this->assertSame('OPEN', $this->closedRow($id)->status, '这家企业有任务在跑，先不动');
        DB::table('installer_company_locks')->where('task_id', 999)->delete();
        $this->artisan('installer:market-events');
        $this->assertSame([$was, 'RESOLVED'], [$all(), $this->closedRow($id)->status], '补回来了，一字不差');

        // 恢复任务也没跑成的（一直是 HOLD），下一次卸载开头先放回去
        $close();
        $this->fill($sys, $this->cols($sys)[0]);
        $this->assertSame(['HAS_DATA', $was], [$this->auto($id)[1]['error'], $all()]);
        // 平台在残留清理里点重试
        $close();
        $rid = (int) $this->closedRow($id)->id;
        DB::table('ins_residuals')->where('id', $rid)->update(['status' => 'OPEN']);
        try { // 忽略了就再也没人放，员工一直打不开
            app(MarketController::class)->residualDismiss(new \Illuminate\Http\Request, $rid);
            $this->fail('没放回去的填写权限不能忽略');
        } catch (\App\Support\InstallerException $e) {
            $this->assertSame(['STATE_CONFLICT', 409, '这是还没放回去的填写权限，不能忽略，请点重试'], [$e->errorCode, $e->status, $e->getMessage()]);
        }
        $this->assertSame('OPEN', $this->closedRow($id)->status);
        $other = DB::table('ins_residuals')->insertGetId(['label' => 'message:message_created'] + collect((array) $this->closedRow($id))->except('id')->all());
        app(MarketController::class)->residualDismiss(new \Illuminate\Http\Request, $other);
        $this->assertSame('DISMISSED', DB::table('ins_residuals')->where('id', $other)->value('status'), '别的残留照旧能忽略');
        $this->assertSame('RESOLVED', app(MarketController::class)->residualRetry($rid, $this->ports, app(WriterFactory::class))->getData(true)['data']['status']);
        $this->assertSame($was, $all());
    }

    /** 收和放之间客户自己改过的，以客户的为准 */
    public function test_scope_changed_by_the_customer_is_not_overwritten(): void
    {
        [$id, $sys, $all, $close] = $this->closable();
        $was = $all();
        $cols = $close();
        $this->assertGreaterThan(1, count($cols));
        $this->emu(self::TGT)->publishForm($sys, $cols[0], $mine = [['data_scope' => 'add_only', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => [3]]]);
        $this->assertSame([], app(ClosedForms::class)->reopen(self::TGT, $id));
        $now = $all();
        $this->assertSame([$mine, 'RESOLVED'], [$now[$cols[0]]['scopes'], $this->closedRow($id)->status]);
        unset($now[$cols[0]], $was[$cols[0]]);
        $this->assertSame($was, $now, '别的照样放回去');
        // 客户自己下线了的，不替客户重新发布
        $close();
        $this->sql('UPDATE form_publish SET status = 0 WHERE column_id = '.$cols[1]);
        app(ClosedForms::class)->reopen(self::TGT, $id);
        $this->assertArrayNotHasKey($cols[1], $all());
    }

    /** 企业服务只收「在这个系统里的人」：留谁、放回去时少了谁 */
    public function test_only_members_of_the_system_are_used(): void
    {
        [$id, $sys, $all, $close] = $this->closable();
        $this->sql('CREATE TABLE IF NOT EXISTS sys_app_access_member (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, system_app_id INTEGER, iam_user_id INTEGER, status INTEGER)');
        $this->sql('DELETE FROM sys_app_access_member');
        $j = json_decode(DB::table('ins_installations')->find($id)->journal_json, true);
        $this->assertSame(0, app(ClosedForms::class)->close($this->emu(self::TGT), $j, self::TGT, $id, 1, 4321), '一个能进的人都没有，不用收');
        $this->sql('INSERT INTO sys_app_access_member (company_id, system_app_id, iam_user_id, status) VALUES (22, '.$sys.', 3, 1), (22, '.$sys.', 1, 1)');
        $col = array_key_first($all());
        $this->emu(self::TGT)->publishForm($sys, $col, [['data_scope' => 'manage_own', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => [1, 3]]]);
        $close();
        $this->assertSame([1], $all()[$col]['scopes'][0]['iam_user_ids'], '借用的人不在系统里，换成在的超级管理员');
        $this->sql('DELETE FROM sys_app_access_member WHERE iam_user_id = 1');
        $this->assertSame([], app(ClosedForms::class)->reopen(self::TGT, $id));
        $this->assertSame([3], $all()[$col]['scopes'][0]['iam_user_ids'], '中途被客户移出系统的，不再放回去');
    }

    /** 装进客户原有系统的：客户原来的栏目不算；装的时候改过的那张，后来客户又存过新版才算 */
    public function test_installed_into_an_existing_system(): void
    {
        $db = $this->tenants->db(self::TGT);
        $names = $this->tenants->names();
        $sys = (int) $db->first('SELECT id FROM system_apps ORDER BY id LIMIT 1')['id'];
        $none = fn () => [];
        $old = $db->insert('system_columns', ['system_app_id' => $sys, 'node_type' => 'form', 'name' => '客户原来的']);
        $new = $db->insert('system_columns', ['system_app_id' => $sys, 'node_type' => 'form', 'name' => '装的']);
        $def = fn (int $c) => $db->insert('form_designer_definitions', ['system_id' => $sys, 'column_id' => $c]);
        $def($old);
        $j = [['op' => 'column_created', 'app' => $sys, 'col' => $new], ['op' => 'definition_saved', 'app' => $sys, 'col' => $new, 'def' => $def($new)], ['op' => 'definition_saved', 'app' => $sys, 'col' => $old, 'def' => $def($old)],
            ['op' => 'flow_enabled', 'app' => $sys, 'col' => $new, 'new' => 1]];
        \Jdy2\TenantKit\Tests\Support\SqliteTenant::createAppTables($db, $sys);
        $this->assertSame([], AutoUninstall::customerBuilt($db, $names, $j, $none));
        $def($old);
        $this->assertSame(['改过的表单' => 1], AutoUninstall::customerBuilt($db, $names, $j, $none));
        $this->assertSame([], AutoUninstall::customerBuilt($db, $names, $j, $none, true), '撤的时候另存的旧版不算');
        $db->insert('system_columns', ['system_app_id' => $sys, 'parent_id' => $new, 'node_type' => 'form', 'name' => '挂在装的下面']);
        $this->assertSame(['自己建的栏目' => 1], AutoUninstall::customerBuilt($db, $names, $j, $none, true));
    }

    public function test_second_column_fails_then_retry_finishes(): void
    {
        $id = $this->installedBy(4321);
        $sys = $this->sys($id);
        $db = $this->tenants->db(self::TGT);
        $ids = $this->cols($sys);
        $this->assertGreaterThanOrEqual(3, count($ids));
        $db->exec("CREATE TRIGGER t1 BEFORE UPDATE OF deleted_at ON system_columns WHEN NEW.id = {$ids[1]} BEGIN SELECT RAISE(ABORT, 'broken at second'); END");
        $db->exec("CREATE TRIGGER t2 BEFORE DELETE ON system_apps BEGIN SELECT RAISE(ABORT, 'broken too'); END");
        [$st, $res] = $this->auto($id);
        $this->assertSame(['SUCCEEDED', 'partial'], [$st, $res['outcome']]);
        $this->assertSame([$ids[1]], $this->cols($sys), '第二个没删掉，别的照删');
        $rid = (int) DB::table('ins_residuals')->where('label', 'kit:column_created')->value('id');
        $this->assertSame(2, DB::table('ins_residuals')->where('status', 'OPEN')->count());
        $retry = fn (int $x) => app(MarketController::class)->residualRetry($x, $this->ports, app(WriterFactory::class))->getData(true)['data'];
        $db->exec('DROP TRIGGER t1');
        $db->exec('DROP TRIGGER t2');
        $this->operators = [];
        $this->fill($sys, $ids[1], 'late'); // 断开以后客户又填了数据：重试也不能删
        $r = $retry($rid);
        $this->assertSame(['OPEN', []], [$r['status'], $this->used()]);
        $this->assertStringContainsString('现在已有 1 条数据', $r['incomplete'][0]);
        $db->exec("DELETE FROM form_instances_index WHERE mongo_instance_id = 'late'");
        DB::table('ins_residuals')->where('status', 'OPEN')->update(['status' => 'DISMISSED']); // 平台误点了忽略，也还能重试
        foreach (DB::table('ins_residuals')->where('status', 'DISMISSED')->orderByDesc('label')->pluck('id') as $x) {
            $this->assertSame('RESOLVED', $retry((int) $x)['status']);
        }
        $this->assertSame([[4321], [], 0], [$this->used(), $this->cols($sys), $this->systems($sys)]);
    }

    public function test_residual_retry_without_super_admin_waits(): void
    {
        $id = $this->installedBy(4321);
        $sys = $this->sys($id);
        $rid = DB::table('ins_residuals')->insertGetId(['installation_id' => $id, 'task_id' => 1, 'company_id' => self::TGT, 'label' => 'kit:column_created', 'message' => '请求头缺少用户 ID',
            'entry_json' => json_encode(['op' => 'column_created', 'app' => $sys, 'col' => $this->cols($sys)[0]]), 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
        $this->sql("UPDATE iam_user SET permission_level = 'admin'");
        $r = app(MarketController::class)->residualRetry($rid, $this->ports, app(WriterFactory::class))->getData(true)['data'];
        $this->assertSame(['OPEN', []], [$r['status'], $this->used()]);
        $this->assertStringContainsString('没有能用的超级管理员', $r['incomplete'][0]);
    }

    public function test_real_operator_is_kept_and_same_uninstall_twice_does_nothing_more(): void
    {
        $id = $this->installedBy(4321);
        $this->run_('uninstall', self::TGT, ['installation_id' => $id, 'uninstall_mode' => 'delete_now', 'operator_id' => 77]);
        $this->assertSame([77], $this->used());
        $this->operators = [];
        [$st, $res] = $this->auto($id);
        $this->assertSame(['SUCCEEDED', true, []], [$st, $res['already'], $this->used()]);
    }

    /** 一张表单指定了几个人能填，收回了还没放 @return array{0: int, 1: int, 2: \Closure, 3: list<array<string, mixed>>} [安装号, 栏目, 现在的范围, 原来的范围] */
    private function listed(array $scopes): array
    {
        [$id, $sys, $all, $close] = $this->closable();
        $this->sql("INSERT INTO iam_user (id, company_id, user_id, permission_level, employment_status) VALUES (4, 22, 4401, 'member', 1), (5, 22, 4402, 'member', 1)");
        $col = array_key_first($all());
        $this->emu(self::TGT)->publishForm($sys, $col, $scopes);
        $was = $all()[$col]['scopes'];
        $this->assertContains($col, $close());
        $this->strict = true;

        return [$id, $col, fn () => $all()[$col]['scopes'], $was];
    }

    private function custom(string $data, array $ids, int $sort = 0): array
    {
        return ['data_scope' => $data, 'member_scope' => 'custom', 'sort_order' => $sort, 'iam_user_ids' => $ids];
    }

    private function people(int $id, string $status): array
    {
        $all = app(MarketController::class)->residuals(\Illuminate\Http\Request::create('/', 'GET', ['status' => $status, 'label' => ClosedForms::LABEL]))->getData(true)['data']['items'];

        return array_values(array_filter($all, fn ($x) => $x['id'] === (string) $this->closedRow($id)->id))[0]['people'];
    }

    /** 早就冻结、中途才冻结：先整份试一次，不收才去掉冻结的人；去掉了谁有记录，原名单还在 */
    public function test_frozen_people_are_left_out_and_recorded(): void
    {
        [$id, $col, $now, $was] = $this->listed([$this->custom('manage_own', [3, 4, 5])]);
        $this->ports->status = [4 => 'frozen'];
        $this->assertSame([], app(ClosedForms::class)->reopen(self::TGT, $id));
        $this->assertSame([[$this->custom('manage_own', [3, 5])], 'RESOLVED'], [$now(), $row = $this->closedRow($id)->status]);
        $mine = array_values(array_filter($this->sent, fn ($s) => $s[0]['data_scope'] === 'manage_own' && ($s[0]['iam_user_ids'] ?? []) !== [] && array_diff($s[0]['iam_user_ids'], [3, 4, 5]) === []));
        $this->assertSame([3, 4, 5], $mine[0][0]['iam_user_ids'], '先照整份放');
        $f = collect(json_decode($this->closedRow($id)->entry_json, true))->firstWhere('col', $col);
        $this->assertSame([$was, [['id' => 4, 'name' => '员工4']]], [$f['was'], $f['cut']], '原来的完整名单和去掉的人都留着');
        $p = $this->people($id, 'RESOLVED');
        $this->assertSame([['员工4'], false], [$p[0]['who'], $p[0]['empty']]);
        $this->assertStringContainsString(' / ', $p[0]['form']);
        $this->assertStringContainsString('去掉了被冻结的人', $this->closedRow($id)->message);
    }

    /** 能整份放回的照整份放回：没人冻结；冻结过又解冻了 */
    public function test_whole_list_goes_back_when_nobody_is_frozen(): void
    {
        [$id, , $now, $was] = $this->listed([$this->custom('manage_own', [3, 4])]);
        $this->ports->companyDown = false;
        $this->assertSame([[], $was, []], [app(ClosedForms::class)->reopen(self::TGT, $id), $now(), $this->people($id, 'RESOLVED')]);
    }

    /** 放回的一刻才冻结：查的时候只有 4 冻结，去掉 4 再放时 5 也冻结了 */
    public function test_frozen_at_the_very_moment_of_putting_back(): void
    {
        [$id, , $now] = $this->listed([$this->custom('manage_own', [3, 4, 5])]);
        $this->onPublish = function (): void {
            $last = end($this->sent)[0]['iam_user_ids'] ?? [];
            $last === [3, 4, 5] && $this->ports->status[4] = 'frozen';
            $last === [3, 5] && $this->ports->status[5] = 'frozen';
        };
        $this->assertSame([], app(ClosedForms::class)->reopen(self::TGT, $id));
        $this->assertSame([[$this->custom('manage_own', [3])], ['员工4', '员工5']], [$now(), $this->people($id, 'RESOLVED')[0]['who']]);
    }

    /** 全是冻结的人：绝不能变成全部成员可填；保持收回，留在待办里；解冻了整份放回；客户重新指定了就以客户的为准；不耽误接着卸 */
    public function test_everyone_frozen_stays_closed_and_never_opens_to_all(): void
    {
        [$id, $col, $now, $was] = $this->listed([$this->custom('manage_own', [4, 5])]);
        $shut = $now();
        $this->ports->status = [4 => 'frozen', 5 => 'frozen'];
        $bad = app(ClosedForms::class)->reopen(self::TGT, $id);
        $this->assertCount(1, $bad);
        $this->assertStringContainsString(ClosedForms::NOBODY, $bad[0]);
        $this->assertStringNotContainsString('员工4', $bad[0], '名字不进任务日志和事件');
        $row = $this->closedRow($id);
        $this->assertSame([$shut, 'OPEN'], [$now(), $row->status], '还是收着的');
        $this->assertStringContainsString('重新指定谁能填', $row->message);
        $this->assertStringNotContainsString('员工4', $row->message.$row->last_error);
        foreach ($this->sent as $s) {
            foreach ($s as $x) {
                $x['member_scope'] === 'custom' && $this->assertNotSame([], $x['iam_user_ids'], '从来没发过空名单');
            }
        }
        $this->assertSame([['员工4', '员工5'], true], [$this->people($id, 'OPEN')[0]['who'], $this->people($id, 'OPEN')[0]['empty']]);
        // 系统接着卸得下去，不用等客户
        $sys = $this->sys($id);
        $this->fill($sys, $col);
        $this->assertSame('HAS_DATA', $this->auto($id)[1]['error'], '不是卡在 REOPEN_FAILED');
        $this->assertSame([$shut, 'OPEN'], [$now(), $this->closedRow($id)->status]);
        // 一个解冻了：能放谁放谁，另一位照样记着
        $this->ports->status = [5 => 'frozen'];
        $this->assertSame([], app(ClosedForms::class)->reopen(self::TGT, $id));
        $this->assertSame([[$this->custom('manage_own', [4])], ['员工5'], false], [$now(), $this->people($id, 'RESOLVED')[0]['who'], $this->people($id, 'RESOLVED')[0]['empty']]);
        $this->assertSame($was, collect(json_decode($this->closedRow($id)->entry_json, true))->firstWhere('col', $col)['was']);
    }

    /** 全冻结、收着的时候：解冻了整份放回；客户自己重新指定了就以客户的为准 */
    public function test_everyone_frozen_then_thawed_or_reassigned(): void
    {
        [$id, , $now, $was] = $this->listed([$this->custom('manage_own', [4, 5])]);
        $this->ports->status = [4 => 'frozen', 5 => 'frozen'];
        app(ClosedForms::class)->reopen(self::TGT, $id);
        $this->ports->status = [];
        $this->assertSame([[], $was, 'RESOLVED', []], [app(ClosedForms::class)->reopen(self::TGT, $id), $now(), $this->closedRow($id)->status, $this->people($id, 'RESOLVED')], '解冻了一字不差放回');
    }

    public function test_customer_reassigns_while_everyone_is_frozen(): void
    {
        [$id, $col, $now] = $this->listed([$this->custom('manage_own', [4, 5])]);
        $this->ports->status = [4 => 'frozen', 5 => 'frozen'];
        app(ClosedForms::class)->reopen(self::TGT, $id);
        $this->emu(self::TGT)->publishForm($this->sys($id), $col, $mine = [$this->custom('manage_own', [3])]);
        $this->assertSame([[], $mine, 'RESOLVED', []], [app(ClosedForms::class)->reopen(self::TGT, $id), $now(), $this->closedRow($id)->status, $this->people($id, 'RESOLVED')]);
    }

    /** 分几档权限的：冻结空了的那一档整档去掉，别的档不变，也不会放宽 */
    public function test_one_level_emptied_keeps_the_other_levels(): void
    {
        [$id, , $now] = $this->listed([$this->custom('view_all', [4]), $this->custom('add_only', [3, 5], 1)]);
        $this->ports->status = [4 => 'frozen'];
        $this->assertSame([], app(ClosedForms::class)->reopen(self::TGT, $id));
        $this->assertSame([[$this->custom('add_only', [3, 5], 1)], ['员工4']], [$now(), $this->people($id, 'RESOLVED')[0]['who']]);
    }

    /** 查不到状态的不猜；别的原因放不回去的也不去人 */
    public function test_unknown_status_waits_and_other_errors_drop_nobody(): void
    {
        [$id, , $now, $was] = $this->listed([$this->custom('manage_own', [3, 4, 5])]);
        $shut = $now();
        $this->ports->status = [4 => null, 5 => 'frozen'];
        $bad = app(ClosedForms::class)->reopen(self::TGT, $id);
        $this->assertStringContainsString('查不到', $bad[0]);
        $this->assertSame([$shut, 'OPEN', []], [$now(), $this->closedRow($id)->status, $this->people($id, 'OPEN')]);
        $this->ports->status = [];
        $this->onPublish = fn () => throw new \Jdy2\TenantKit\Merge\WriteFailure('publish', '1', '表单定义不存在', 422);
        $this->assertStringContainsString('表单定义不存在', app(ClosedForms::class)->reopen(self::TGT, $id)[0]);
        $this->ports->status = [5 => 'frozen'];
        $this->onPublish = fn () => throw new \Jdy2\TenantKit\Merge\WriteFailure('publish', '1', '服务报错', 500);
        $this->assertStringContainsString('服务报错', app(ClosedForms::class)->reopen(self::TGT, $id)[0], '不是「不收」，不去人');
        $this->assertSame([$shut, []], [$now(), $this->people($id, 'OPEN')]);
        [$this->onPublish, $this->ports->status] = [null, []];
        $this->assertSame([[], $was], [app(ClosedForms::class)->reopen(self::TGT, $id), $now()]);
    }

    /** 去掉人刚放好、还没记「办完」程序就断了：下一次认得出来，去掉了谁不丢 */
    public function test_killed_right_after_putting_back_without_the_frozen(): void
    {
        [$id, $col, $now] = $this->listed([$this->custom('manage_own', [3, 4])]);
        $this->ports->status = [4 => 'frozen'];
        app(ClosedForms::class)->reopen(self::TGT, $id);
        $row = $this->closedRow($id);
        $plan = array_map(fn ($f) => array_diff_key($f, ['done' => 1]), json_decode($row->entry_json, true));
        DB::table('ins_residuals')->where('id', $row->id)->update(['status' => 'HOLD', 'entry_json' => json_encode($plan)]);
        $this->assertSame([], $this->people($id, 'HOLD'), '还没办完的先不说');
        $this->assertSame([], app(ClosedForms::class)->reopen(self::TGT, $id));
        $this->assertSame([[$this->custom('manage_own', [3])], 'RESOLVED', ['员工4']], [$now(), $this->closedRow($id)->status, $this->people($id, 'RESOLVED')[0]['who']]);
    }

    /** 上次收着没放回去、这次换了留守的人再收：真正原来的名单不能丢 */
    public function test_closing_again_keeps_the_real_original_list(): void
    {
        [$id, , $now, $was] = $this->listed([$this->custom('manage_own', [4, 5])]);
        $this->ports->status = [4 => 'frozen', 5 => 'frozen'];
        app(ClosedForms::class)->reopen(self::TGT, $id);
        $j = json_decode(DB::table('ins_installations')->find($id)->journal_json, true);
        $this->assertGreaterThan(0, app(ClosedForms::class)->close($this->emu(self::TGT), $j, self::TGT, $id, 2, 900));
        $this->assertSame([1], $now()[0]['iam_user_ids']);
        app(ClosedForms::class)->reopen(self::TGT, $id);
        $this->assertSame([1], $now()[0]['iam_user_ids'], '还是没人能填，收着');
        $this->ports->status = [];
        $this->assertSame([[], $was], [app(ClosedForms::class)->reopen(self::TGT, $id), $now()]);
        $this->assertSame(0, DB::table('ins_residuals')->where('installation_id', $id)->where('label', ClosedForms::LABEL)->whereIn('status', ['HOLD', 'OPEN'])->count());
    }

    /** 替谁操作、留谁：都跳过冻结的人；都冻结了停下；查不到不猜 */
    public function test_operator_and_keeper_skip_the_frozen(): void
    {
        $id = $this->installedBy(4321);
        $this->ports->status = [2 => 'frozen'];
        $this->assertSame(['SUCCEEDED', [900]], [$this->auto($id)[0], $this->used()], '安装的人被冻结，换另一位超级管理员');

        $id = $this->installedBy(4321);
        $sys = $this->sys($id);
        foreach ([[[1 => 'frozen', 2 => 'frozen'], 'NO_OPERATOR'], [[1 => 'frozen', 2 => null], 'STATUS_UNKNOWN']] as [$st, $why]) {
            $this->ports->status = $st;
            [$s, $res] = $this->auto($id);
            $this->assertSame(['FAILED', $why, 1, []], [$s, $res['error'], $this->systems($sys), $this->used()]);
            $this->assertStringContainsString('一样东西都没删', $res['message']);
        }
        $this->ports->status = [];
        $this->ports->companyDown = true;
        $this->assertSame('STATUS_UNKNOWN', $this->auto($id)[1]['error']);
        $this->ports->companyDown = false;

        $this->sql('CREATE TABLE IF NOT EXISTS sys_app_access_member (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, system_app_id INTEGER, iam_user_id INTEGER, status INTEGER)');
        $this->sql('INSERT INTO sys_app_access_member (company_id, system_app_id, iam_user_id, status) VALUES (22, '.$sys.', 1, 1), (22, '.$sys.', 3, 1)');
        $j = json_decode(DB::table('ins_installations')->find($id)->journal_json, true);
        $this->ports->status = [1 => 'frozen'];
        $this->assertGreaterThan(0, app(ClosedForms::class)->close($this->emu(self::TGT), $j, self::TGT, $id, 1, 4321));
        $f = json_decode($this->closedRow($id)->entry_json, true)[0];
        $this->assertSame([3], $f['closed'][0]['iam_user_ids'], '在系统里的超级管理员被冻结了，留另一位');
    }
}
