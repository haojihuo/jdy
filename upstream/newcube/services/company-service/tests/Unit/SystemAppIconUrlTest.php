<?php

namespace Tests\Unit;

use App\Support\SystemAppIconUrl;
use Tests\TestCase;

class SystemAppIconUrlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['oss.public_url' => 'http://103.236.97.28:9109']);
    }

    public function test_normalize_strips_domain_from_oss_url(): void
    {
        $path = SystemAppIconUrl::normalizeForStorage(
            'http://127.0.0.1:9109/storage/1/2026/06/29/abc.png',
        );

        $this->assertSame('/storage/1/2026/06/29/abc.png', $path);
    }

    public function test_normalize_keeps_storage_path(): void
    {
        $path = SystemAppIconUrl::normalizeForStorage('/storage/1/2026/06/29/abc.png');

        $this->assertSame('/storage/1/2026/06/29/abc.png', $path);
    }

    public function test_expand_prepends_public_url(): void
    {
        $url = SystemAppIconUrl::expandForResponse('/storage/1/2026/06/29/abc.png');

        $this->assertSame('http://103.236.97.28:9109/storage/1/2026/06/29/abc.png', $url);
    }

    public function test_expand_rewrites_legacy_localhost_url_on_read(): void
    {
        $url = SystemAppIconUrl::expandForResponse(
            'http://127.0.0.1:9109/storage/1/2026/06/29/abc.png',
        );

        $this->assertSame('http://103.236.97.28:9109/storage/1/2026/06/29/abc.png', $url);
    }

    public function test_expand_keeps_external_url(): void
    {
        $url = SystemAppIconUrl::expandForResponse('https://example.com/icon.png');

        $this->assertSame('https://example.com/icon.png', $url);
    }
}
