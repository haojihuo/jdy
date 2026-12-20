<?php

namespace App\SiteAi\Reference;

/**
 * 参考网址的 SSRF 闸（契约 S4：只允许公网 http(s)、禁内网 / 回环 / 元数据地址、不跟随到内网的跳转）。
 *
 * check() 过了才给出「连哪个 IP」：抓取时用 CURLOPT_RESOLVE 钉死这个 IP，DNS 换绑（rebinding）也连不到别处。
 * 每一跳跳转都要重新 check()。
 */
class UrlGuard
{
    /** 不让解析的主机名（含后缀） */
    private const BLOCKED_NAMES = ['localhost', 'localhost.localdomain', 'ip6-localhost', 'ip6-loopback', 'metadata', 'metadata.google.internal', 'instance-data', 'kubernetes.default'];

    private const BLOCKED_SUFFIXES = ['.localhost', '.local', '.internal', '.intranet', '.lan', '.home', '.corp', '.localdomain', '.svc', '.cluster.local', '.home.arpa', '.in-addr.arpa', '.ip6.arpa'];

    /** IPv4 不让连的网段 */
    private const V4_BLOCKED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
        '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
    ];

    /** IPv6 不让连的网段（内嵌 IPv4 的另外拆出来按 v4 查） */
    private const V6_BLOCKED = [
        '::/128', '::1/128', '::/96', '100::/64', '2001:db8::/32', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8', '2001::/23',
    ];

    /** @var callable(string): list<string> */
    private $resolver;

    /** @param (callable(string): list<string>)|null $resolver 主机名 → IP 列表（测试注入；默认查系统 DNS） */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver ?? [self::class, 'systemResolve'];
    }

    /**
     * @return array{url: string, scheme: string, host: string, port: int, ip: string}
     *
     * @throws ReferenceRejected
     */
    public function check(string $url): array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7F\\\\]/', $url)) {
            throw new ReferenceRejected('网址格式不对');
        }
        $p = parse_url($url);
        if (! is_array($p) || empty($p['host']) || empty($p['scheme'])) {
            throw new ReferenceRejected('网址格式不对');
        }
        $scheme = strtolower($p['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new ReferenceRejected('只支持 http / https 网址');
        }
        if (isset($p['user']) || isset($p['pass'])) {
            throw new ReferenceRejected('网址里不能带账号密码');
        }
        $port = (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (! in_array($port, (array) config('site_ai.reference.ports', [80, 443]), true)) {
            throw new ReferenceRejected('只支持标准端口（80 / 443）的网址');
        }
        $host = strtolower(rtrim((string) $p['host'], '.'));
        if (preg_match('/[^\x00-\x7F]/', $host) && function_exists('idn_to_ascii')) {
            $host = strtolower((string) idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46));
        }
        $bare = trim($host, '[]');

        if (filter_var($bare, FILTER_VALIDATE_IP)) {
            $ips = [$bare];
        } else {
            // 0x7f.1、2130706433、017700000001 这类「数字主机名」系统解析器会当 IP 解：一律不收
            if (preg_match('/^(0x[0-9a-f]*|\d+)(\.(0x[0-9a-f]*|\d+)){0,3}$/i', $host)) {
                throw new ReferenceRejected('不支持这种写法的 IP 地址');
            }
            if (! preg_match('/^[a-z0-9]([a-z0-9-]{0,62}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,62}[a-z0-9])?)+$/', $host) || preg_match('/\.(xn--)?[0-9-]+$/', $host)) {
                throw new ReferenceRejected('网址的域名格式不对');
            }
            foreach (self::BLOCKED_NAMES as $n) {
                if ($host === $n) {
                    throw new ReferenceRejected('不能访问内网地址');
                }
            }
            foreach (self::BLOCKED_SUFFIXES as $s) {
                if (str_ends_with($host, $s)) {
                    throw new ReferenceRejected('不能访问内网地址');
                }
            }
            $ips = array_values(array_unique(array_filter(($this->resolver)($host), 'is_string')));
            if ($ips === []) {
                throw new ReferenceRejected('网址的域名解析不到');
            }
        }
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                throw new ReferenceRejected('不能访问内网、回环或云主机元数据地址');
            }
        }
        // 优先 IPv4（服务器出网一般只有 v4）
        usort($ips, fn ($a, $b) => (int) str_contains($a, ':') <=> (int) str_contains($b, ':'));

        return ['url' => $url, 'scheme' => $scheme, 'host' => $bare, 'port' => $port, 'ip' => $ips[0]];
    }

    public static function isPublic(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        if (strlen($bin) === 4) {
            foreach (self::V4_BLOCKED as $cidr) {
                if (self::inCidr($bin, $cidr)) {
                    return false;
                }
            }

            return true;
        }
        // IPv4 映射 / 兼容 / NAT64 / 6to4：取出里面的 v4 再查
        $embedded = null;
        if (substr($bin, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
            $embedded = substr($bin, 12, 4);
        } elseif (substr($bin, 0, 12) === "\x00\x64\xff\x9b".str_repeat("\0", 8)) {
            $embedded = substr($bin, 12, 4);
        } elseif (substr($bin, 0, 2) === "\x20\x02") {
            $embedded = substr($bin, 2, 4);
        }
        if ($embedded !== null) {
            return self::isPublic((string) inet_ntop($embedded));
        }
        foreach (self::V6_BLOCKED as $cidr) {
            if (self::inCidr($bin, $cidr)) {
                return false;
            }
        }

        return true;
    }

    private static function inCidr(string $bin, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $netBin = inet_pton($net);
        if ($netBin === false || strlen($netBin) !== strlen($bin)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rem)) & 0xFF;

        return (ord($bin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
    }

    /** @return list<string> */
    public static function systemResolve(string $host): array
    {
        $ips = @gethostbynamel($host) ?: [];
        $v6 = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($v6 as $r) {
            if (! empty($r['ipv6'])) {
                $ips[] = (string) $r['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }
}
