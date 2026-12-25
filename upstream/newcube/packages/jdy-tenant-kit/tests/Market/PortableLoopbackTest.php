<?php

namespace Jdy2\TenantKit\Tests\Market;

use Jdy2\TenantKit\Adapters\AdapterRegistry;
use Jdy2\TenantKit\Archive\Jdpkg;
use Jdy2\TenantKit\Archive\Signer;
use Jdy2\TenantKit\Portable\PackageInstaller;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\Portabilizer;
use Jdy2\TenantKit\Support\Canonical;
use Jdy2\TenantKit\Tests\Market\Support\MarketTestCase;
use Jdy2\TenantKit\Tests\Market\Support\MemoryAssets;

/**
 * 质量闸门 1（M3 §3.6 G5）：导出 → 打包签名 → 读包验签 → 装进一个全新的企业 → 再导出，得到同一份包（对象哈希逐个相等、contentHash 相等）。
 */
final class PortableLoopbackTest extends MarketTestCase
{
    private string $keyDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyDir = sys_get_temp_dir().'/mk-keys-'.bin2hex(random_bytes(4));
        mkdir($this->keyDir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->keyDir.'/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->keyDir);
    }

    public function test_export_install_reexport_is_identical(): void
    {
        ['package' => $pkg1, 'report' => $report] = $this->exportSource();
        $this->assertFalse($report->hasErrors(), json_encode($report->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertSame('system', $pkg1->kind());
        $this->assertTrue($pkg1->has('sys'));
        $this->assertNotEmpty($pkg1->ofType('form'));
        $this->assertNotEmpty($pkg1->ofType('approval'));
        $this->assertNotEmpty($pkg1->ofType('print'));
        $this->assertNotEmpty($pkg1->ofType('page'));
        $this->assertNotEmpty($pkg1->ofType('publish_scope'));

        // 源企业 id 泄漏另见 SecurityScannersTest（Fixture 的 id 太小，这里不做文本匹配）
        $this->assertStringNotContainsString('"systemId":'.$this->ids['app'], Canonical::json(array_map(static fn ($o) => $o['data'], $pkg1->objects)));

        // 打包、签名、读包验签
        $pub = Signer::generateKeyFiles($this->keyDir.'/sk', $this->keyDir.'/pk');
        $zip = Jdpkg::sign(Jdpkg::write($pkg1), new Signer('k1', $this->keyDir.'/sk'));
        $read = Jdpkg::read($zip, ['k1' => $pub]);
        $this->assertTrue($read['signed']);
        $pkgR = $read['package'];
        $this->assertSame($pkg1->hashes(), $pkgR->hashes());
        $this->assertSame($pkg1->contentHash(), $pkgR->contentHash());
        $this->assertSame(Jdpkg::write($pkg1), Jdpkg::write($pkgR), '同一份包写两次字节一致（确定性打包）');

        // 装进全新企业
        [$tdb, $tdocs, $tw] = $this->tenant(22);
        $tw->createApp('先占一个 id');
        $installer = new PackageInstaller(new AdapterRegistry(), new MemoryAssets());
        $res = $installer->install($pkgR, $tw, ['target' => 'new_system', 'bindings' => $this->bindings(), 'tag' => 'mk1']);
        $this->assertSame('succeeded', $res['status'], json_encode($res['errors'], JSON_UNESCAPED_UNICODE));
        $sys = $res['system_id'];
        $this->assertNotSame($this->ids['app'], $sys);
        foreach (array_keys($pkg1->objects) as $biz) {
            $this->assertArrayHasKey($biz, $res['installed_keys'], '装完缺 '.$biz);
        }

        // 再导出：角色按目标企业的绑定反推，业务键沿用 installedKeys
        $pkg2 = (new Portabilizer(new MemoryAssets()))->export($this->read($tdb, $tdocs, $sys), [
            'roles' => [['key' => 'role:director', 'name' => '安全总监', 'members' => [7]], ['key' => 'role:safety', 'name' => '安全员', 'members' => [8]]],
            'previous_keys' => $res['installed_keys'],
            'package' => $pkg1->manifest['package'],
        ])['package'];
        $this->assertSame([], $this->diff($pkg1, $pkg2));
        $this->assertSame($pkg1->contentHash(), $pkg2->contentHash());

        // 回滚：整个系统撤掉
        $rb = $installer->rollback($res['journal'], $tw);
        $this->assertTrue($rb['ok'], json_encode($rb, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $rb['incomplete']);
    }

    public function test_tampered_or_unsigned_package_is_rejected(): void
    {
        $pkg = $this->exportSource()['package'];
        $pub = Signer::generateKeyFiles($this->keyDir.'/sk', $this->keyDir.'/pk');
        $zip = Jdpkg::sign(Jdpkg::write($pkg), new Signer('k1', $this->keyDir.'/sk'));
        Signer::generateKeyFiles($this->keyDir.'/sk2', $this->keyDir.'/pk2');
        $other = Signer::publicKeyFromFile($this->keyDir.'/sk2');
        try {
            Jdpkg::read($zip, ['k1' => $other]);
            $this->fail('换了公钥还验过了');
        } catch (\Jdy2\TenantKit\Archive\ArchiveException $e) {
            $this->assertSame('SIGNATURE_INVALID', $e->reason);
        }
        $unsigned = Jdpkg::write($pkg);
        $this->assertFalse(Jdpkg::read($unsigned)['signed']);
        $this->expectException(\Jdy2\TenantKit\Archive\ArchiveException::class);
        Jdpkg::read($unsigned, ['k1' => $pub]);
    }

    /** @return array<string, string> 哈希不同的对象 → 两边 JSON（便于定位） */
    private function diff(PortablePackage $a, PortablePackage $b): array
    {
        $out = [];
        foreach (array_unique(array_merge(array_keys($a->objects), array_keys($b->objects))) as $k) {
            if ($a->hashOf($k) !== $b->hashOf($k)) {
                $out[$k] = "\n- ".Canonical::json($a->get($k)['data'] ?? null)."\n+ ".Canonical::json($b->get($k)['data'] ?? null)
                    ."\n  parent ".json_encode([$a->get($k)['parent'] ?? null, $b->get($k)['parent'] ?? null]);
            }
        }

        return $out;
    }
}
