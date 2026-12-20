<?php

namespace Tests\Unit;

use App\WebOffice\ContentSniffer;
use App\WebOffice\FetchUrlGuard;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 按地址登记的地址校验（审计 Z-055）：相对路径前缀、主机 + 端口白名单、内网地址、固定解析。
 */
class FetchUrlGuardTest extends TestCase
{
    /** @param list<string> $ips */
    private function guard(array $ips = ['93.184.216.34'], array $allow = ['files.test', 'files.test:5174', '127.0.0.1', '[::ffff:127.0.0.1]']): FetchUrlGuard
    {
        return new FetchUrlGuard('http://127.0.0.1:8081', $allow, fn (string $host): array => $ips);
    }

    public function test_relative_path_goes_to_gateway_only_under_allowed_prefixes(): void
    {
        $ok = $this->guard()->resolve('/storage/app/a b.docx?x=1');
        $this->assertSame('http://127.0.0.1:8081/storage/app/a b.docx?x=1', $ok['url'] ?? null);
    }

    public function test_allowed_relative_paths(): void
    {
        $a = $this->guard()->resolve('/storage/7/plan.xlsx');
        $this->assertSame('http://127.0.0.1:8081/storage/7/plan.xlsx', $a['url']);
        $this->assertTrue($a['via_gateway']);
        $this->assertSame([], $a['curl']);
        $this->assertTrue($this->guard()->resolve('/api/v1/oss/files/9/download?sig=abc')['via_gateway']);
    }

    /** @return array<string, array{string}> */
    public static function badUrls(): array
    {
        return [
            '网关上的其它接口' => ['/api/v1/users/1'],
            '只有前缀' => ['/storage/'],
            '点点绕出前缀' => ['/storage/../api/v1/users/1'],
            '编码的点' => ['/storage/%2e%2e/api/v1/users'],
            '二次编码' => ['/storage/%252e%252e/x.docx'],
            '编码的斜杠' => ['/storage/a%2Fb.docx'],
            '反斜杠' => ['/storage/..\\x.docx'],
            '协议相对' => ['//evil.test/storage/a.docx'],
            '重复斜杠' => ['/storage//a.docx'],
            '带空白' => ["/storage/a.docx\n"],
            '非 http 协议' => ['file:///etc/passwd'],
            'gopher' => ['gopher://files.test/x'],
            '不在白名单的主机' => ['http://evil.test/a.docx'],
            '白名单主机的其它端口' => ['http://files.test:9213/api/v1/ai/x'],
            '带账号口令' => ['http://files.test@evil.test/a.docx'],
            '白名单里的回环地址也不行' => ['http://127.0.0.1/a.docx'],
            'v4 映射的回环' => ['http://[::ffff:127.0.0.1]/a.docx'],
            '网关主机不再自动放行' => ['http://127.0.0.1:8081/api/v1/users/1'],
        ];
    }

    #[DataProvider('badUrls')]
    public function test_rejects(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->guard()->resolve($url);
    }

    public function test_absolute_url_pins_resolved_ip_and_checks_port(): void
    {
        $a = $this->guard()->resolve('https://files.test/a/b.pdf');
        $this->assertFalse($a['via_gateway']);
        $this->assertSame(['files.test:443:93.184.216.34'], $a['curl'][CURLOPT_RESOLVE]);
        $b = $this->guard()->resolve('http://files.test:5174/storage/a.docx');
        $this->assertSame(['files.test:5174:93.184.216.34'], $b['curl'][CURLOPT_RESOLVE]);
    }

    /** @return array<string, array{list<string>}> */
    public static function privateResolutions(): array
    {
        return [
            '回环' => [['127.0.0.1']],
            '私网' => [['10.1.2.3']],
            '链路本地（云元数据）' => [['169.254.169.254']],
            '运营商级 NAT' => [['100.64.0.1']],
            'v6 回环' => [['::1']],
            'v6 唯一本地' => [['fd00::1']],
            'v4 映射' => [['::ffff:10.0.0.1']],
            '公网和内网混着（重绑定常见手法）' => [['93.184.216.34', '127.0.0.1']],
            '解析不到' => [[]],
        ];
    }

    /** @param list<string> $ips */
    #[DataProvider('privateResolutions')]
    public function test_rejects_host_resolving_to_internal_address(array $ips): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->guard($ips)->resolve('http://files.test/a.docx');
    }

    public function test_is_public_ip(): void
    {
        foreach (['8.8.8.8', '93.184.216.34', '2400:3200::1', '2606:4700:4700::1111', '::ffff:8.8.8.8'] as $ip) {
            $this->assertTrue(FetchUrlGuard::isPublicIp($ip), $ip);
        }
        foreach (['0.0.0.0', '127.0.0.1', '192.168.1.1', '172.16.0.1', '169.254.1.1', '224.0.0.1', '::', 'fe80::1', '::127.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::', 'not-an-ip',
            // 复核 R2-17：IPv6 改成只认全球单播 2000::/3，并排除内嵌 v4 的隧道前缀和文档段
            '2002:0808:0808::1', '64:ff9b::808:808', '64:ff9b:1::7f00:1', 'fec0::1', 'fc00::1', 'ff02::1', 'ff00::1', '2001:db8::1',
            '2001:0:4136:e378:8000:63bf:3fff:fdd2', '2001:10::1', '3fff::1', '::ffff:10.0.0.1', '100::1', '4000::1'] as $ip) {
            $this->assertFalse(FetchUrlGuard::isPublicIp($ip), $ip);
        }
    }

    public function test_content_sniffer(): void
    {
        $this->assertTrue(ContentSniffer::matches('a.docx', "PK\x03\x04rest"));
        $this->assertFalse(ContentSniffer::matches('a.docx', '{"code":0}'));
        $this->assertTrue(ContentSniffer::matches('a.xls', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1rest"));
        $this->assertTrue(ContentSniffer::matches('a.et', "PK\x03\x04rest"));
        $this->assertFalse(ContentSniffer::matches('a.doc', '<html>'));
        $this->assertTrue(ContentSniffer::matches('a.pdf', '%PDF-1.7'));
        $this->assertFalse(ContentSniffer::matches('a.pdf', 'PK'));
        $this->assertTrue(ContentSniffer::matches('a.rtf', '{\\rtf1\\ansi'));
        // 纯文本没有文件头：挡掉明显是接口回包 / 网页 / 二进制的
        $this->assertTrue(ContentSniffer::matches('a.csv', "姓名,部门\n张三,安环"));
        $this->assertTrue(ContentSniffer::matches('a.txt', "\xEF\xBB\xBF会议纪要"));
        $this->assertFalse(ContentSniffer::matches('a.txt', '  {"data":[{"id":1}]}'));
        $this->assertFalse(ContentSniffer::matches('a.txt', '[1,2]'));
        $this->assertFalse(ContentSniffer::matches('a.csv', "<!DOCTYPE html>"));
        $this->assertFalse(ContentSniffer::matches('a.txt', "abc\x00def"));
        $this->assertFalse(ContentSniffer::matches('a.exe', 'MZ'));
    }
}
