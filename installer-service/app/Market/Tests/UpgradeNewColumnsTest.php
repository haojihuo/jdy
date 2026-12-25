<?php

namespace App\Market\Tests;

use App\Market\Support\PlainError;
use App\Market\Tasks\UpgradeHandler;
use App\Market\Tests\Support\MeddledWriter;
use App\Models\Task;
use App\Tasks\TaskContext;
use App\Tenant\WriterFactory;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Tests\Support\EmulatedWriter;
use Jdy2\TenantKit\Tests\Support\Fixture;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeTenants;

/** 升级新加的栏目不能撞上客户原有的栏目：不改它、不删它；断了、重来都不多建也不认错 */
final class UpgradeNewColumnsTest extends MarketTestBase
{
    private int $inst = 0;

    private int $sys = 0;

    /** 厂商新加一批：分组、普通表单、流程表单（带审批、打印）、看板 */
    private function batch(string $k): void
    {
        $w = $this->emu(self::SRC);
        $app = $this->ids['app'];
        $one = fn (string $name): array => ['formSchema' => ['title' => $name, 'fieldCodeSeq' => 2], 'fieldSchema' => [Fixture::field('fld_1', 'content', 'input_text', $name.'内容')]];
        $g = $w->createColumn($app, 'group', '分组'.$k, null, 'b'.$k.':g');
        $f = $w->createColumn($app, 'form', '表单'.$k, $g, 'b'.$k.':f');
        $w->createDefinition($app, $f, $one('表单'.$k));
        $w->publishForm($app, $f, null);
        $h = $w->createColumn($app, 'flow_form', '流程'.$k, null, 'b'.$k.':h');
        $w->createDefinition($app, $h, $one('流程'.$k));
        $flow = $w->createApprovalFlow($app, $h, ['nodes' => [['id' => 'appr_1', 'name' => '审批'.$k, 'type' => 'approval', 'approver' => ['mode' => 'deptLeader', 'members' => [], 'deptLeaderLevel' => 1]]], 'settings' => []]);
        $w->enableApprovalFlow($app, $flow);
        $w->createPrintTemplate($app, $h, '打印'.$k, ['cells' => [[['value' => '内容', 'binding' => ['type' => 'field', 'fieldCode' => 'content']]]], 'paper' => ['size' => 'A5']]);
        $w->publishForm($app, $h, null);
        $b = $w->createColumn($app, 'dashboard', '看板'.$k, null, 'b'.$k.':b');
        $d = $w->createPageDefinition($app, $b, 'dashboard', ['pageId' => 'dashboard_'.$b, 'widgets' => [['id' => 'w1', 'type' => 'stat', 'style' => ['w' => 4],
            'dataSource' => ['sourceType' => 'form', 'sourceId' => $f, 'systemId' => $app, 'columnId' => $f], 'dataBinding' => ['value' => ['fieldId' => 'fld_1']]]]]);
        $w->publishPage($app, $b, $d, null);
    }

    private function formOnly(string $k): void
    {
        $w = $this->emu(self::SRC);
        $f = $w->createColumn($this->ids['app'], 'form', '单表'.$k, null, 'o'.$k);
        $w->createDefinition($this->ids['app'], $f, ['formSchema' => ['title' => '单表'.$k, 'fieldCodeSeq' => 2], 'fieldSchema' => [Fixture::field('fld_1', 'content', 'input_text', '内容')]]);
        $w->publishForm($this->ids['app'], $f, null);
    }

    private function install(string $mode): void
    {
        [, $v1] = $this->release('1.0.0');
        $ins = $this->installSigned($v1, 5, [], $mode);
        $this->assertSame('SUCCEEDED', $ins->status, json_encode($ins->result, JSON_UNESCAPED_UNICODE));
        $this->inst = (int) $ins->result['installation_id'];
        $i = DB::table('ins_installations')->find($this->inst);
        $this->assertSame($mode, $i->mode);
        $this->sys = (int) $i->system_id;
    }

    private function up(string $ver, string $mode): Task
    {
        static $n = 0;
        [, $sha] = $this->release($ver);

        return $this->push($sha, $mode, ++$n);
    }

    private function push(string $sha, string $mode, int $n): Task
    {
        $tok = $this->market->issue('nc-'.$n.'-'.bin2hex(random_bytes(3)), self::TGT, 5, $sha, $mode, 10 + $n);

        return $this->run_('upgrade', self::TGT, ['installation_id' => $this->inst, 'install_token' => $tok], ['license_id' => 5, 'package_sha256' => $sha, 'version_id' => 10 + $n]);
    }

    /** 客户系统里的每样东西（栏目、表单、审批、打印、看板） */
    private function things(): array
    {
        $o = $this->read(self::TGT, $this->sys)->objects;
        ksort($o);

        return $o;
    }

    /** 没删的栏目：编号 → 名字 */
    private function cols(): array
    {
        return array_column($this->tenants->db(self::TGT)->select('SELECT id, name FROM system_columns WHERE system_app_id = ? AND deleted_at IS NULL ORDER BY id', [$this->sys]), 'name', 'id');
    }

    private function same(array $before, string $msg): void
    {
        $now = $this->things();
        foreach ($before as $k => $o) {
            $this->assertArrayHasKey($k, $now, $msg.'：客户原有的「'.$o['name'].'」'.$k.' 不见了');
            $this->assertSame(json_encode($o, JSON_UNESCAPED_UNICODE), json_encode($now[$k], JSON_UNESCAPED_UNICODE), $msg.'：客户原有的「'.$o['name'].'」'.$k.' 被改了');
        }
    }

    private function added(array $before): string
    {
        return (string) json_encode(array_diff_key($this->things(), $before), JSON_UNESCAPED_UNICODE);
    }

    public static function modes(): array
    {
        return ['托管' => ['MANAGED'], '副本' => ['COPY']];
    }

