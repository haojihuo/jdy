<?php

namespace Tests\Feature;

use App\SiteAi\Reference\HttpTransport;
use App\SiteAi\Reference\ReferenceAnalyzer;
use App\SiteAi\Reference\ReferenceRejected;
use App\SiteAi\Reference\UrlGuard;
use Tests\Feature\SiteAiKit\SiteAiTesting;
use Tests\TestCase;

/**
 * S4 参考网址抓取的 SSRF 用例：只允许公网 http(s)；内网 / 回环 / 元数据 / 奇怪写法的 IP / 跳到内网 / 超大 / 非网页 一律拦。
 */
class SiteAiSsrfTest extends TestCase
{
    use SiteAiTesting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siteAiSetUp();
    }

    /** 假 DNS：这些名字解析到内网 */
    private function guard(): UrlGuard
    {
        return new UrlGuard(fn (string $host) => match ($host) {
            'internal.example.com' => ['10.1.2.3'],
            'mixed.example.com' => ['93.184.216.34', '192.168.1.10'],
            'v6local.example.com' => ['fd12::1'],
            'mapped.example.com' => ['::ffff:127.0.0.1'],
            'nxdomain.example.com' => [],
            default => ['93.184.216.34'],
        });
    }

    public static function blockedUrls(): array
    {
        return [
            'file' => ['file:///etc/passwd'],
            'ftp' => ['ftp://example.com/'],
            'gopher' => ['gopher://example.com:70/'],
            'dict' => ['dict://127.0.0.1:11211/'],
            'javascript' => ['javascript:alert(1)'],
            'no scheme' => ['example.com/path'],
            'loopback' => ['http://127.0.0.1/'],
            'loopback 127.1' => ['http://127.1/'],
            'loopback decimal' => ['http://2130706433/'],
            'loopback hex' => ['http://0x7f000001/'],
            'loopback octal' => ['http://0177.0.0.1/'],
            'localhost' => ['http://localhost/'],
            'localhost sub' => ['http://a.localhost/'],
            'zero' => ['http://0.0.0.0/'],
            'v6 loopback' => ['http://[::1]/'],
            'v6 mapped' => ['http://[::ffff:127.0.0.1]/'],
            'v6 ula' => ['http://[fd00::1]/'],
            'v6 link local' => ['http://[fe80::1]/'],
            'private 10' => ['http://10.0.0.5/'],
            'private 172' => ['http://172.16.3.4/'],
            'private 192' => ['http://192.168.1.1/'],
            'cgnat' => ['http://100.64.0.1/'],
            'metadata ip' => ['http://169.254.169.254/latest/meta-data/'],
            'metadata name' => ['http://metadata.google.internal/'],
            'internal suffix' => ['http://db.internal/'],
            'dns to private' => ['http://internal.example.com/'],
            'dns mixed' => ['http://mixed.example.com/'],
            'dns v6 private' => ['http://v6local.example.com/'],
            'dns v6 mapped' => ['http://mapped.example.com/'],
            'nxdomain' => ['http://nxdomain.example.com/'],
            'credentials' => ['http://user:pass@example.com/'],
            'odd port' => ['http://example.com:8080/'],
            'redis port' => ['http://example.com:6379/'],
            'backslash' => ['http://example.com\\@127.0.0.1/'],
            'space' => ['http://exa mple.com/'],
            'multicast' => ['http://224.0.0.1/'],
            'broadcast' => ['http://255.255.255.255/'],
            'site-local 6to4 to private' => ['http://[2002:c0a8:0101::1]/'],
        ];
    }

    /** @dataProvider blockedUrls */
    #[\PHPUnit\Framework\Attributes\DataProvider('blockedUrls')]
    public function test_blocked(string $url): void
    {
        $this->expectException(ReferenceRejected::class);
        $this->guard()->check($url);
    }

    public function test_public_https_passes_and_pins_ip(): void
    {
        $t = $this->guard()->check('https://www.example.com/about?x=1');
        $this->assertSame('93.184.216.34', $t['ip']);
        $this->assertSame(443, $t['port']);
        $this->assertSame('www.example.com', $t['host']);
    }

    private function analyzer(array $responses): ReferenceAnalyzer
    {
        $transport = new class($responses) extends HttpTransport
        {
            public array $seen = [];

            public function __construct(private array $responses) {}

            public function fetch(array $target, float $timeout, int $maxBytes, string $userAgent): array
            {
                $this->seen[] = $target;
                $this->assertTimeout($timeout, $maxBytes);

                return array_shift($this->responses) + ['status' => 200, 'location' => null, 'content_type' => 'text/html', 'body' => '', 'too_large' => false];
            }

            private function assertTimeout(float $timeout, int $maxBytes): void
            {
                if ($timeout > 8.01 || $maxBytes !== 2 * 1024 * 1024) {
                    throw new \LogicException('超时 / 大小限制不对');
                }
            }
        };

        return new ReferenceAnalyzer($this->guard(), $transport);
    }

    public function test_redirect_to_internal_is_blocked(): void
    {
        $a = $this->analyzer([['status' => 302, 'location' => 'http://169.254.169.254/latest/meta-data/']]);
        $this->expectException(ReferenceRejected::class);
        $a->fetch('https://www.example.com/');
    }

    public function test_redirect_to_internal_name_is_blocked(): void
    {
        $a = $this->analyzer([['status' => 301, 'location' => '//internal.example.com/x']]);
        $this->expectException(ReferenceRejected::class);
        $a->fetch('https://www.example.com/');
    }

    public function test_redirect_to_other_scheme_is_blocked(): void
    {
        $a = $this->analyzer([['status' => 302, 'location' => 'file:///etc/passwd']]);
        $this->expectException(ReferenceRejected::class);
        $a->fetch('https://www.example.com/');
    }

    public function test_too_many_redirects_is_blocked(): void
    {
        $hop = ['status' => 302, 'location' => '/next'];
        $a = $this->analyzer([$hop, $hop, $hop, $hop, $hop]);
        $this->expectException(ReferenceRejected::class);
        $a->fetch('https://www.example.com/');
    }

    public function test_public_redirect_is_followed(): void
    {
        $a = $this->analyzer([['status' => 301, 'location' => '/home'], ['status' => 200, 'body' => '<html><body>ok</body></html>']]);
        $this->assertStringContainsString('ok', $a->fetch('https://www.example.com/'));
    }

    public function test_too_large_is_blocked(): void
    {
        $a = $this->analyzer([['too_large' => true]]);
        $this->expectException(ReferenceRejected::class);
        $a->fetch('https://www.example.com/');
    }

    public function test_non_html_is_blocked(): void
    {
        $a = $this->analyzer([['content_type' => 'application/octet-stream', 'body' => 'xx']]);
        $this->expectException(ReferenceRejected::class);
        $a->fetch('https://www.example.com/');
    }

    public function test_real_transport_refuses_loopback_even_if_called_directly(): void
    {
        // 真 curl：即使有人绕过 UrlGuard 直接调传输层，钉死的 IP 也只是 check() 给的；这里确认 check() 先拦住
        $this->expectException(ReferenceRejected::class);
        (new ReferenceAnalyzer(new UrlGuard, new HttpTransport))->fetch('http://127.0.0.1:80/');
    }

    public function test_api_rejects_internal_reference_url_before_anything(): void
    {
        $this->fakeAi([]);
        foreach (['http://127.0.0.1/', 'http://169.254.169.254/', 'file:///etc/passwd', 'http://localhost:9233/api'] as $url) {
            $this->postJson('/api/v1/website/ai/drafts', $this->wizardInput(['reference_url' => $url]), $this->aiHeaders())
                ->assertStatus(422)->assertJsonPath('code', 'SITE_AI_REFERENCE_REJECTED');
        }
        $this->assertSame(0, $this->llmCalls);
        $this->assertCount(0, $this->charges());
    }
}
