<?php

namespace App\Market\Tests;

use App\Market\Ports\PortFactory;
use App\Market\Support\MarketClient;
use App\Market\Support\SandboxRegistry;
use App\Market\Tests\Support\FakeMarket;
use App\Market\Tests\Support\FakePorts;
use App\Market\Tests\Support\FakeSandboxes;
use App\Market\Tests\Support\ScriptedWriters;
use App\Models\Task;
use App\Tenant\TenantConnections;
use App\Tenant\WriterFactory;
use Jdy2\TenantKit\Archive\Signer;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Tests\Support\EmulatedWriter;
use Jdy2\TenantKit\Tests\Support\Fixture;
use Tests\Support\FakeTenants;
use Tests\TestCase;

/**
 * 市场安装器测试底座：源企业 11（kit Fixture「安全管理」+ 数据流 + 消息 + 单据转换 + 一个按部门发送的消息），
 * 目标企业 22（先建一个占位系统，id 与源错开；有 org_dept 部门 501 / 502），审核沙箱 900（登记在册）。
 * 租户库 = SQLite 内存，生产写口 = EmulatedWriter，各服务 = kit 内存替身，market = FakeMarket。
 */
abstract class MarketTestBase extends TestCase
{
    protected const SRC = 11;

    protected const TGT = 22;

    protected const SBX = 900;

    protected FakeTenants $tenants;

    protected ScriptedWriters $writers;

    protected FakePorts $ports;

    protected FakeMarket $market;

    protected FakeSandboxes $sandboxes;

    protected array $ids;

    protected string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/jdy2-mi-test-'.getmypid().'-'.bin2hex(random_bytes(3));
        mkdir($this->dir, 0700, true);
        Signer::generateKeyFiles($this->dir.'/sign.key', $this->dir.'/sign.pub');
        config([
            'installer_market.token' => 'test-market-token',
            'installer_market.market.token' => 'test-market-internal',
            'installer_market.sign.key_id' => 'ktest',
            'installer_market.sign.key_path' => $this->dir.'/sign.key',
            'installer_market.package_dir' => $this->dir.'/packages',
            'installer_market.export_dir' => $this->dir.'/exports',
            'installer_market.snapshot_dir' => $this->dir.'/snapshots',
            'installer_market.review_sandbox.origin_company_id' => self::SRC,
        ]);
        $this->tenants = new FakeTenants();
        $this->writers = new ScriptedWriters($this->tenants);
        $this->ports = new FakePorts();
        $this->ports->tenants = $this->tenants;
        $this->market = new FakeMarket();
        $this->sandboxes = new FakeSandboxes();
        $this->sandboxes->registered[self::SBX] = true;
        $this->app->instance(TenantConnections::class, $this->tenants);
        $this->app->instance(WriterFactory::class, $this->writers);
        $this->app->instance(PortFactory::class, $this->ports);
        $this->app->instance(MarketClient::class, $this->market);
        $this->app->instance(SandboxRegistry::class, $this->sandboxes);

