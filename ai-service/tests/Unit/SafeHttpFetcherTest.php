<?php

namespace Tests\Unit;

use App\Tools\Runtime\FileFetcher;
use App\Tools\Runtime\ImageFetcher;
use App\Tools\Runtime\SafeHttpFetcher;
use App\Tools\Runtime\ToolException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 审计 Z-046：小工具抓取外部地址的防内网检查（重定向逐跳校验、IPv6 字面量、DNS 固定、解析失败拒绝）。
 */
class SafeHttpFetcherTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('tools.image.local_public_root', '');
        config()->set('tools.image.public_base', 'https://jdy.example.com');
        config()->set('tools.image.oss_public_url', 'https://oss.example.com:8443');
        config()->set('tools.image.allow_hosts', ['cdn.partner.com', 'files.partner.com:9000']);
        config()->set('tools.fetch.allow_public', true);
    }

    private function denied(string $url, int $status = 403): void
    {
        // 没被拦住的请求会因为「没有对应的假响应」而抛错，最终表现为状态码对不上
        Http::preventStrayRequests();
        try {
            (new SafeHttpFetcher)->get($url, 5);
            $this->fail('应当被拒绝：'.$url);
        } catch (ToolException $e) {
            $this->assertSame($status, $e->status, $url.' → '.$e->getMessage());
        }
    }

    public function test_private_and_loopback_literals_are_rejected(): void
    {
        foreach ([
            'http://127.0.0.1/', 'http://127.0.0.1:9213/api/v1/ai/internal/usage', 'http://10.1.2.3/', 'http://192.168.1.1/', 'http://172.16.0.1/',
            'http://169.254.169.254/latest/meta-data/', 'http://100.64.0.1/', 'http://0.0.0.0/', 'http://localhost/', 'http://foo.localhost/',
            'http://printer.local/', 'http://db.internal/',
            // 带方括号的 IPv6：回环、v4 映射的回环 / 私网 / 元数据、唯一本地、链路本地、NAT64
            'http://[::1]/', 'http://[::ffff:127.0.0.1]/', 'http://[::ffff:7f00:1]/', 'http://[::ffff:10.0.0.1]/', 'http://[::ffff:169.254.169.254]/',
            'http://[fc00::1]/', 'http://[fd12:3456::1]/', 'http://[fe80::1]/', 'http://[64:ff9b::7f00:1]/', 'http://[::]/',
        ] as $url) {
            $this->denied($url);
        }
    }

    public function test_malformed_or_non_http_urls_are_rejected(): void
    {
        foreach (['ftp://example.com/a', 'file:///etc/passwd', 'gopher://127.0.0.1:6379/_x', 'http:///nohost', 'http://user:pw@example.com/a'] as $url) {
            $this->denied($url, 400);
        }
    }

    public function test_hostname_resolving_to_private_ip_is_rejected_and_unresolvable_is_rejected(): void
    {
        SafeHttpFetcher::resolveUsing(static fn (string $host): array => ['127.0.0.1']);
        $this->denied('http://rebind.attacker.com/');

        // 多个解析结果里只要有一个是内网就拒绝
        SafeHttpFetcher::resolveUsing(static fn (string $host): array => ['93.184.216.34', '10.0.0.5']);
        $this->denied('http://mixed.attacker.com/');

        SafeHttpFetcher::resolveUsing(static fn (string $host): array => []);
        $this->denied('http://nxdomain.attacker.com/', 400);
    }

    public function test_connection_is_pinned_to_the_validated_ip_and_redirects_are_not_auto_followed(): void
    {
        SafeHttpFetcher::resolveUsing(static fn (string $host): array => ['93.184.216.34']);
        $seen = [];
        Http::fake(function (ClientRequest $request, array $options) use (&$seen) {
            $seen[] = $options;

            return Http::response('ok', 200, ['Content-Type' => 'text/plain']);
        });

        $r = (new SafeHttpFetcher)->get('https://img.vendor.com/a.png', 5);
        $this->assertSame(200, $r['status']);
        $this->assertSame(['img.vendor.com:443:93.184.216.34'], $seen[0]['curl'][CURLOPT_RESOLVE]);
        $this->assertFalse($seen[0]['allow_redirects']);
    }

    public function test_redirect_to_internal_address_is_blocked_at_the_second_hop(): void
    {
        $hits = [];
        Http::fake(function (ClientRequest $request) use (&$hits) {
            $hits[] = $request->url();

            return Http::response('', 302, ['Location' => 'http://127.0.0.1:9207/api/v1/internal/secret']);
        });

        try {
            (new SafeHttpFetcher)->get('https://img.vendor.com/a.png', 5);
            $this->fail('重定向到内网应当被拒绝');
        } catch (ToolException $e) {
            $this->assertSame(403, $e->status);
        }
        $this->assertSame(['https://img.vendor.com/a.png'], $hits, '内网地址不该被请求到');
    }

    public function test_redirects_are_followed_hop_by_hop_up_to_the_limit(): void
    {
        Http::fake([
            'https://img.vendor.com/a' => Http::response('', 301, ['Location' => '/b']),
            'https://img.vendor.com/b' => Http::response('', 302, ['Location' => 'https://cdn.vendor.com/c']),
            'https://cdn.vendor.com/c' => Http::response('final', 200),
        ]);
        $r = (new SafeHttpFetcher)->get('https://img.vendor.com/a', 5);
        $this->assertSame('final', $r['body']);
        $this->assertSame('https://cdn.vendor.com/c', $r['url']);

        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://img.vendor.com/loop'])]);
        $this->expectException(ToolException::class);
        (new SafeHttpFetcher)->get('https://img.vendor.com/loop', 5);
    }

    public function test_allow_listed_hosts_may_be_internal_but_only_on_their_configured_port(): void
    {
        // 内网部署：本站域名解析到内网是正常的
        SafeHttpFetcher::resolveUsing(static fn (string $host): array => ['10.0.0.8']);
        Http::fake(['*' => Http::response('ok', 200)]);

        $f = new SafeHttpFetcher;
        $this->assertSame(200, $f->get('https://jdy.example.com/storage/a.png', 5)['status']);
        $this->assertSame(200, $f->get('https://oss.example.com:8443/b.png', 5)['status']);
        $this->assertSame(200, $f->get('https://x.cdn.partner.com/c.png', 5)['status']);
        $this->assertSame(200, $f->get('http://files.partner.com:9000/d.png', 5)['status']);

        // 借白名单域名探同一台机器的其它端口：拒绝
        foreach (['https://jdy.example.com:9213/api/v1/ai/internal/usage', 'http://oss.example.com/x', 'http://files.partner.com/x', 'http://cdn.partner.com:6379/'] as $url) {
            $this->denied($url);
        }
    }

    public function test_public_fetch_can_be_switched_off(): void
    {
        config()->set('tools.fetch.allow_public', false);
        $this->denied('https://img.vendor.com/a.png');

        Http::fake(['*' => Http::response('ok', 200)]);
        $this->assertSame(200, (new SafeHttpFetcher)->get('https://jdy.example.com/a.png', 5)['status']);
    }

    public function test_network_errors_do_not_leak_details(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 7: Failed to connect to 10.9.8.7 port 6379'));
        try {
            (new SafeHttpFetcher)->get('https://img.vendor.com/a.png', 5, '图片');
            $this->fail('expected');
        } catch (ToolException $e) {
            $this->assertStringNotContainsString('10.9.8.7', $e->getMessage());
            $this->assertStringNotContainsString('6379', $e->getMessage());
        }
    }

    public function test_both_fetchers_go_through_the_guard(): void
    {
        Http::preventStrayRequests();

        foreach ([fn () => (new ImageFetcher)->fetch('http://[::ffff:127.0.0.1]/a.png'), fn () => (new FileFetcher)->fetch('http://169.254.169.254/latest/meta-data/', 'a.txt')] as $call) {
            try {
                $call();
                $this->fail('应当被拒绝');
            } catch (ToolException $e) {
                $this->assertSame(403, $e->status);
            }
        }

        Http::fake(['https://img.vendor.com/*' => Http::response(base64_decode(self::PNG), 200, ['Content-Type' => 'image/png'])]);
        $this->assertSame('image/png', (new ImageFetcher)->fetch('https://img.vendor.com/p.png')['mime']);
    }

    public function test_ipv6_literals_from_the_review_are_refused(): void
    {
        foreach (['http://[2002:7f00:1::]/', 'http://[64:ff9b:1::7f00:1]/', 'http://[fec0::1]/', 'http://[2001:db8::1]/', 'http://[2001:0:4136:e378:8000:63bf:3fff:fdd2]/', 'http://[ff02::1]/'] as $url) {
            $this->denied($url);
        }
    }

    public function test_body_is_capped_while_reading_not_after(): void
    {
        // 复核 R2-18：超限的响应体不该被整包读进内存
        Http::fake([
            'https://img.vendor.com/declared' => Http::response('x', 200, ['Content-Length' => (string) (50 * 1024 * 1024)]),
            'https://img.vendor.com/chunked' => Http::response(str_repeat('A', 3 * 1024 * 1024), 200),
            'https://img.vendor.com/ok' => Http::response(str_repeat('B', 1024), 200),
            'https://img.vendor.com/unlimited' => Http::response(str_repeat('C', 3 * 1024 * 1024), 200),
        ]);
        $f = new SafeHttpFetcher;

        foreach (['declared', 'chunked'] as $path) {
            try {
                $f->get('https://img.vendor.com/'.$path, 5, '文件', 1024 * 1024);
                $this->fail($path.' 应当因超限被拒绝');
            } catch (ToolException $e) {
                $this->assertSame(400, $e->status);
                $this->assertStringContainsString('上限', $e->getMessage());
            }
        }
        $this->assertSame(1024, strlen($f->get('https://img.vendor.com/ok', 5, '文件', 1024 * 1024)['body']));
        // 不传上限 = 不限（保持旧调用方式可用）
        $this->assertSame(3 * 1024 * 1024, strlen($f->get('https://img.vendor.com/unlimited', 5)['body']));
    }

    public function test_is_private_ip_table(): void
    {
        foreach (['8.8.8.8', '93.184.216.34', '2606:4700:4700::1111', '2400:3200::1', '2001:4860:4860::8888', '::ffff:8.8.8.8'] as $ip) {
            $this->assertFalse(SafeHttpFetcher::isPrivateIp($ip), $ip);
        }
        foreach (['127.0.0.1', '10.0.0.1', '172.31.255.255', '192.168.0.1', '169.254.1.1', '100.100.100.200', '0.0.0.0', '224.0.0.1', '255.255.255.255', '::1', '::', 'fe80::1', 'fc00::1', 'ff02::1', '::ffff:192.168.0.1', 'not-an-ip',
            // 复核 R2-17 点名的漏判段：6to4、NAT64 本地前缀、站点本地、文档段、Teredo；以及 2000::/3 之外的其它地址
            '2002:7f00:1::', '2002:0a00:0001::1', '64:ff9b:1::7f00:1', '64:ff9b::808:808', 'fec0::1', '2001:db8::1', '2001:0:4136:e378:8000:63bf:3fff:fdd2',
            '2001:2::1', '2001:10::1', '2001:20::1', '3fff::1', '::7f00:1', '100::1', '4000::1', 'e000::1'] as $ip) {
            $this->assertTrue(SafeHttpFetcher::isPrivateIp($ip), $ip);
        }
    }
}
