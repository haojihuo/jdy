<?php

namespace Tests\Unit;

use App\Tools\Runtime\ImageFetcher;
use App\Tools\Runtime\ToolException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 图片取数：本站 / OSS 域名下的地址直接读本地上传目录，不绕 HTTP；其它地址仍走 HTTP 并受白名单约束。
 */
class ImageFetcherTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/ai-img-'.uniqid();
        mkdir($this->root.'/storage/oss', 0777, true);
        // 1x1 PNG
        file_put_contents($this->root.'/storage/oss/a.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        config()->set('tools.image.local_public_root', $this->root);
        config()->set('tools.image.public_base', 'https://jdy.example.com');
        config()->set('tools.image.oss_public_url', 'https://oss.example.com');
    }

    protected function tearDown(): void
    {
        @unlink($this->root.'/storage/oss/a.png');
        @rmdir($this->root.'/storage/oss');
        @rmdir($this->root.'/storage');
        @rmdir($this->root);
        parent::tearDown();
    }

    public function test_relative_and_own_host_urls_are_read_from_local_root_without_http(): void
    {
        Http::fake(fn () => throw new \RuntimeException('should not hit HTTP'));
        $f = new ImageFetcher;

        foreach (['/storage/oss/a.png', 'https://jdy.example.com/storage/oss/a.png', 'https://oss.example.com/storage/oss/a.png?x=1'] as $src) {
            $r = $f->fetch($src);
            $this->assertSame('image/png', $r['mime'], $src);
            $this->assertGreaterThan(0, $r['bytes']);
        }
    }

    public function test_path_traversal_is_not_read_locally(): void
    {
        $f = new ImageFetcher;
        Http::fake(['*' => Http::response('nope', 404)]);
        try {
            // 带 .. 的相对路径不走本地读，拼到站点地址走 HTTP → 404 → 400
            $f->fetch('/storage/oss/../oss/a.png');
            $this->fail('expected exception');
        } catch (ToolException $e) {
            $this->assertSame(400, $e->status);
        }
        Http::assertSentCount(1);
    }

    public function test_symlinked_upload_dir_is_readable(): void
    {
        // 模拟 oss-service：public/storage → storage/app/public
        $root = sys_get_temp_dir().'/ai-img-ln-'.uniqid();
        mkdir($root.'/storage/app/public/1', 0777, true);
        mkdir($root.'/public');
        copy($this->root.'/storage/oss/a.png', $root.'/storage/app/public/1/b.png');
        if (@symlink($root.'/storage/app/public', $root.'/public/storage') === false) {
            $this->markTestSkipped('当前环境不能建 symlink');
        }
        config()->set('tools.image.local_public_root', $root.'/public');
        Http::fake(fn () => throw new \RuntimeException('should not hit HTTP'));

        $r = (new ImageFetcher)->fetch('https://jdy.example.com/storage/1/b.png');
        $this->assertSame('image/png', $r['mime']);

        // Windows 上目录 symlink 要用 rmdir 删
        @unlink($root.'/public/storage') || @rmdir($root.'/public/storage');
        @unlink($root.'/storage/app/public/1/b.png');
        foreach (['/storage/app/public/1', '/storage/app/public', '/storage/app', '/storage', '/public', ''] as $d) {
            @rmdir($root.$d);
        }
    }

    public function test_foreign_host_goes_through_http(): void
    {
        Http::fake(['https://img.vendor.com/*' => Http::response(file_get_contents($this->root.'/storage/oss/a.png'), 200, ['Content-Type' => 'image/png'])]);
        $r = (new ImageFetcher)->fetch('https://img.vendor.com/p.png');
        $this->assertSame('image/png', $r['mime']);
        Http::assertSentCount(1);
    }
}
