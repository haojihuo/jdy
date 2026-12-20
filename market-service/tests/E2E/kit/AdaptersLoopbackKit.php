<?php

namespace Jdy2\TenantKit\Tests\Market;

use Jdy2\TenantKit\Adapters\AdapterRegistry;
use Jdy2\TenantKit\Adapters\AiTool;
use Jdy2\TenantKit\Adapters\DemoData;
use Jdy2\TenantKit\Adapters\Ports\AiToolPort;
use Jdy2\TenantKit\Adapters\Ports\DemoDataPort;
use Jdy2\TenantKit\Adapters\Ports\QrCodePort;
use Jdy2\TenantKit\Adapters\QrCode;
use Jdy2\TenantKit\Archive\Jdpkg;
use Jdy2\TenantKit\Portable\PackageInstaller;
use Jdy2\TenantKit\Portable\Portabilizer;
use Jdy2\TenantKit\Support\Canonical;
use Jdy2\TenantKit\Tests\Market\Support\MarketTestCase;
use Jdy2\TenantKit\Tests\Market\Support\MemoryAssets;

/**
 * MD 复验：AiTool / QrCode / DemoData 三个适配器的回环（源企业导出 → 打包 / 读包 → 装进目标企业 → 从目标企业再导出 → 逐对象 Canonical 哈希相等）+ 回滚撤干净。
 * **kit 层，端口是内存替身**（ai-service / qrstudio / forms 实例口在 /tmp 环境里没有真实对端：ai 与 qrstudio 不在本轮整套环境里起）。
 * 放在 market-service/tests/E2E/kit/（MD 白名单），用 kit 的市场测试引导跑：
 *   cd <kit> && vendor/bin/phpunit --bootstrap tests/Market/bootstrap.php tests/…/AdaptersLoopbackKit.php（文件名不以 Test.php 结尾：market 自己的 phpunit 收 tests/ 时不会误收）
 */
final class AdaptersLoopbackKit extends MarketTestCase
{
    private function ai(): AiToolPort
    {
        return new class implements AiToolPort
        {
            public array $tools = [];

            public int $next = 40;

            public function exportTool(int $toolId): ?array
            {
                return $this->tools[$toolId] ?? null;
            }

            public function importTool(array $tool, array $options): int
            {
                $id = ++$this->next;
                $this->tools[$id] = ['id' => $id] + $tool + ['_opt' => $options];

                return $id;
            }

            public function deleteTool(int $toolId): void
            {
                unset($this->tools[$toolId]);
            }
        };
    }

    private function qr(): QrCodePort
    {
        return new class implements QrCodePort
        {
            public array $configs = [];

            public int $next = 60;

            public function listConfigs(int $systemId): array
            {
                return array_values(array_filter($this->configs, static fn ($c) => (int) $c['system_id'] === $systemId));
            }

            public function createConfig(array $config): int
            {
                $id = ++$this->next;
                $this->configs[$id] = ['id' => $id, 'status' => 'enabled'] + $config;

                return $id;
            }

            public function setEnabled(int $id, bool $enabled): void
            {
                $this->configs[$id]['status'] = $enabled ? 'enabled' : 'disabled';
            }

            public function deleteConfig(int $id): void
            {
                unset($this->configs[$id]);
            }
        };
    }

    private function demo(): DemoDataPort
    {
        return new class implements DemoDataPort
        {
            public array $rows = [];

            public function listInstances(int $systemId, int $columnId, int $limit): array
            {
                return array_slice(array_values(array_filter($this->rows, static fn ($r) => $r['sys'] === $systemId && $r['col'] === $columnId)), 0, $limit);
            }

            public function createInstance(int $systemId, int $columnId, int $definitionId, array $rootValues, array $subformValues): string
            {
                $id = 'm'.(count($this->rows) + 1);
                $this->rows[$id] = ['sys' => $systemId, 'col' => $columnId, 'def' => $definitionId, 'root_values' => $rootValues, 'subform_values' => $subformValues];

                return $id;
            }

            public function deleteInstance(int $systemId, int $columnId, string $mongoInstanceId): void
            {
                unset($this->rows[$mongoInstanceId]);
            }
        };
    }