    #[DataProvider('modes')]
    public function test_new_things_never_land_on_the_customers_own_ones(string $mode): void
    {
        $this->install($mode);
        $b1 = $this->things();
        $n1 = count($this->cols());

        $this->batch('甲');
        $up = $this->up('2.0.0', $mode);
        $this->assertSame(['SUCCEEDED', 'succeeded'], [$up->status, $up->result['outcome']], json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->same($b1, '一次加四个');
        $this->assertCount($n1 + 4, $this->cols(), '四个新栏目都真建出来');
        $new = $this->added($b1);
        foreach (['分组甲', '表单甲', '表单甲内容', '流程甲', '审批甲', '打印甲', '看板甲'] as $x) {
            $this->assertStringContainsString($x, $new);
        }

        $b2 = $this->things();
        $this->formOnly('乙');
        $up = $this->up('3.0.0', $mode);
        $this->assertSame(['SUCCEEDED', 'succeeded'], [$up->status, $up->result['outcome']], json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->same($b2, '再升一次，只加一个');
        $this->assertCount($n1 + 5, $this->cols());

        // 撤回这一次：只删这次新建的
        $rb = $this->run_('upgrade_rollback', self::TGT, ['installation_id' => $this->inst]);
        $this->assertSame('SUCCEEDED', $rb->status, json_encode($rb->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(json_encode($b2, JSON_UNESCAPED_UNICODE), json_encode($this->things(), JSON_UNESCAPED_UNICODE), '撤回后和这次升级前一样');
    }

    /** 客户在自己系统里建一张表，设计里可以带一个关联字段 */
    private function own(string $name, string $type = 'form', ?int $link = null): int
    {
        $w = $this->emu(self::TGT);
        $c = $w->createColumn($this->sys, $type, $name, null, 'own-'.bin2hex(random_bytes(4)));
        $fields = [Fixture::field('fld_1', 'mine', 'input_text', '客户的字段'), Fixture::field('fld_2', 'mine2', 'number', '数量')];
        $w->createDefinition($this->sys, $c, ['formSchema' => ['title' => $name, 'fieldCodeSeq' => 3], 'fieldSchema' => $link === null ? $fields : [...$fields, $this->link('fld_3', $link)]]);
        $w->publishForm($this->sys, $c, null);

        return $c;
    }

    private function link(string $id, int $to): array
    {
        return Fixture::field($id, 'link_'.$id, 'select_data', '关联', ['sourceSystemId' => $this->sys, 'sourceColumnId' => $to, 'sourceDefinitionId' => (int) $this->emu(self::TGT)->latestDefinitionId($this->sys, $to), 'sourceFormName' => '客户的表', 'mappingRules' => []]);
    }

    /** 客户在应用自己的「隐患登记」里加一个字段，关联到某张表 */
    private function linkFromApp(int $to): int
    {
        $w = $this->emu(self::TGT);
        $h = (int) array_search('隐患登记', $this->cols(), true);
        $oid = $this->tenants->db(self::TGT)->select('SELECT mongo_object_id FROM form_designer_definitions WHERE column_id = ? ORDER BY id DESC LIMIT 1', [$h])[0]['mongo_object_id'];
        $now = array_values($this->tenants->docs(self::TGT)->findByIds($this->tenants->names()->schemaCollection($this->sys), [(string) $oid]))[0]['schema'];
        $w->createDefinition($this->sys, $h, ['formSchema' => array_diff_key($now['formSchema'], ['fieldCodeSeq' => 1]) + ['fieldCodeSeq' => 90], 'fieldSchema' => [...$now['fieldSchema'], $this->link('fld_90', $to)]]);

        return $h;
    }

    private function linkOf(int $form): string
    {
        return (string) json_encode($this->things()['form:'.$form]['data']['fieldSchema']);
    }

    private function good(Task $up, string $msg = ''): void
    {
        $this->assertSame(['SUCCEEDED', 'succeeded'], [$up->status, $up->result['outcome'] ?? null], $msg.$up->error.json_encode($up->result, JSON_UNESCAPED_UNICODE));
    }

    /** 升级前快照里，客户自己的东西用的键 */
    private function ownKeys(): array
    {
        $p = (string) DB::table('ins_snapshots')->where('installation_id', $this->inst)->orderByDesc('id')->value('path');
        $k = array_values(array_filter(array_keys(\Jdy2\TenantKit\Archive\Jdpkg::read((string) file_get_contents($p))['package']->objects), static fn ($x) => str_contains((string) $x, 'own-')));
        sort($k);

        return $k;
    }

    /** 客户自己建的（含和新版要加的重名的、被应用表单和自己的表关联着的）：升级不碰、不复制、不登记成应用的；新版的另建一个。编号每次都一样 */
    #[DataProvider('modes')]
    public function test_customers_own_things_stay_theirs(string $mode): void
    {
        $this->install($mode);
        $w = $this->emu(self::TGT);
        $a = $this->own('单表丙'); // 和新版要加的重名，但不是一回事
        $b = $this->own('客户自己的表', 'form', $a);
        $h = $this->own('流程甲', 'flow_form', $a);
        $flow = $w->createApprovalFlow($this->sys, $h, ['nodes' => [['id' => 'appr_1', 'name' => '客户审批', 'type' => 'approval', 'approver' => ['mode' => 'deptLeader', 'members' => [], 'deptLeaderLevel' => 1], 'fields' => [['fieldId' => 'fld_3', 'perm' => 'edit']]]], 'settings' => []]);
        $w->enableApprovalFlow($this->sys, $flow);
        $w->createPrintTemplate($this->sys, $h, '客户打印', ['cells' => [[['value' => '数量', 'binding' => ['type' => 'field', 'fieldCode' => 'mine2']]]], 'paper' => ['size' => 'A5']]);
        $w->createPrintTemplate($this->sys, $h, '客户打印二', ['cells' => [], 'paper' => ['size' => 'A4']]);
        $d = $w->createColumn($this->sys, 'dashboard', '看板甲', null, 'own-b');
        $w->publishPage($this->sys, $d, $w->createPageDefinition($this->sys, $d, 'dashboard', ['pageId' => 'dashboard_'.$d, 'widgets' => [['id' => 'w1', 'type' => 'stat', 'style' => ['w' => 4],
            'dataSource' => ['sourceType' => 'form', 'sourceId' => $b, 'systemId' => $this->sys, 'columnId' => $b], 'dataBinding' => ['value' => ['fieldId' => 'fld_2']]]]]), null);
        $mine = [$a, $b, $h, $d];
        $app = $mode === 'COPY' ? $this->linkFromApp($a) : 0;
        $db = $this->tenants->db(self::TGT);
        $defs = static fn (): array => $db->select('SELECT column_id, COUNT(*) AS n FROM form_designer_definitions WHERE column_id IN ('.implode(',', [$a, $b, $h, $app]).') GROUP BY column_id ORDER BY column_id');
        [$before, $n, $was, $keys] = [$this->things(), count($this->cols()), $defs(), []];
        $check = function (string $msg, int $more) use ($before, $n, $was, $defs, $mine): void {
            $this->same($before, $msg);
            $this->assertSame($was, $defs(), $msg.'：没有另存新版');
            $this->assertCount($n + $more, $this->cols(), $msg.'：'.implode('、', $this->cols()));
            $owned = DB::table('ins_objects')->where('installation_id', $this->inst)->pluck('platform_id')->all();
            foreach ($mine as $c) {
                $this->assertNotContains('col:'.$c, $owned, '客户自己的不能登记成应用的');
            }
            $this->assertSame(0, DB::table('ins_objects')->where('installation_id', $this->inst)->where('object_key', 'like', '%own-%')->count());
        };

        $this->batch('甲');
        $this->good($this->up('2.0.0', $mode));
        $keys[] = $this->ownKeys();
        $check('第一次升，两个重名', 4);
        $this->formOnly('丙'); // 上一版还没有这个名字，这一版才撞上：客户的编号不能因此变
        $this->good($this->up('3.0.0', $mode));
        $keys[] = $this->ownKeys();
        $check('第二次升，又一个重名', 5);
        $this->assertSame([2, 2, 2, 1], array_map(fn (string $x): int => count(array_keys($this->cols(), $x, true)), ['单表丙', '流程甲', '看板甲', '客户自己的表']));
        $rb = $this->run_('upgrade_rollback', self::TGT, ['installation_id' => $this->inst]);
        $this->assertSame('SUCCEEDED', $rb->status, json_encode($rb->result, JSON_UNESCAPED_UNICODE));
        $check('撤回', 4);
        $this->formOnly('丁');
        $this->good($this->up('4.0.0', $mode));
        $keys[] = $this->ownKeys();
        $check('撤回后再升', 6);
        if ($mode === 'COPY') {
            $this->assertCount(1, array_unique(array_map('json_encode', $keys)), '客户的东西每次升级都是同一个编号');
            foreach ($mine as $c) {
                $this->assertContains('col:own-'.$c, $keys[0]);
            }
            $this->assertStringContainsString('"col:'.$a.'"', str_replace('\\', '', $this->linkOf($app)), '应用表单里的关联还指着客户原来那张');
        }
    }

    /** 早先的升级留下的旧登记：客户的表被多建了一张空的，登记成应用的，应用表单的关联也指过去了 */
    private function stale(string $name): array
    {
        $a = $this->own($name);
        $dup = $this->own($name);
        $slug = \Jdy2\TenantKit\Portable\KeyAllocator::slug($name);
        foreach (['col', 'form', 'flow', 'page', 'publish'] as $p) {
            DB::table('ins_objects')->insert(['installation_id' => $this->inst, 'object_key' => $p.':'.$slug, 'platform_id' => $p.':'.$dup, 'kind' => $p, 'base_hash' => null, 'created_at' => now(), 'updated_at' => now()]);
        }

        return [$a, $dup, $this->linkFromApp($dup)];
    }

    public static function staleWays(): array
    {
        return ['没动过' => [''], '改过名' => ['rename'], '删过又恢复' => ['restore'], '还删着' => ['delete']];
    }

    /** 旧登记：升级不删、不改、不再多建；新版正好要加同名的，认不准就停，什么都不改 */
    #[DataProvider('staleWays')]
    public function test_old_wrong_registrations(string $how): void
    {
        $this->install('COPY');
        [$a, $dup, $app] = $this->stale('单表丙');
        $db = $this->tenants->db(self::TGT);
        if ($how === 'rename') {
            $this->emu(self::TGT)->renameColumn($this->sys, $dup, '客户改过的名字');
            $this->emu(self::TGT)->renameColumn($this->sys, $a, '客户原来那张也改了');
        }
        if ($how === 'delete' || $how === 'restore') {
            $db->exec('UPDATE system_columns SET deleted_at = ? WHERE id = ?', ['2026-12-20 00:00:00', $dup]);
        }
        $before = $this->things();
        $n = count($this->cols());
        $this->formOnly('丁');
        $this->good($this->up('2.0.0', 'COPY'), '新版没有重名：');
        $this->same($before, '第一次');
        $this->assertCount($n + 1, $this->cols(), implode('、', $this->cols()));
        if ($how === 'restore') {
            $db->exec('UPDATE system_columns SET deleted_at = NULL WHERE id = ?', [$dup]);
        }
        [$before, $n] = [$this->things(), count($this->cols())];
        $this->formOnly('戊');
        $this->good($this->up('3.0.0', 'COPY'), '恢复以后：');
        $this->same($before, '第二次');
        $this->assertCount($n + 1, $this->cols(), implode('、', $this->cols()));

        [$before, $cols, $reg] = [$this->things(), $this->cols(), DB::table('ins_objects')->where('installation_id', $this->inst)->orderBy('id')->get()->all()];
        $this->formOnly('丙');
        $up = $this->up('4.0.0', 'COPY');
        if ($how === 'delete') { // 客户那张已经不在了，没有认错的可能：新版的照常新建
            $this->good($up);
            $this->same($before, '第三次');
            $this->assertCount(count($cols) + 1, $this->cols());

            return;
        }
        $this->assertSame('FAILED', $up->status, json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('分不清是应用的还是您自己建的', (string) ($up->result['message'] ?? ''));
        $this->assertStringContainsString('什么都没改', (string) json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(json_encode($before), json_encode($this->things()));
        $this->assertSame($cols, $this->cols());
        $this->assertEquals($reg, DB::table('ins_objects')->where('installation_id', $this->inst)->orderBy('id')->get()->all());
        $this->assertSame('3.0.0', DB::table('ins_installations')->where('id', $this->inst)->value('version'));
    }

    /** 应用自己的表，老版设计缺了：不当成客户的放行，停下 */
    public function test_apps_own_form_without_old_design_stops(): void
    {
        $this->install('COPY');
        $this->formOnly('丁');
        $this->good($this->up('2.0.0', 'COPY'));
        $src = $this->emu(self::SRC);
        $c = (int) $this->tenants->db(self::SRC)->select('SELECT id FROM system_columns WHERE name = ? AND deleted_at IS NULL', ['单表丁'])[0]['id'];
        $src->deleteColumn($this->ids['app'], $c);
        $this->good($this->up('3.0.0', 'COPY'), '新版删了这张，客户的留着：');
        $this->assertContains('单表丁', $this->cols());
        $w = $this->emu(self::TGT);
        $w->createDefinition($this->sys, (int) array_search('单表丁', $this->cols(), true), ['formSchema' => ['title' => '单表丁', 'fieldCodeSeq' => 3], 'fieldSchema' => [Fixture::field('fld_1', 'content', 'input_text', '客户改过')]]);
        $before = $this->things();
        $src->restoreColumn($this->ids['app'], $c); // 厂商又把它放回来，还改了设计
        $src->createDefinition($this->ids['app'], $c, ['formSchema' => ['title' => '单表丁', 'fieldCodeSeq' => 2], 'fieldSchema' => [Fixture::field('fld_1', 'content', 'input_text', '厂商改过')]]);
        $up = $this->up('4.0.0', 'COPY');
        $this->assertSame('FAILED', $up->status, json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('分不清是应用的还是您自己建的', (string) ($up->result['message'] ?? ''));
        $this->assertSame(json_encode($before), json_encode($this->things()));
    }

    /** 没升成的不能留一份「可撤回」：点撤回要么真退到上一版，要么说清没有东西可退 */
    public function test_failed_upgrade_leaves_nothing_to_undo(): void
    {
        $this->install('COPY');
        $b1 = $this->things();
        $undo = fn (): Task => $this->run_('upgrade_rollback', self::TGT, ['installation_id' => $this->inst]);
        $until = fn () => app(\App\Market\Services\Installations::class)->brief(DB::table('ins_installations')->find($this->inst))['rollback_until'] ?? null;

        $this->formOnly('丁');
        $this->good($this->up('2.0.0', 'COPY'));
        $this->assertNotNull($until());
        // 写之前就出错：什么都没改
        $this->formOnly('戊');
        $keep = $this->app->make(WriterFactory::class);
        $real = new EmulatedWriter($this->tenants->db(self::TGT), $this->tenants->docs(self::TGT), self::TGT);
        $this->app->instance(WriterFactory::class, new class($this->tenants, $real) extends WriterFactory
        {
            public function __construct(FakeTenants $f, private readonly ProductionWriter $w)
            {
                parent::__construct($f);
            }

            public function make(int $companyId, int $operatorUserId): ProductionWriter
            {
                return DB::table('ins_snapshots')->where('to_version', '3.0.0')->exists() ? throw new \TypeError('留好快照以后、写之前出错') : $this->w;
            }
        });
        [$b2, $can] = [$this->things(), $until()];
        $up = $this->up('3.0.0', 'COPY');
        $this->app->instance(WriterFactory::class, $keep);
        $this->assertSame('FAILED', $up->status);
        $this->assertSame(json_encode($b2), json_encode($this->things()));
        $this->assertNotNull(DB::table('ins_snapshots')->where('to_version', '3.0.0')->value('used_at'), '没升成的那份不留着');
        $this->assertSame($can, $until(), '上一次升成的还能撤');
        // 以前留下的空记录：认得出来，跳过
        DB::table('ins_snapshots')->where('to_version', '3.0.0')->update(['used_at' => null, 'expires_at' => now()->addDays(7)]);
        $this->assertSame($can, $until());
        $rb = $undo();
        $this->assertSame(['SUCCEEDED', '1.0.0'], [$rb->status, $rb->result['version'] ?? null], json_encode($rb->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(json_encode($b1), json_encode($this->things()), '点一次就真退到上一版');
        $this->assertNull($until(), '没有东西可退了，不再给撤回');
        $rb = $undo();
        $this->assertSame('FAILED', $rb->status);
        $this->assertStringContainsString('没有可撤回的升级', (string) json_encode($rb->result, JSON_UNESCAPED_UNICODE).$rb->error);
    }

    #[DataProvider('modes')]
    public function test_failed_halfway_removes_only_what_this_upgrade_made(string $mode): void
    {
        $this->install($mode);
        $this->batch('甲');
        $this->assertSame('SUCCEEDED', $this->up('2.0.0', $mode)->status);
        $before = $this->things();
        $n = count($this->cols());
        $this->batch('乙');
        $this->formOnly('丙');
        [, $sha] = $this->release('3.0.0');
        $w = $this->stub();
        $w->failDefinition = 2;
        $up = $this->push($sha, $mode, 50);
        $this->assertSame(['FAILED', 'failed'], [$up->status, $up->result['outcome']], json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(json_encode($before, JSON_UNESCAPED_UNICODE), json_encode($this->things(), JSON_UNESCAPED_UNICODE), '和升级前一样');
        $this->assertTrue($up->result['rollback']['ok']);

        $w->failDefinition = 0;
        $up = $this->push($sha, $mode, 51);
        $this->assertSame('SUCCEEDED', $up->status, json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->same($before, '换个任务重升');
        $this->assertCount($n + 5, $this->cols(), '一个不多一个不少');
        $this->assertCount($n + 5, array_unique($this->cols()), '没有重名的');
    }

    /** 栏目建好了，但接口回应丢了，或任务正好在这时被打断：撤回时不能留空栏目，再升也只建一份 */
    #[DataProvider('modes')]
    public function test_cut_off_right_after_a_column_was_made(string $mode): void
    {
        $this->install($mode);
        $before = $this->things();
        $cols = $this->cols();
        $this->batch('甲');
        [, $sha] = $this->release('2.0.0');
        $w = $this->stub();
        $w->loseReply = 3;
        $up = $this->push($sha, $mode, 60);
        $this->assertSame('FAILED', $up->status, json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(3, $w->made, '第三个栏目真建出来了，只是回应丢了');
        $this->assertSame($cols, $this->cols(), '没留下空栏目');
        $w->loseReply = 0;

        // 任务程序被杀：任务还是「进行中」，栏目有了，补偿日志里没有
        $dead = Task::query()->findOrFail((int) $this->task('upgrade', self::TGT, ['installation_id' => $this->inst, 'install_token' => $this->market->issue('dead', self::TGT, 5, $sha, $mode, 11)], ['license_id' => 5, 'package_sha256' => $sha, 'version_id' => 11]));
        $tag = method_exists(UpgradeHandler::class, 'tag') ? UpgradeHandler::tag($this->inst, (int) $dead->id) : 'mk'.$this->inst;
        $this->emu(self::TGT)->createColumn($this->sys, 'form', '断在这里', null, $tag.':1000000009');
        $dead->forceFill(['status' => 'RUNNING'])->save();
        [$st] = app(UpgradeHandler::class)->recover(new TaskContext($dead));
        $this->assertSame('FAILED', $st);
        $this->assertSame($cols, $this->cols(), '打断那一刻建的栏目也撤掉了');
        $dead->forceFill(['status' => 'FAILED', 'lock_company_id' => 0])->save();

        $up = $this->push($sha, $mode, 61);
        $this->assertSame('SUCCEEDED', $up->status, json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->same($before, '再升');
        $this->assertCount(count($cols) + 4, $this->cols());
    }

    /** 编号万一还是撞了：当场停下，老栏目一个字不改、也不删 */
    #[DataProvider('modes')]
    public function test_stops_when_the_interface_hands_back_an_existing_column(string $mode): void
    {
        $this->install($mode);
        $before = $this->things();
        $this->batch('甲');
        [, $sha] = $this->release('2.0.0');
        $this->stub()->handBack = (int) array_key_first($this->cols());
        $up = $this->push($sha, $mode, 70);
        $this->assertSame('FAILED', $up->status, json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('系统给回的是已有的栏目', $up->result['message']);
        $this->assertSame(json_encode($before, JSON_UNESCAPED_UNICODE), json_encode($this->things(), JSON_UNESCAPED_UNICODE));
        $this->assertTrue($up->result['rollback']['ok']);
    }

    /** 早先的程序已经把老栏目错记成「这次新建」：现在点撤回，不能照单删 */
    public function test_undoing_an_old_upgrade_with_a_wrong_record_keeps_the_customers_column(): void
    {
        $this->install('MANAGED');
        $before = $this->things();
        $this->formOnly('甲');
        $this->assertSame('SUCCEEDED', $this->up('2.0.0', 'MANAGED')->status);
        $s = DB::table('ins_snapshots')->where('installation_id', $this->inst)->orderByDesc('id')->first();
        $col = (int) array_search('隐患登记', $this->cols(), true);
        $this->assertGreaterThan(0, $col);
        $j = json_decode($s->journal_json, true);
        array_unshift($j, ['op' => 'column_created', 'app' => $this->sys, 'col' => $col, 'key' => 'col:1000000002']);
        DB::table('ins_snapshots')->where('id', $s->id)->update(['journal_json' => json_encode($j, JSON_UNESCAPED_UNICODE)]);
        $rb = $this->run_('upgrade_rollback', self::TGT, ['installation_id' => $this->inst]);
        $this->assertSame('SUCCEEDED', $rb->status, json_encode($rb->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(json_encode($before, JSON_UNESCAPED_UNICODE), json_encode($this->things(), JSON_UNESCAPED_UNICODE));
    }

    /** 上架前的试升级也一样 */
    public function test_drill_with_several_new_columns(): void
    {
        [$u1] = $this->release('1.0.0');
        $this->batch('甲');
        $this->formOnly('乙');
        [$u2] = $this->release('2.0.0');
        $d = $this->run_('upgrade_drill', 0, ['previous_sha256' => $u1, 'package_sha256' => $u2, 'sandbox_company_id' => self::SBX]);
        $e = $this->market->ofType('drill.done')[0]['data'];
        $this->assertSame([true, 'succeeded', [], true], [$e['passed'], $e['upgrade_status'], $e['missing'], $e['cleanup']['ok'] ?? null], json_encode([$d->result, $e], JSON_UNESCAPED_UNICODE));
    }

    /** 每版只加一个：试升级从第一版一路升上来，几次新加的都在，各是各的 */
    public function test_drill_walks_every_listed_version(): void
    {
        $this->release('1.0.0');
        $this->formOnly('甲');
        $this->release('2.0.0');
        $this->batch('乙');
        [$u3] = $this->release('3.0.0');
        $this->formOnly('丙');
        [$u4] = $this->release('4.0.0');
        $this->run_('upgrade_drill', 0, ['previous_sha256' => $u3, 'package_sha256' => $u4, 'sandbox_company_id' => self::SBX]);
        $e = $this->market->ofType('drill.done')[0]['data'];
        $this->assertSame([true, 'succeeded', [], ['1.0.0', '2.0.0', '3.0.0'], true], [$e['passed'], $e['upgrade_status'], $e['missing'], $e['path'] ?? null, $e['cleanup']['ok'] ?? null], json_encode($e, JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('summary', $e);
    }

    /** 没过要说清楚是哪一步、哪一项、为什么，不再只写「见演练日志」 */
    public function test_drill_says_why_it_failed(): void
    {
        [$u1] = $this->release('1.0.0');
        $this->formOnly('甲');
        [$u2] = $this->release('2.0.0');
        $w = $this->stub(self::SBX);
        $w->failNamed = '单表甲';
        $w->failWith = '服务不可达：cURL error 7: Failed to connect to 127.0.0.1 port 21809 for http://127.0.0.1:21809/api/v1/forms/x';
        $this->run_('upgrade_drill', 0, ['previous_sha256' => $u1, 'package_sha256' => $u2, 'sandbox_company_id' => self::SBX]);
        $e = $this->market->ofType('drill.done')[0]['data'];
        $this->assertFalse($e['passed']);
        $this->assertStringContainsString('从 1.0.0 升到 2.0.0', $e['summary']);
        $this->assertStringContainsString('「单表甲」', $e['summary']);
        $this->assertStringContainsString('连不上表单服务', $e['summary']);
        $this->assertStringNotContainsString('127.0.0.1', json_encode($e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** 把栏目编号改回老程序的写法（不带任务号），就是老程序装的、升过一次的样子 */
    private function asOldProgram(): void
    {
        $db = $this->tenants->db(self::TGT);
        foreach ($db->select('SELECT id, client_node_id FROM system_columns WHERE system_app_id = ?', [$this->sys]) as $r) {
            $old = preg_replace('/^mk(\d+)t\d+:/', 'mk$1:', (string) $r['client_node_id']);
            $db->exec("UPDATE system_columns SET client_node_id = '".$old."' WHERE id = ".(int) $r['id']);
        }
        $left = implode(' ', array_column($db->select('SELECT client_node_id FROM system_columns WHERE system_app_id = ?', [$this->sys]), 'client_node_id'));
        $this->assertDoesNotMatchRegularExpression('/mk\d+t/', $left);
        $this->assertStringContainsString('mk'.$this->inst.':', $left, '安装时的编号本来就是老写法');
    }

    public static function leaving(): array
    {
        return ['托管·人点卸载' => ['MANAGED', ['operator_id' => 900]], '托管·退款自动卸载' => ['MANAGED', ['reason' => '订单退款']],
            '副本·人点卸载' => ['COPY', ['operator_id' => 900]], '副本·退款自动卸载' => ['COPY', ['reason' => '订单退款']]];
    }

    /** 老程序装的、老程序升过一次的：换上新程序后再升、撤回、再升、卸载，都认得以前的东西 */
    #[DataProvider('leaving')]
    public function test_installs_made_by_the_old_program_still_work(string $mode, array $how): void
    {
        $this->install($mode);
        $v1 = $this->things();
        $this->formOnly('甲');
        $this->assertSame('SUCCEEDED', $this->up('2.0.0', $mode)->status);
        $this->asOldProgram();
        $before = $this->things();
        $n = count($this->cols());

        $this->batch('乙');
        [, $v3] = $this->release('3.0.0');
        $up = $this->push($v3, $mode, 90);
        $this->assertSame('SUCCEEDED', $up->status, json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->same($before, '新程序再升');
        $this->assertCount($n + 4, $this->cols());

        $rb = $this->run_('upgrade_rollback', self::TGT, ['installation_id' => $this->inst]);
        $this->assertSame('SUCCEEDED', $rb->status, json_encode($rb->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(json_encode($before, JSON_UNESCAPED_UNICODE), json_encode($this->things(), JSON_UNESCAPED_UNICODE), '撤回到老程序升完的样子');

        $up = $this->push($v3, $mode, 91);
        $this->assertSame('SUCCEEDED', $up->status, '撤回以后还能再升：'.json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->same($before, '撤回后再升');
        $this->assertCount($n + 4, $this->cols());

        $un = $this->run_('uninstall', self::TGT, ['installation_id' => $this->inst, 'uninstall_mode' => 'delete_now'] + $how);
        $this->assertSame(['SUCCEEDED', 'succeeded'], [$un->status, $un->result['outcome']], json_encode($un->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $this->cols(), '安装时的、老程序升出来的、新程序升出来的，全卸掉了');
        $this->assertNotSame([], $v1);
    }

    /** 老程序升的那一次，换新程序后直接点「撤回升级」 */
    #[DataProvider('modes')]
    public function test_undo_an_upgrade_made_by_the_old_program(string $mode): void
    {
        $this->install($mode);
        $v1 = $this->things();
        $this->formOnly('甲');
        $this->assertSame('SUCCEEDED', $this->up('2.0.0', $mode)->status);
        $this->asOldProgram();
        $rb = $this->run_('upgrade_rollback', self::TGT, ['installation_id' => $this->inst]);
        $this->assertSame('SUCCEEDED', $rb->status, json_encode($rb->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(json_encode($v1, JSON_UNESCAPED_UNICODE), json_encode($this->things(), JSON_UNESCAPED_UNICODE));
    }

    /** 已经撞过、一升就报错的：① 上次升级失败，撤掉的栏目还占着号，直接再升就成 */
    #[DataProvider('modes')]
    public function test_retry_after_an_old_failed_upgrade_left_its_number_behind(string $mode): void
    {
        $this->install($mode);
        $before = $this->things();
        $n = count($this->cols());
        $w = $this->emu(self::TGT);
        $w->deleteColumn($this->sys, $w->createColumn($this->sys, 'form', '上次没升成的', null, 'mk'.$this->inst.':1000000001'));
        $this->formOnly('甲');
        $up = $this->up('2.0.0', $mode);
        $this->assertSame('SUCCEEDED', $up->status, json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->same($before, '再升');
        $this->assertCount($n + 1, $this->cols());
    }

    /** ② 上一次升级加的栏目被错误地撤掉了：先把栏目恢复，再升就成，恢复的栏目还是原来那个 */
    #[DataProvider('modes')]
    public function test_a_wrongly_removed_column_can_be_restored_then_upgraded(string $mode): void
    {
        $this->install($mode);
        $this->formOnly('甲');
        $this->assertSame('SUCCEEDED', $this->up('2.0.0', $mode)->status);
        $this->asOldProgram();
        $before = $this->things();
        $n = count($this->cols());
        $col = (int) array_search('单表甲', $this->cols(), true);
        $this->emu(self::TGT)->deleteColumn($this->sys, $col);
        $this->assertArrayNotHasKey($col, $this->cols());
        $this->formOnly('乙');
        [, $v3] = $this->release('3.0.0');
        $this->tenants->db(self::TGT)->exec('UPDATE system_columns SET deleted_at = NULL WHERE id = '.$col); // 企业服务「恢复栏目」接口做的事
        $up = $this->push($v3, $mode, 95);
        $this->assertSame('SUCCEEDED', $up->status, json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->same($before, '恢复后再升');
        $this->assertCount($n + 1, $this->cols());
    }

    /** 老程序没升成、把客户的看板误删了：再升一次，先放回来，内容不变，不多不少；市场看到的话也讲明白 */
    #[DataProvider('modes')]
    public function test_a_wrongly_removed_column_comes_back_on_the_next_upgrade(string $mode): void
    {
        $this->install($mode);
        $before = $this->things();
        $n = count($this->cols());
        $col = (int) array_search('隐患登记', $this->cols(), true);
        $this->batch('甲');
        [, $v2] = $this->release('2.0.0');
        $w = $this->stub();
        $w->failDefinition = 1;
        $this->assertSame('FAILED', $this->push($v2, $mode, 96)->status);
        // 老程序那次的样子：把老栏目记成新建的，撤回时删了它
        $s = DB::table('ins_snapshots')->where('installation_id', $this->inst)->orderByDesc('id')->first();
        $j = json_decode($s->journal_json, true);
        $j[] = ['op' => 'column_created', 'app' => $this->sys, 'col' => $col, 'key' => 'col:1000000002'];
        DB::table('ins_snapshots')->where('id', $s->id)->update(['journal_json' => json_encode($j, JSON_UNESCAPED_UNICODE)]);
        $this->emu(self::TGT)->deleteColumn($this->sys, $col);
        $this->assertArrayNotHasKey($col, $this->cols());
        $db = $this->tenants->db(self::TGT);
        // 删除时间对不上那次任务：不猜，停下，进平台清单，什么都没动
        $db->exec("UPDATE system_columns SET deleted_at = '".gmdate('Y-m-d H:i:s', time() + 7200)."' WHERE id = ".$col);
        $stop = $this->push($v2, $mode, 95);
        $this->assertSame('FAILED', $stop->status);
        $this->assertStringContainsString('分不清', $stop->error.json_encode($stop->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, DB::table('ins_residuals')->where('label', 'mixed_up_column')->where('status', 'OPEN')->count());
        $this->assertArrayNotHasKey($col, $this->cols());
        $db->exec("UPDATE system_columns SET deleted_at = '".gmdate('Y-m-d H:i:s')."' WHERE id = ".$col);
        $up = $this->push($v2, $mode, 97);
        $this->assertSame('SUCCEEDED', $up->status, json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('隐患登记', $this->cols()[$col] ?? null, '原来那一个放回来了，不是新建一个');
        $this->same($before, '再升');
        $this->assertCount($n + 4, $this->cols());
        $kept = json_decode((string) DB::table('ins_task_steps')->where('task_id', $up->id)->where('step_key', 'put_back:'.$col)->value('detail_json'), true);
        $this->assertSame(['column', $col, (int) $s->id, (int) $s->task_id], [$kept['healed'], $kept['col'], $kept['snapshot_id'], $kept['broken_by_task']], '留了记录');
        $this->assertNotEmpty($kept['before']['deleted_at']);
        // 照记录能退回：不带 --apply 不动；退过不再退
        $this->artisan('installer:undo-heal', ['task' => $up->id])->assertExitCode(0);
        $this->assertArrayHasKey($col, $this->cols());
        $this->artisan('installer:undo-heal', ['task' => $up->id, '--apply' => true])->assertExitCode(0);
        $this->assertArrayNotHasKey($col, $this->cols(), '又回到删除状态');
        $this->emu(self::TGT)->restoreColumn($this->sys, $col);
        $this->artisan('installer:undo-heal', ['task' => $up->id, '--apply' => true])->assertExitCode(0);
        $this->assertArrayHasKey($col, $this->cols(), '退过就不再退');
        $this->artisan('installer:undo-heal', ['task' => $s->task_id])->assertExitCode(1);
        $this->assertContains('「隐患登记」在上一次升级时被误删，已经放回来', DB::table('installer_task_logs')->where('task_id', $up->id)->pluck('msg')->all());
    }

    /** 老程序升成功了，但把新表单写到了客户的老表单上：再升先拦；撤回（过了期限也行）改回原来的；再升都对 */
    #[DataProvider('mixed')]
    public function test_a_form_written_over_by_an_old_upgrade_is_put_right(string $mode, bool $late, bool $used, bool $back = false): void
    {
        $this->install($mode);
        $this->formOnly('甲');
        $this->assertSame('SUCCEEDED', $this->up('2.0.0', $mode)->status);
        $before = $this->things();
        $n = count($this->cols());
        $col = (int) array_search('单表甲', $this->cols(), true);
        $this->formOnly('乙');
        [, $v3] = $this->release('3.0.0');
        $this->assertSame('SUCCEEDED', $this->push($v3, $mode, 98)->status);
        $this->asIfWrittenOver($col, '单表乙', $used);
        $this->assertCount($n, $this->cols());
        [, $v4] = $this->release('4.0.0');
        if ($late) {
            DB::table('ins_snapshots')->where('installation_id', $this->inst)->update(['used_at' => now(), 'expires_at' => now()->subDays(30), 'created_at' => now()->subDays(37)]);
        }
        $stop = $this->push($v4, $mode, 99);
        $this->assertSame('FAILED', $stop->status);
        $this->assertStringContainsString('请先点「撤回升级」', json_encode($stop->result, JSON_UNESCAPED_UNICODE).$stop->error);
        $db = $this->tenants->db(self::TGT);
        $defs = fn (): array => array_map('intval', array_column($db->select('SELECT id FROM form_designer_definitions WHERE column_id = ? ORDER BY id', [$col]), 'id'));
        $had = $defs();
        $rb = $this->run_('upgrade_rollback', self::TGT, ['installation_id' => $this->inst]);
        if ($used) {
            // 有人按写错的样子填过：停下，设计、数据一个不动，进平台清单
            $this->assertSame('FAILED', $rb->status);
            $this->assertStringContainsString('「单表甲」里有 1 条数据是按升级后的样子填的', $rb->error.json_encode($rb->result, JSON_UNESCAPED_UNICODE));
            $this->assertSame($had, $defs());
            $this->assertSame(1, (int) $db->first('SELECT COUNT(*) AS n FROM form_instances_index')['n']);
            $this->assertSame('3.0.0', DB::table('ins_installations')->where('id', $this->inst)->value('version'));
            $open = fn () => DB::table('ins_residuals')->where('label', 'mixed_up_column')->where('status', 'OPEN');
            $this->assertSame(1, $open()->count());
            $undo = fn () => $this->run_('upgrade_rollback', self::TGT, ['installation_id' => $this->inst]);
            $this->assertSame(['FAILED', 1], [$undo()->status, $open()->count()], '再点还是停，不重复记');
            // 平台看过点「忽略」。这时又多填了一条：重新停下来问
            $open()->update(['status' => 'DISMISSED']);
            $db->exec("INSERT INTO form_instances_index (definition_id, mongo_instance_id, system_id, column_id, status, created_by) VALUES (?, 'x2', ?, ?, 'submitted', 1)", [end($had), $this->sys, $col]);
            $this->assertSame(['FAILED', 1], [$undo()->status, $open()->count()]);
            $open()->update(['status' => 'DISMISSED']);
            $rb = $undo();
        }
        $this->assertSame('SUCCEEDED', $rb->status, json_encode($rb->result, JSON_UNESCAPED_UNICODE));
        $this->same($before, '撤回以后');
        $now = $defs();
        $this->assertSame($had, array_slice($now, 0, -1), '写错的那版也留着');
        $kept = json_decode((string) DB::table('ins_task_steps')->where('task_id', $rb->id)->where('step_key', 'put_right:'.$col)->value('detail_json'), true);
        $this->assertSame(['form', $col, end($had), end($now), $had[count($had) - 2]], [$kept['healed'], $kept['col'], $kept['before']['definition_id'], $kept['after']['definition_id'], $kept['after']['copied_from']], '留了记录');
        $this->assertStringContainsString('「单表甲」被上次升级写错过', implode('|', DB::table('installer_task_logs')->where('task_id', $rb->id)->pluck('msg')->all()));
        if ($back) {
            // 照记录能退回：又变成写错的那一版；恢复以后填过数据的不退
            $db->exec("INSERT INTO form_instances_index (definition_id, mongo_instance_id, system_id, column_id, status, created_by) VALUES (?, 'x3', ?, ?, 'submitted', 1)", [end($now), $this->sys, $col]);
            $this->artisan('installer:undo-heal', ['task' => $rb->id, '--apply' => true])->assertExitCode(1);
            $this->assertSame($now, $defs());
            $db->exec("DELETE FROM form_instances_index WHERE mongo_instance_id = 'x3'");
            $this->artisan('installer:undo-heal', ['task' => $rb->id, '--apply' => true])->assertExitCode(0);
            $this->assertCount(count($now) + 1, $defs());
            $title = fn (): string => (string) \App\Market\Support\MixedUpColumns::before($this->tenants, self::TGT, $this->sys, $col, PHP_INT_MAX)[1]['formSchema']['title'];
            $this->assertSame('单表乙', $title());
            $this->artisan('installer:undo-heal', ['task' => $rb->id, '--apply' => true])->assertExitCode(0);
            $this->assertCount(count($now) + 1, $defs(), '不重复退');

            return;
        }
        $up = $this->push($v4, $mode, 100);
        $this->assertSame('SUCCEEDED', $up->status, json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->same($before, '再升以后');
        $this->assertCount($n + 1, $this->cols());
        $this->assertContains('单表乙', $this->cols());
        $this->assertSame($used ? 2 : 0, (int) $db->first('SELECT COUNT(*) AS n FROM form_instances_index WHERE column_id = ?', [$col])['n'], '客户填的一条不少，还在原来那张表单里');
    }

    public static function mixed(): array
    {
        return ['托管·恢复后再退' => ['MANAGED', false, false, true], '副本·恢复后再退' => ['COPY', false, false, true], '托管' => ['MANAGED', false, false], '副本' => ['COPY', false, false], '托管·过了七天' => ['MANAGED', true, false], '副本·过了七天' => ['COPY', true, false], '副本·已经填过数据' => ['COPY', false, true]];
    }

    /** 把刚升好的改成老程序会弄出来的样子：新表单的设计写在老表单上，新栏目没有，登记里两个都指着老表单 */
    private function asIfWrittenOver(int $col, string $new, bool $used): void
    {
        $db = $this->tenants->db(self::TGT);
        $mine = (int) array_search($new, $this->cols(), true);
        $db->exec('UPDATE form_designer_definitions SET column_id = ? WHERE column_id = ?', [$col, $mine]);
        $def = (int) $db->first('SELECT MAX(id) AS id FROM form_designer_definitions WHERE column_id = ?', [$col])['id'];
        $db->exec('DELETE FROM form_publish WHERE column_id = ?', [$mine]);
        $db->exec('UPDATE form_publish SET definition_id = ? WHERE column_id = ?', [$def, $col]);
        $db->exec('DELETE FROM system_columns WHERE id = ?', [$mine]);
        if ($used) {
            $db->exec("INSERT INTO form_instances_index (definition_id, mongo_instance_id, system_id, column_id, status, created_by) VALUES (?, 'x1', ?, ?, 'submitted', 1)", [$def, $this->sys, $col]);
        }
        foreach (DB::table('ins_objects')->where('installation_id', $this->inst)->get() as $o) {
            $p = (string) $o->platform_id;
            if (preg_match('/^(\w+):'.$mine.'$/', $p, $m)) {
                DB::table('ins_objects')->where('id', $o->id)->update(['platform_id' => $m[1].':'.$col]);
            }
        }
        $s = DB::table('ins_snapshots')->where('installation_id', $this->inst)->orderByDesc('id')->first();
        $j = array_map(static fn ($e) => (int) ($e['col'] ?? 0) === $mine ? ['col' => $col] + $e : $e, json_decode($s->journal_json, true));
        DB::table('ins_snapshots')->where('id', $s->id)->update(['journal_json' => json_encode($j, JSON_UNESCAPED_UNICODE)]);
    }

    /** 还没换上修法的环境先在上架时拦：累计新加两个就拦；默认不拦 */
    public function test_release_check_stops_two_new_columns_when_turned_on(): void
    {
        [$u1] = $this->release('1.0.0');
        $this->formOnly('甲');
        [$u2] = $this->release('2.0.0');
        $this->formOnly('乙');
        [$u3] = $this->release('3.0.0');
        $drill = function (string $a, string $b): array {
            $this->run_('upgrade_drill', 0, ['previous_sha256' => $a, 'package_sha256' => $b, 'sandbox_company_id' => self::SBX]);
            $all = $this->market->ofType('drill.done');

            return end($all)['data'];
        };
        $this->assertTrue($drill($u1, $u3)['passed'], '默认不拦');
        config(['installer_market.upgrade_new_columns_max' => 1]);
        $d = $drill($u2, $u3);
        $this->assertFalse($d['passed'], '这一版只加一个，但从第一版算起已经两个');
        $this->assertStringContainsString('一共新加了 2 个栏目（「单表甲」、「单表乙」）', $d['summary']);
    }

    /** 第一版之后只加了一个，放行 */
    public function test_release_check_lets_one_new_column_through(): void
    {
        [$u1] = $this->release('1.0.0');
        $this->formOnly('甲');
        [$u2] = $this->release('2.0.0');
        config(['installer_market.upgrade_new_columns_max' => 1]);
        $this->run_('upgrade_drill', 0, ['previous_sha256' => $u1, 'package_sha256' => $u2, 'sandbox_company_id' => self::SBX]);
        $this->assertTrue($this->market->ofType('drill.done')[0]['data']['passed']);
    }

    /** 客户、市场、任务记录里都看不到程序原文和内部地址 */
    public function test_customers_never_see_raw_errors(): void
    {
        $this->install('COPY');
        $this->batch('甲');
        [, $sha] = $this->release('2.0.0');
        $w = $this->stub();
        $w->failDefinition = 1;
        $w->failWith = '服务不可达：cURL error 7: Failed to connect to 127.0.0.1 port 21809 after 0 ms: Couldn\'t connect to server (see https://curl.se/libcurl/c/libcurl-errors.html) for http://127.0.0.1:21809/api/v1/forms/designer/definitions';
        $up = $this->push($sha, 'COPY', 80);
        $this->assertSame('FAILED', $up->status);
        $this->assertStringContainsString('连不上表单服务，请稍后再试。处理好以后', $up->result['message']);
        $seen = json_encode([$up->result, DB::table('installer_task_logs')->where('task_id', $up->id)->pluck('msg'), DB::table('ins_task_steps')->where('task_id', $up->id)->pluck('detail_json'), $this->market->ofType('installation.failed')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (['cURL', '127.0.0.1', '21809', 'http://', 'https://'] as $x) {
            $this->assertStringNotContainsString($x, $seen);
        }
    }

    public function test_plain_words(): void
    {
        $c = 'cURL error 28: Operation timed out after 30001 milliseconds (see https://curl.se/libcurl/c/libcurl-errors.html) for http://10.0.0.8:8093/api/v1/system-apps/3/columns';
        foreach ([
            '服务不可达：'.$c => '连不上系统服务，请稍后再试',
            'market-service 连不上：'.$c.'。然后' => '连不上系统服务，请稍后再试。然后',
            '原因：Server Error。处理好' => '原因：服务临时出错，请稍后再试。处理好',
            'SQLSTATE[23000]: Integrity constraint violation: 1062 (SQL: insert into `x`)' => '数据没有存成，请稍后再试',
            'App\\Foo::bar(): Argument #1 must be int' => '程序出错，平台会处理',
            '「安全看板」的可见名单里有 1 位已冻结的员工' => '「安全看板」的可见名单里有 1 位已冻结的员工',
            '单据服务没有响应' => '单据服务没有响应',
            'AI 小工具（编号 13）的「说明」里像是带了密钥或密码。请删掉，改完任务说明要先发布，再来上架' => 'AI 小工具（编号 13）的「说明」里像是带了密钥或密码。请删掉，改完任务说明要先发布，再来上架',
            '看 https://www.example.com/help' => '看 https://www.example.com/help',
        ] as $in => $want) {
            $this->assertSame($want, PlainError::say($in));
        }
        $this->assertSame(['a' => ['连不上系统服务，请稍后再试', 5, null, true]], PlainError::deep(['a' => ['服务不可达：'.$c, 5, null, true]]));
    }

    private function stub(int $company = self::TGT): MeddledWriter
    {
        $w = new MeddledWriter(new EmulatedWriter($this->tenants->db($company), $this->tenants->docs($company), $company));
        $this->app->instance(WriterFactory::class, new class($this->tenants, $w) extends WriterFactory
        {
            public function __construct(FakeTenants $f, private readonly ProductionWriter $w)
            {
                parent::__construct($f);
            }

            public function make(int $companyId, int $operatorUserId): ProductionWriter
            {
                return $this->w;
            }
        });

        return $w;
    }
}
