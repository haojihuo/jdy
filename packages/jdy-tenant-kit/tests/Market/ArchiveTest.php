<?php

namespace Jdy2\TenantKit\Tests\Market;

use Jdy2\TenantKit\Archive\ArchiveException;
use Jdy2\TenantKit\Archive\Envelope;
use Jdy2\TenantKit\Archive\Jdpkg;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\Portabilizer;
use PHPUnit\Framework\TestCase;

/** jdpkg 读包安全：zip slip、软链、未声明文件、篡改、对象哈希、资产哈希；加密信封。 */
final class ArchiveTest extends TestCase
{
    private function pkg(): PortablePackage
    {
        $p = new PortablePackage(['format' => PortablePackage::FORMAT, 'package' => ['kind' => 'system', 'id' => 'p', 'version' => '1.0.0']]);
        $p->put('sys', 'system', '应用', null, ['name' => '应用']);
        $p->put('col:a', 'column', 'A', 'sys', ['name' => 'A', 'node_type' => 'form']);
        $sha = Portabilizer::addAsset($p, "\x89PNG fake", 'image/png', 'logo.png');
        $p->put('form:a', 'form', 'A', 'col:a', ['fieldSchema' => [], 'formSchema' => ['title' => 'A', 'logo' => ['$asset' => $sha]]], ['code_seq' => 0]);

        return $p;
    }

    /** 往 zip 里改 / 加一个文件（绕过 Jdpkg::write，模拟恶意包） */
    private function mutate(string $zipBytes, callable $fn): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mkz');
        file_put_contents($tmp, $zipBytes);
        $z = new \ZipArchive();
        $z->open($tmp);
        $fn($z);
        $z->close();
        $out = (string) file_get_contents($tmp);
        unlink($tmp);

        return $out;
    }

    private function reason(string $zip): string
    {
        try {
            Jdpkg::read($zip);
        } catch (ArchiveException $e) {
            return $e->reason;
        }

        return 'OK';
    }

    public function test_round_trip_keeps_assets(): void
    {
        $p = $this->pkg();
        $r = Jdpkg::read(Jdpkg::write($p))['package'];
        $this->assertSame($p->contentHash(), $r->contentHash());
        $this->assertSame($p->assets, $r->assets);
    }

    public function test_malicious_archives_are_rejected(): void
    {
        $zip = Jdpkg::write($this->pkg());
        $this->assertSame('ZIP_SLIP', $this->reason($this->mutate($zip, fn ($z) => $z->addFromString('../evil.json', '{}'))));
        $this->assertSame('ZIP_SLIP', $this->reason($this->mutate($zip, fn ($z) => $z->addFromString('/etc/x.json', '{}'))));
        $this->assertSame('ZIP_EXTENSION', $this->reason($this->mutate($zip, fn ($z) => $z->addFromString('run.php', '<?php'))));
        $this->assertSame('ZIP_SYMLINK', $this->reason($this->mutate($zip, function ($z) {
            $z->addFromString('forms/link.json', '/etc/passwd');
            $z->setExternalAttributesName('forms/link.json', \ZipArchive::OPSYS_UNIX, (0120777 << 16));
        })));
        $this->assertContains($this->reason($this->mutate($zip, fn ($z) => $z->addFromString('forms/extra.json', '{}'))), ['CHECKSUM_MISMATCH', 'STRUCTURE']);
        $this->assertSame('CHECKSUM_MISMATCH', $this->reason($this->mutate($zip, fn ($z) => $z->addFromString('system.json', '{"key":"sys","type":"system","name":"x","parent":null,"data":{"name":"改了"},"meta":{}}'))));
        $this->assertSame('ZIP_CORRUPT', $this->reason('not a zip'));
        $bomb = $this->mutate($zip, fn ($z) => $z->addFromString('assets/big.bin', str_repeat("\0", 5 * 1024 * 1024)));
        $this->assertSame('ZIP_BOMB', $this->reason($bomb));
    }

    public function test_object_hash_checked_even_with_recomputed_checksums(): void
    {
        $p = $this->pkg();
        $files = Jdpkg::files($p);
        $files['system.json'] = str_replace('应用', '被改', $files['system.json']);
        $zip = $this->rebuild($files);
        $this->assertSame('OBJECT_HASH_MISMATCH', $this->reason($zip));
    }

    public function test_envelope_seal_open_and_tamper(): void
    {
        $dir = sys_get_temp_dir().'/mk-env-'.bin2hex(random_bytes(3));
        mkdir($dir, 0700);
        $key = $dir.'/k';
        file_put_contents($key, base64_encode(random_bytes(32)));
        try {
            $sealed = Envelope::seal('包字节', $key, 'pkg_x@1.0.0');
            $this->assertTrue(Envelope::isSealed($sealed));
            $this->assertSame('包字节', Envelope::open($sealed, $key, 'pkg_x@1.0.0'));
            $bad = substr($sealed, 0, -1).chr(ord($sealed[-1]) ^ 1);
            try {
                Envelope::open($bad, $key, 'pkg_x@1.0.0');
                $this->fail('篡改后还能解开');
            } catch (ArchiveException $e) {
                $this->assertSame('ENC_AUTH', $e->reason);
            }
            $this->expectException(ArchiveException::class);
            Envelope::open($sealed, $key, 'pkg_y@1.0.0');
        } finally {
            @unlink($key);
            @rmdir($dir);
        }
    }

    /** checksums 重新算对、但对象内容被改（对象哈希写在 manifest 里） */
    private function rebuild(array $files): string
    {
        $files[\Jdy2\TenantKit\Archive\Checksums::FILE] = Jdpkg::json(\Jdy2\TenantKit\Archive\Checksums::compute($files));
        $tmp = tempnam(sys_get_temp_dir(), 'mkz');
        @unlink($tmp);
        $z = new \ZipArchive();
        $z->open($tmp, \ZipArchive::CREATE);
        foreach ($files as $n => $b) {
            $z->addFromString($n, $b);
        }
        $z->close();
        $out = (string) file_get_contents($tmp);
        unlink($tmp);

        return $out;
    }
}
