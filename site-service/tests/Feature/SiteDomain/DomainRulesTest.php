<?php

namespace Tests\Feature\SiteDomain;

use App\Site\Support\SiteException;
use App\SiteDomain\Cdn\Cdn007Client;
use App\SiteDomain\Cdn\CdnError;
use App\SiteDomain\Cdn\CdnPaths;
use App\SiteDomain\Cdn\EgressList;
use App\SiteDomain\Dns\DnsChecker;
use App\SiteDomain\Dns\WireDnsClient;
use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Support\DomainName;
use App\SiteDomain\Support\Redact;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** 域名规则、CDN 路径白名单、脱敏、DNS 报文 */
class DomainRulesTest extends TestCase
{
    public static function good(): array
    {
        return [['WWW.Haichuan.CN', 'www.haichuan.cn', 'haichuan.cn'], ['haichuan.com.cn.', 'haichuan.com.cn', 'haichuan.com.cn'], ['www.中文.com', 'www.xn--fiq228c.com', 'xn--fiq228c.com'],
            ['ｗｗｗ.haichuan.cn', 'www.haichuan.cn', 'haichuan.cn'], ['a.b.haichuan.co.uk', 'a.b.haichuan.co.uk', 'haichuan.co.uk'], ['www。haichuan。cn', 'www.haichuan.cn', 'haichuan.cn']];
    }

    #[DataProvider('good')]
    public function test_normalize(string $in, string $ascii, string $zone): void
    {
        $n = DomainName::parse($in);
        $this->assertSame([$ascii, $zone], [$n->ascii, $n->zone]);
    }

    public static function bad(): array
    {
        return [
            ['', 'empty'], [null, 'empty'], [['a.cn'], 'empty'], ['https://a.haichuan.cn', 'has_scheme'], ['//a.haichuan.cn', 'has_scheme'], ['a.haichuan.cn:8080', 'has_port'], ['a.haichuan.cn/x', 'has_path'],
            ['a.haichuan.cn?x=1', 'has_path'], ['u@a.haichuan.cn', 'bad_chars'], ['a haichuan.cn', 'has_space'], ["a.haichuan.cn\n", 'has_space'], ["a\0.haichuan.cn", 'has_space'], ["a\u{200B}.haichuan.cn", 'has_space'],
            ['*.haichuan.cn', 'wildcard'], ['1.2.3.4', 'ip'], ['[::1]', 'ip'], ['::1', 'ip'], ['2130706433', 'ip'], ['0x7f.1', 'ip'], ['１.２.３.４', 'ip'], ['localhost', 'single_label'], ['-a.haichuan.cn', 'bad_chars'],
            ['a_b.haichuan.cn', 'bad_chars'], ['a..haichuan.cn', 'bad_chars'], [str_repeat('a', 64).'.cn', 'bad_chars'], [str_repeat('abcdefgh.', 25).'cn', 'too_long'], ['www.haichuan.notatld', 'bad_tld'],
            ['a.local', 'reserved'], ['x.internal', 'reserved'], ['x.test', 'reserved'], ['www.example.com', 'reserved'], ['4.3.2.1.in-addr.arpa', 'reserved'],
            ['com.cn', 'public_suffix'], ['co.uk', 'public_suffix'], ['github.io', 'public_suffix'], ['anything.ck', 'public_suffix'],
            ['jdyclouds.com', 'platform_official'], ['JDY.jdyclouds.com', 'platform_official'], ['x.y.jdyclouds.com', 'platform_official'],
        ];
    }

    private static function zone(string $a): ?string
    {
        return DomainName::under($a, ['jdyclouds.com']) ? 'platform_official' : null;
    }

    #[DataProvider('bad')]
    public function test_reject(mixed $in, string $reason): void
    {
        try {
            DomainName::parse($in, self::zone(...));
            $this->fail('应拒绝');
        } catch (SiteException $e) {
            $this->assertSame($reason, $e->data['reason']);
        }
    }

    public function test_platform_suffix_does_not_match_lookalike(): void
    {
        $this->assertSame('notjdyclouds.com', DomainName::parse('notjdyclouds.com', self::zone(...))->ascii);
        $this->assertSame('www.ck', DomainName::parse('www.ck')->zone);   // 公共后缀列表里的例外规则
    }

    public function test_icp_format(): void
    {
        $this->assertSame('津ICP备00000000号-1', DomainName::icp(' 津icp备 00000000号-1 '));
        foreach (['', '123', 'ICP备00000000号', '津ICP备号', '津ICP备00000000号-1<script>', null, 5] as $v) {
            $this->assertNull(DomainName::icp($v));
        }
    }

