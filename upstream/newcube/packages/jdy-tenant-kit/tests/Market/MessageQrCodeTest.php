<?php

namespace Jdy2\TenantKit\Tests\Market;

use Jdy2\TenantKit\Adapters\AdapterRegistry;
use Jdy2\TenantKit\Adapters\Message;
use Jdy2\TenantKit\Adapters\Ports\QrCodePort;
use Jdy2\TenantKit\Adapters\QrCode;
use Jdy2\TenantKit\Portable\ExportScope;
use Jdy2\TenantKit\Portable\PackageInstaller;
use Jdy2\TenantKit\Tests\Market\Support\MarketTestCase;
use Jdy2\TenantKit\Tests\Market\Support\MemoryAssets;
use Jdy2\TenantKit\Tests\Market\Support\MemoryRules;

/** MG 对齐追加（MG.md §6）：sendmanids 三种现网格式、d: 部门；二维码跳过「查看单条」。 */
final class MessageQrCodeTest extends MarketTestCase
{
    public function test_split_and_join_all_three_formats(): void
    {
        $plain = Message::splitSendmen('11,12');
        $this->assertSame(['format' => 'plain', 'members' => [11, 12], 'dept_ids' => [], 'fields' => []], $plain);
        $this->assertSame('11,12', Message::joinSendmen($plain));

        $grouped = Message::splitSendmen('m:11,12;d:3;f:rectifier,owner');
        $this->assertSame(['format' => 'grouped', 'members' => [11, 12], 'dept_ids' => [3], 'fields' => ['f:rectifier', 'f:owner']], $grouped);
        $this->assertSame('m:11,12;d:3;f:rectifier,owner', Message::joinSendmen($grouped));

        $kit = Message::splitSendmen('m:11,m:12,d:3,f:x');
        $this->assertSame(['format' => 'kit', 'members' => [11, 12], 'dept_ids' => [3], 'fields' => ['f:x']], $kit);
        $this->assertSame('m:11,m:12,d:3,f:x', Message::joinSendmen($kit));

        $this->assertSame(['format' => 'plain', 'members' => [], 'dept_ids' => [], 'fields' => []], Message::splitSendmen(''));
        // 角色展开后的成员是 {id, name}
        $this->assertSame('m:7,8;f:x', Message::joinSendmen(['format' => 'grouped', 'members' => [['id' => 7, 'name' => 'a'], ['id' => '8', 'name' => 'b']], 'dept_ids' => [], 'fields' => ['f:x']]));
    }

    private function seedMessage(string $sendmanids): MemoryRules
    {
        $r = new MemoryRules();
        $r->messages[5] = ['id' => 5, 'systemid' => $this->ids['app'], 'projectid' => $this->ids['hazard'], 'title' => '隐患提醒', 'status' => '启用', 'content' => '请处理', 'sendtype' => '安全管理 / 隐患登记', 'sendmanids' => $sendmanids];

        return $r;
    }

    public function test_grouped_format_with_departments_export_and_install(): void
    {
        $src = $this->seedMessage('m:2,3;d:9;f:rectifier');
        ['package' => $pkg, 'report' => $rep] = $this->exportSource([], [new Message($src)]);
        $this->assertFalse($rep->hasErrors(), json_encode($rep->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($rep->ofCode('DEPARTMENT_CLEARED'), '部门跨企业不能映射：上架包清空并提示');
        $msg = array_values($pkg->ofType('message'))[0]['data']['sendmanids'];
        $this->assertSame('grouped', $msg['format']);
        $this->assertSame([], $msg['dept_ids']);
        $this->assertSame(['f:rectifier'], $msg['fields'], 'd: 不再被当成字段');
        $this->assertSame([['$role' => 'role:director', 'as' => 'int'], ['$role' => 'role:safety', 'as' => 'int']], $msg['members'], '成员号一个不漏');

        // mirror（升级时导出客户现状）原样保留部门
        $mirror = $this->exportSource(['mode' => ExportScope::MIRROR], [new Message($src)])['package'];
        $this->assertSame([9], array_values($mirror->ofType('message'))[0]['data']['sendmanids']['dept_ids']);

        [, , $tw] = $this->tenant(22);
        $tgt = new MemoryRules();
        $res = (new PackageInstaller(new AdapterRegistry([new Message($tgt)]), new MemoryAssets()))->install($pkg, $tw, ['target' => 'new_system', 'bindings' => $this->bindings(), 'tag' => 'mk5']);
        $this->assertSame('succeeded', $res['status'], json_encode($res['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertSame('m:7,8;f:rectifier', array_values($tgt->messages)[0]['sendmanids'], '按原格式拼回，成员换成目标企业绑定');
    }

    public function test_plain_format_round_trips(): void
    {
        $pkg = $this->exportSource([], [new Message($this->seedMessage('2,3'))])['package'];
        [, , $tw] = $this->tenant(22);
        $tgt = new MemoryRules();
        (new PackageInstaller(new AdapterRegistry([new Message($tgt)]), new MemoryAssets()))->install($pkg, $tw, ['target' => 'new_system', 'bindings' => $this->bindings(), 'tag' => 'mk6']);
        $this->assertSame('7,8', array_values($tgt->messages)[0]['sendmanids']);
    }

    public function test_qrcode_export_skips_view_single(): void
    {
        $app = $this->ids['app'];
        $h = $this->ids['hazard'];
        $port = new class($app, $h) implements QrCodePort {
            public array $created = [];

            public function __construct(private int $app, private int $h) {}

            public function listConfigs(int $systemId): array
            {
                return [
                    ['id' => 1, 'name' => '隐患上报码', 'purpose' => 'submit', 'source_system_id' => $this->app, 'source_form_id' => $this->h, 'status' => 'enabled'],
                    ['id' => 2, 'name' => '某条隐患', 'purpose' => 'view_single', 'source_system_id' => $this->app, 'source_form_id' => $this->h, 'target_record' => 'abc', 'status' => 'enabled'],
                ];
            }

            public function createConfig(array $config): int
            {
                if (($config['purpose'] ?? '') === 'view_single') {
                    throw new \RuntimeException('422');
                }
                $this->created[] = $config;

                return 100 + count($this->created);
            }

            public function setEnabled(int $id, bool $enabled): void {}

            public function deleteConfig(int $id): void {}
        };
        ['package' => $pkg, 'report' => $rep] = $this->exportSource([], [new QrCode($port)]);
        $qrs = $pkg->ofType('qrcode');
        $this->assertCount(1, $qrs);
        $this->assertSame('submit', array_values($qrs)[0]['data']['purpose']);
        $this->assertNotEmpty($rep->ofCode('QR_VIEW_SINGLE_SKIPPED'));

        [, , $tw] = $this->tenant(22);
        $res = (new PackageInstaller(new AdapterRegistry([new QrCode($port)]), new MemoryAssets()))->install($pkg, $tw, ['target' => 'new_system', 'bindings' => $this->bindings(), 'tag' => 'mk7']);
        $this->assertSame('succeeded', $res['status'], json_encode($res['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertCount(1, $port->created);
    }
}