    public function test_ai_qr_demo_round_trip_and_rollback(): void
    {
        $app = $this->ids['app'];
        $h = $this->ids['hazard'];
        [$sAi, $sQr, $sDemo] = [$this->ai(), $this->qr(), $this->demo()];
        $sAi->tools[41] = ['id' => 41, 'name' => '隐患摘要', 'reads' => ['title'], 'writes' => ['summary'], 'prompt' => '用一句话概括隐患', 'max_points' => 5];
        $sQr->configs[61] = ['id' => 61, 'name' => '隐患登记码', 'purpose' => 'create', 'system_id' => $app, 'source_form_id' => $h, 'status' => 'enabled', 'style' => ['size' => 200]];
        $sQr->configs[62] = ['id' => 62, 'name' => '单条查看码', 'purpose' => 'view_single', 'system_id' => $app, 'source_form_id' => $h, 'status' => 'enabled'];
        $sDemo->rows['s1'] = ['sys' => $app, 'col' => $h, 'root_values' => ['title' => '示例隐患 A', 'level' => '一般'], 'subform_values' => []];
        $sDemo->rows['s2'] = ['sys' => $app, 'col' => $h, 'root_values' => ['title' => '示例隐患 B', 'level' => '重大'], 'subform_values' => []];
        $reg = fn ($a, $q, $d) => new AdapterRegistry([new AiTool($a), new QrCode($q), new DemoData($d, new MemoryAssets())]);

        ['package' => $pkg1, 'report' => $rep] = $this->exportSource(['adapter_options' => ['ai_tools' => [41], 'demo_forms' => ['col:'.$h]]], $reg($sAi, $sQr, $sDemo)->all());
        $this->assertFalse($rep->hasErrors(), json_encode($rep->toArray(), JSON_UNESCAPED_UNICODE));
        foreach (['ai_tool' => 1, 'qrcode' => 1, 'demo' => 1] as $t => $n) {
            $this->assertCount($n, $pkg1->ofType($t), $t.'（「查看单条」二维码不随包走）');
        }
        $pkgR = Jdpkg::read(Jdpkg::write($pkg1))['package'];

        [$tdb, $tdocs, $tw] = $this->tenant(22);
        $tw->createApp('占位');
        [$tAi, $tQr, $tDemo] = [$this->ai(), $this->qr(), $this->demo()];
        $installer = new PackageInstaller($reg($tAi, $tQr, $tDemo), new MemoryAssets());
        $res = $installer->install($pkgR, $tw, ['target' => 'new_system', 'bindings' => $this->bindings(), 'tag' => 'mk9', 'license_id' => 7]);
        $this->assertSame('succeeded', $res['status'], json_encode($res['errors'], JSON_UNESCAPED_UNICODE));
        $sys = (int) $res['system_id'];
        $this->assertCount(1, $tAi->tools);
        $this->assertSame('market', array_values($tAi->tools)[0]['_opt']['source'], 'AI 小工具按市场来源导入（带授权号）');
        $this->assertCount(1, $tQr->configs);
        $this->assertSame($sys, (int) array_values($tQr->configs)[0]['system_id'], '二维码绑到目标系统');
        $this->assertCount(2, $tDemo->rows);

        // 从目标企业再导出，逐对象比 Canonical 哈希
        $tCol = (int) array_values($tDemo->rows)[0]['col'];
        foreach ($tAi->tools as $id => $t) {
            unset($tAi->tools[$id]['_opt']);
        }
        $pkg2 = (new Portabilizer(new MemoryAssets()))->export($this->read($tdb, $tdocs, $sys), [
            'roles' => [['key' => 'role:director', 'name' => '安全总监', 'members' => [7]], ['key' => 'role:safety', 'name' => '安全员', 'members' => [8]]],
            'previous_keys' => $res['installed_keys'], 'package' => $pkg1->manifest['package'],
            'adapter_options' => ['ai_tools' => array_keys($tAi->tools), 'demo_forms' => ['col:'.$tCol]],
        ], $reg($tAi, $tQr, $tDemo)->all())['package'];
        $diff = [];
        foreach (['ai_tool', 'qrcode', 'demo'] as $t) {
            foreach (array_unique(array_merge(array_keys($pkg1->ofType($t)), array_keys($pkg2->ofType($t)))) as $k) {
                if ($pkg1->hashOf($k) !== $pkg2->hashOf($k)) {
                    $diff[$k] = Canonical::json($pkg1->get($k)['data'] ?? null).' <> '.Canonical::json($pkg2->get($k)['data'] ?? null);
                }
            }
        }
        $this->assertSame([], $diff, '适配器对象回环 Canonical 哈希不等');

        $rb = $installer->rollback($res['journal'], $tw);
        $this->assertTrue($rb['ok'], json_encode($rb, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $tAi->tools);
        $this->assertSame([], $tQr->configs);
        $this->assertSame([], $tDemo->rows);
    }
}