    /** 文档目录里的每一个接口都过一遍：只有白名单里的能过；所有涉及钱的一定不能过 */
    public function test_path_allowlist(): void
    {
        $allow = array_map(static fn (array $a): string => $a[0].' '.$a[1], CdnPaths::ALLOW);
        foreach ($allow as $a) {
            $this->assertDoesNotMatchRegularExpression('#order|purchase|\bbuy|\bpay|payment|refund|renewal|recharge|balance|invoice|coupon|upgrade|billing|subscribe|game|/dns/|agent|access-key|api-key#i', $a);
            [$m, $p] = explode(' ', $a);
            CdnPaths::assert($m, str_replace('{id}', 'abc_123', $p));
        }
        $n = 0;
        foreach (file(__DIR__.'/cdn-api-list.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            [$m, $p] = explode(' ', $line);
            $norm = $m.' '.preg_replace('/\{[^}]+\}/', '{id}', $p);
            if (in_array($norm, $allow, true)) {
                continue;
            }
            $n++;
            $this->denied($m, preg_replace('/\{[^}]+\}/', 'abc', $p));
        }
        $this->assertGreaterThan(100, $n);
        foreach (['/open/user/orders', '/open/user/packages/purchase', '/open/user/packages/my/abc/renew', '/open/user/traffic-packages/abc/purchase', '/open/user/catalog/traffic-packages', '/open/user/servers/a/billing-source', '/open/user/payments', '/open/user/refunds', '/open/user/servers/a/../../orders', '/open/user/servers/a%2F..%2Forders',
            '/open/user/servers/a/billing', "/open/user/servers\n", '/open/user/servers/a?x=/orders', '//evil.com/open/user/servers', '/open/user/servers/'] as $p) {
            foreach (['GET', 'POST', 'PUT', 'DELETE', 'PATCH'] as $m) {
                if ($p === '/open/user/packages/my' && $m === 'GET') {
                    continue;
                }
                $this->denied($m, $p);
            }
        }
    }

    private function denied(string $m, string $p): void
    {
        try {
            CdnPaths::assert($m, $p);
            $this->fail("放过了 $m $p");
        } catch (CdnError $e) {
            $this->assertSame('CDN_PATH_FORBIDDEN', $e->errorCode);
        }
    }

    public function test_host_is_fixed(): void
    {
        $this->assertSame('https://user007cdn.007cdn.cn/api/v1', Cdn007Client::baseUrl('user007cdn.007cdn.cn'));
        config(['site_domain.cdn_test_base' => 'http://evil.example:80']);
        $this->assertSame('https://user007cdn.007cdn.cn/api/v1', Cdn007Client::baseUrl('user007cdn.007cdn.cn'));
        config(['site_domain.cdn_test_base' => 'http://127.0.0.1:9999']);
        $this->app['env'] = 'production';   // 正式环境写了测试地址也不认
        $this->assertSame('https://user007cdn.007cdn.cn/api/v1', Cdn007Client::baseUrl('user007cdn.007cdn.cn'));
        $this->expectException(CdnError::class);
        Cdn007Client::baseUrl('127.0.0.1');
    }

    public function test_redact(): void
    {
        $t = Redact::text('id AKID99 bad, secret: hunter2x, X-Access-Key-Secret=zzz "token":"abc" '.str_repeat('Ab1', 14), ['AKID99']);
        foreach (['AKID99', 'hunter2x', 'zzz', '"abc"', 'Ab1Ab1'] as $x) {
            $this->assertStringNotContainsString($x, $t);
        }
    }

    public function test_egress_filter(): void
    {
        $this->assertSame('8.8.8.8', EgressList::clean(' 8.8.8.8/32 '));
        $this->assertSame('8.8.8.0/24', EgressList::clean('8.8.8.0/24'));
        foreach (['10.0.0.1', '127.0.0.1', '0.0.0.0/0', '8.0.0.0/8', '::/0', 'x', '8.8.8.8/33', '8.8.8.8;allow all', '169.254.1.1'] as $v) {
            $this->assertNull(EgressList::clean($v), $v);
        }
    }

    public function test_dns_needs_two_agreeing_servers(): void
    {
        config(['site_domain.dns_servers' => ['1.1.1.1', '2.2.2.2', '3.3.3.3']]);
        $f = new FakeDns;
        $c = new DnsChecker($f);
        $d = new SiteDomain(['domain' => 'a.haichuan.cn', 'zone' => 'haichuan.cn', 'txt_token' => 'tok', 'driver' => 'cdn007', 'cname_target' => 'x.cdn.net']);
        $this->assertFalse($c->txt($d)['ok']);
        $f->set($d->txtHost(), 'TXT', [$d->txtValue()], '1.1.1.1');
        $this->assertFalse($c->txt($d)['ok']);   // 只有一家看到
        $f->down = ['2.2.2.2'];
        $f->set($d->txtHost(), 'TXT', ['other', $d->txtValue()], '3.3.3.3');
        $this->assertTrue($c->txt($d)['ok']);    // 一家不答复，第三家补上
        $f->down = ['2.2.2.2', '3.3.3.3'];
        $this->assertNull($c->txt($d)['ok']);    // 凑不够两家：不能算客户没配
        $f->down = [];
        $f->set('a.haichuan.cn', 'CNAME', ['x.cdn.net.evil.com']);
        $this->assertFalse($c->cname($d)['ok']);
    }

    public function test_dns_wire_parse(): void
    {
        $q = "\x01a\x02cn\0".pack('nn', 16, 1);
        $head = "ab".pack('nnnnn', 0x8180, 1, 2, 0, 0);
        $cname = "\xC0\x0C".pack('nnNn', 5, 1, 60, 4)."\x01b\xC0\x0E";
        $txt = "\xC0\x0C".pack('nnNn', 16, 1, 60, 8)."\x03abc\x03def";
        $this->assertSame(['abcdef'], WireDnsClient::parse($head.$q.$cname.$txt, 'ab', $q, 16));
        $this->assertSame(['b.cn'], WireDnsClient::parse($head.$q.$cname.$txt, 'ab', $q, 5));
        $this->assertNull(WireDnsClient::parse($head.$q.$cname.$txt, 'xx', $q, 16));   // 编号对不上
        $this->assertNull(WireDnsClient::parse(substr($head.$q.$cname.$txt, 0, -3), 'ab', $q, 16));
        $this->assertNull(WireDnsClient::parse($head.$q."\xC0\xC0".str_repeat('x', 20), 'ab', $q, 16));
        $this->assertSame([], WireDnsClient::parse("ab".pack('nnnnn', 0x8183, 1, 0, 0, 0).$q, 'ab', $q, 16));
        $this->assertNull(WireDnsClient::parse("ab".pack('nnnnn', 0x8182, 1, 0, 0, 0).$q, 'ab', $q, 16));
    }
}
