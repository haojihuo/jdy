<?php

namespace Tests\Unit;

use App\Site\Content\ContentReader;
use App\Support\FileLink;
use Tests\TestCase;

/** 官网页面里的附件图片：带不过期签名（S06-10），和网关、文件服务同一套算法 */
class FileLinkTest extends TestCase
{
    private const KEY = '12/cube-form/1-2-a/2026/12/16/11111111-1111-4111-8111-111111111111.png';

    public function test_images_and_files_get_a_permanent_signature(): void
    {
        config(['site.file_link_key' => 'k']);
        $want = '/storage/'.self::KEY.'?jt=0-'.rtrim(strtr(base64_encode(substr(hash_hmac('sha256', self::KEY.'|0', 'k', true), 0, 18)), '+/', '-_'), '=');
        $this->assertSame('https://x.test'.$want, ContentReader::convert([['url' => 'https://x.test/storage/'.self::KEY]], 'image'));
        // 重复签不叠加，已有的短期签名换成不过期的
        $this->assertSame($want, FileLink::forever(FileLink::forever('/storage/'.self::KEY.'?jt=abc-'.str_repeat('x', 24))));
        $this->assertSame('https://x.test/a.png', FileLink::forever('https://x.test/a.png'));
    }

    public function test_private_kinds_are_never_signed_and_no_key_changes_nothing(): void
    {
        config(['site.file_link_key' => 'k']);
        $private = '/storage/'.str_replace('cube-form', 'company-contract', self::KEY);
        $this->assertSame($private, FileLink::forever($private));
        config(['site.file_link_key' => '']);
        $this->assertSame('/storage/'.self::KEY, FileLink::forever('/storage/'.self::KEY));
    }
}