        $this->ids = Fixture::seed($this->emu(self::SRC), $this->tenants->db(self::SRC));
        // kit Fixture 的看板组件没写 style（MarketLinter 判 error）：按上架要求补上，构建才是 OK
        $w = $this->emu(self::SRC);
        $app = $this->ids['app'];
        $h = $this->ids['hazard'];
        $dash = $w->createPageDefinition($app, $this->ids['board'], 'dashboard', ['pageId' => 'dashboard_'.$this->ids['board'], 'widgets' => [['id' => 'w1', 'type' => 'stat', 'style' => ['w' => 4],
            'dataSource' => ['sourceType' => 'form', 'sourceId' => $h, 'systemId' => $app, 'columnId' => $h], 'dataBinding' => ['value' => ['fieldId' => 'fld_5']]]]]);
        $w->publishPage($app, $this->ids['board'], $dash, null);
        $this->seedAdapters();
        $this->emu(self::TGT)->createApp('客户自己的占位系统');
        $tdb = $this->tenants->db(self::TGT);
        $tdb->exec('CREATE TABLE org_dept (id INTEGER PRIMARY KEY, name TEXT, parent_id INTEGER, path TEXT, deleted_at TEXT)');
        $tdb->exec("INSERT INTO org_dept (id, name, parent_id, path) VALUES (501, '安环部', 0, '/501/'), (502, '生产部', 0, '/502/')");
        $tdb->exec('CREATE TABLE iam_user (id INTEGER PRIMARY KEY, company_id INTEGER, user_id INTEGER, permission_level TEXT, employment_status INTEGER, deleted_at TEXT)');
        $tdb->exec("INSERT INTO iam_user (id, company_id, user_id, permission_level, employment_status) VALUES (1, 22, 900, 'super_admin', 1), (2, 22, 4321, 'super_admin', 1), (3, 22, 4400, 'admin', 1)");
    }

    protected function tearDown(): void
    {
        $rm = function (string $d) use (&$rm): void {
            foreach (glob($d.'/{,.}*', GLOB_BRACE) ?: [] as $f) {
                if (in_array(basename($f), ['.', '..'], true)) {
                    continue;
                }
                is_dir($f) ? $rm($f) : @unlink($f);
            }
            @rmdir($d);
        };
        $rm($this->dir);
        parent::tearDown();
    }

    private function seedAdapters(): void
    {
        $app = $this->ids['app'];
        $h = $this->ids['hazard'];
        $df = $this->ports->df(self::SRC);
        $df->registerDataset($app, $h, '隐患登记', '隐患登记', ['level', 'cost']);
        $df->flows[31] = ['id' => 31, 'flow_name' => '隐患汇总', '_sys' => $app, 'schedule' => ['is_enabled' => true, 'preset_key' => 'hourly'],
            'nodes' => [
                ['id' => 1, 'client_id' => 'in1', 'type' => 'input', 'name' => '输入', 'config' => ['dataset_code' => 'cube_'.$app.'_'.$h, 'select_field_codes' => ['level', 'cost']]],
                ['id' => 2, 'client_id' => 'agg', 'type' => 'aggregate', 'name' => '汇总', 'config' => ['group_by' => ['level'], 'metrics' => [['field' => 'cost', 'fn' => 'sum', 'alias' => '费用合计']]]],
                ['id' => 3, 'client_id' => 'out', 'type' => 'output', 'name' => '输出', 'config' => []],
            ],
            'edges' => [['from_node_id' => 1, 'to_node_id' => 2], ['from_node_id' => 2, 'to_node_id' => 3]]];
        $df->publishFlow($app, 31);
        $rules = $this->ports->rulesOf(self::SRC);
        // 消息：发给成员 3（安全员角色）+ 部门 41（→ 部门占位 dept:d1）+ 表单里的整改人字段
        $rules->messages[5] = ['id' => 5, 'systemid' => $app, 'projectid' => $h, 'title' => '隐患提醒', 'status' => '启用', 'content' => '请及时处理隐患',
            'sendtype' => '安全管理 / 隐患登记::__meta='.rawurlencode((string) json_encode(['systemId' => $app, 'columnId' => $h, 'trigger' => 'submit'], JSON_UNESCAPED_UNICODE)),
            'sendmanids' => 'm:3,d:41,f:rectifier'];
        $rules->rules[9] = ['id' => 9, 'name' => '隐患转区域', 'status' => 'enabled', 'source_system_id' => $app, 'source_column_id' => $h, 'target_system_id' => $app, 'target_column_id' => $this->ids['area'],
            'config' => ['mappings' => [['source_field' => 'title', 'target_field' => 'area_name']], 'conditions' => [['field' => 'level', 'op' => 'eq', 'value' => '重大']]]];
    }

    protected function emu(int $cid): EmulatedWriter
    {
        return new EmulatedWriter($this->tenants->db($cid), $this->tenants->docs($cid), $cid);
    }

    protected function read(int $cid, int $app): LogicalPackage
    {
        return (new TenantReader($this->tenants->db($cid), $this->tenants->docs($cid)))->read([$app]);
    }

    protected function h(): array
    {
        return ['X-Installer-Internal-Token' => 'test-market-token', 'X-Service-Name' => 'market-service'];
    }

    protected function roles(): array
    {
        return [['key' => 'role:director', 'name' => '安全总监', 'members' => [2]], ['key' => 'role:safety', 'name' => '安全员', 'members' => [3]]];
    }

    protected function bindings(): array
    {
        return ['role:director' => [['id' => 7, 'name' => '王五']], 'role:safety' => [['id' => 8, 'name' => '赵六']]];
    }

    /** 建市场任务（经市场口），返回任务号 */
    protected function task(string $type, int $company, array $payload, array $extra = [], int $expect = 201): string
    {
        $r = $this->postJson('/api/v1/internal/installer/market/tasks', ['task_type' => $type, 'company_id' => $company, 'payload' => $payload,
            'idempotency_key' => $extra['idempotency_key'] ?? $type.':'.bin2hex(random_bytes(6))] + $extra, $this->h());
        $r->assertStatus($expect);

        return (string) $r->json('data.task_id');
    }

    protected function work(): void
    {
        $this->artisan('installer:work')->assertExitCode(0);
    }

    protected function run_(string $type, int $company, array $payload, array $extra = []): Task
    {
        $id = $this->task($type, $company, $payload, $extra);
        $this->work();

        return Task::query()->findOrFail((int) $id);
    }

    /** 打包 → 机审 → 签名，返回 [未签名 sha, 签名 sha, 构建号] */
    protected function release(string $version = '1.0.0', array $extra = []): array
    {
        $t = $this->run_('package_export', self::SRC, ['system_id' => $this->ids['app'], 'kind' => 'system', 'roles' => $this->roles(),
            'package' => ['id' => 'pkg_safety', 'name' => '安全隐患管理', 'version' => $version, 'publisher' => ['partner_id' => 0, 'name' => '平台'], 'built_at' => '2026-12-07T00:00:00Z'],
            'dept_names' => [41 => ['name' => '安全管理部门', 'hint' => '负责隐患处理的部门']]] + $extra);
        $this->assertSame('SUCCEEDED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $sha = (string) $t->result['package_sha256'];
        $s = $this->run_('package_sign', 0, ['package_sha256' => $sha, 'review_id' => 'rv1']);
        $this->assertSame('SUCCEEDED', $s->status, json_encode($s->result, JSON_UNESCAPED_UNICODE));

        return [$sha, (string) $s->result['package_sha256'], (string) $t->result['build_id']];
    }

    protected function installSigned(string $signed, int $license = 5, array $payload = [], string $mode = 'COPY'): Task
    {
        $tok = $this->market->issue('tok-'.$license.'-'.bin2hex(random_bytes(3)), self::TGT, $license, $signed, $mode);

        return $this->run_('install', self::TGT, $payload + ['install_token' => $tok, 'target' => ['kind' => 'new_system'], 'bindings' => $this->bindings(), 'operator_id' => 0],
            ['license_id' => $license, 'package_sha256' => $signed, 'version_id' => 9]);
    }
}
