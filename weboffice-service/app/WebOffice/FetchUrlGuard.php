<?php

namespace App\WebOffice;

use Closure;
use InvalidArgumentException;

/**
 * 「按地址登记文档」时的地址校验（防 SSRF，对应审计 Z-055）。
 *
 * 为什么单独一个类：这个接口会让本服务替调用者发 GET，并且拉到的内容之后可以原样下载回去，
 * 所以目标必须收得很死 ——
 *   1. 相对路径只认 /storage/ 和 /api/v1/oss/ 两个前缀（平台附件的两种地址），一律发给本机网关；
 *      不允许 ..、反斜杠、重复斜杠和编码过的 . / \ %，免得绕出前缀去打网关上的其它接口。
 *   2. 绝对地址要同时对上白名单里的「主机 + 端口」；网关主机不再自动进白名单
 *      （线上网关是本机回环，自动放行等于放开本机所有端口）。
 *   3. 白名单主机解析出来的地址只要有一个是回环 / 私网 / 链路本地 / 保留段 / v4 映射 IPv6 就拒绝，
 *      并把这次解析结果固定给 curl（CURLOPT_RESOLVE），不给 DNS 重绑定留窗口。
 *   4. 只有发给网关的相对路径才带用户的 Authorization；绝对地址一律不带。
 * 重定向由调用方关闭（allow_redirects=false），这里不处理跳转。
 */
class FetchUrlGuard
{
    /** 相对路径允许的前缀：平台附件的公开地址和 oss 透传地址 */
    private const RELATIVE_PREFIXES = ['/storage/', '/api/v1/oss/'];

    /** @var Closure(string): list<string> */
    private Closure $resolver;

    /**
     * @param  list<string>  $allowHosts  白名单，元素是 host 或 host:port；不写端口 = 该协议的默认端口（80 / 443）
     * @param  (Closure(string): list<string>)|null  $resolver  主机名 → IP 列表；测试里注入假的
     */
    public function __construct(
        private readonly string $gatewayUrl,
        private readonly array $allowHosts,
        ?Closure $resolver = null,
    ) {
        $this->resolver = $resolver ?? static fn (string $host): array => self::dnsResolve($host);
    }

    /**
     * @return array{url: string, via_gateway: bool, curl: array<int, mixed>}
     *   url          实际要请求的地址
     *   via_gateway  true = 发给本机网关（可以带用户的 Authorization）
     *   curl         要并进请求的 curl 选项（固定解析结果）
     */
    public function resolve(string $url): array
    {
        // 控制字符（换行、制表、NUL）一律不收：先查再 trim，免得被 trim 悄悄吃掉。文件名里的普通空格允许
        if (preg_match('/[\x00-\x1F\x7F]/', $url)) {
            throw new InvalidArgumentException('文件地址不合法');
        }
        $url = trim($url);
        if ($url === '') {
            throw new InvalidArgumentException('文件地址不合法');
        }

        if (str_starts_with($url, '/')) {
            return ['url' => rtrim($this->gatewayUrl, '/').$this->checkRelative($url), 'via_gateway' => true, 'curl' => []];
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! is_array($parts) || ! in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            throw new InvalidArgumentException('文件地址不合法');
        }
        // user:pass@host 这种写法既没必要，也是常见的主机混淆手法
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('文件地址不能带账号口令');
        }
        $host = strtolower(trim((string) $parts['host'], '[]'));
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (! $this->allowed($host, $port, $scheme)) {
            throw new InvalidArgumentException('不允许从该地址拉取文件：'.$host.':'.$port);
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolver)($host);
        if ($ips === []) {
            throw new InvalidArgumentException('文件地址的主机解析不到：'.$host);
        }
        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                throw new InvalidArgumentException('不允许从内网或本机地址拉取文件：'.$host);
            }
        }

        $curl = [];
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            // 把连接固定到刚校验过的那个地址：否则 curl 会自己再解析一次，两次结果可以不一样
            $pinned = str_contains($ips[0], ':') ? '['.$ips[0].']' : $ips[0];
            $curl[CURLOPT_RESOLVE] = [$host.':'.$port.':'.$pinned];
        }

        return ['url' => $url, 'via_gateway' => false, 'curl' => $curl];
    }

    private function checkRelative(string $url): string
    {
        $path = (string) strtok($url, '?#');
        $ok = false;
        foreach (self::RELATIVE_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix) && strlen($path) > strlen($prefix)) {
                $ok = true;
                break;
            }
        }
        if (! $ok) {
            throw new InvalidArgumentException('相对地址只支持 /storage/ 和 /api/v1/oss/ 下的文件');
        }
        // 网关和它后面的服务会各自再解码一次，所以编码过的 . / \ % 一律不收，不去猜对方怎么规范化
        if (str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, '//')
            || preg_match('/%(2e|2f|5c|25|00)/i', $path)) {
            throw new InvalidArgumentException('文件地址不合法');
        }
        if (str_contains($url, '#')) {
            throw new InvalidArgumentException('文件地址不合法');
        }

        return $url;
    }

    private function allowed(string $host, int $port, string $scheme): bool
    {
        foreach ($this->allowHosts as $entry) {
            $entry = strtolower(trim((string) $entry));
            if ($entry === '') {
                continue;
            }
            // host:port（IPv6 字面量写成 [::1]:port）；没写端口就只放行协议默认端口
            if (preg_match('/^(\[[^\]]+\]|[^:]+):(\d{1,5})$/', $entry, $m)) {
                if (trim($m[1], '[]') === $host && (int) $m[2] === $port) {
                    return true;
                }

                continue;
            }
            if (trim($entry, '[]') === $host && $port === ($scheme === 'https' ? 443 : 80)) {
                return true;
            }
        }

        return false;
    }

    /** 是不是可以对外访问的公网地址（回环、私网、链路本地、保留段、各种把 v4 包进 v6 的写法都算不是） */
    public static function isPublicIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16) {
            // v4 映射 ::ffff:a.b.c.d：取出里面的 v4 再判
            if (str_starts_with($packed, str_repeat("\x00", 10)."\xff\xff")) {
                return self::isPublicIp((string) inet_ntop(substr($packed, 12, 4)));
            }
            /*
             * 其余 IPv6 用白名单而不是黑名单（复核 R2-17）：只有全球单播 2000::/3 算公网。
             * ::/8（回环、v4 兼容）、NAT64（64:ff9b::/96、64:ff9b:1::/48）、fc00::/7、fe80::/10、fec0::/10、ff00::/8 自然都在外面。
             */
            if ((ord($packed[0]) & 0xE0) !== 0x20) {
                return false;
            }
            // 2000::/3 里仍不能当公网用的：内嵌 v4 的隧道前缀（6to4、Teredo）和文档 / 测试保留段
            foreach ([['2002::', 16], ['2001::', 32], ['2001:db8::', 32], ['2001:2::', 48], ['2001:10::', 28], ['2001:20::', 28], ['3fff::', 20]] as [$net, $bits]) {
                $netPacked = (string) inet_pton($net);
                $bytes = intdiv($bits, 8);
                $rest = $bits % 8;
                $mask = $rest === 0 ? 0 : (0xFF << (8 - $rest)) & 0xFF;
                if (strncmp($packed, $netPacked, $bytes) === 0 && ($rest === 0 || (ord($packed[$bytes]) & $mask) === (ord($netPacked[$bytes]) & $mask))) {
                    return false;
                }
            }

            return true;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $long = ip2long($ip);
        // PHP 的保留段标志不含运营商级 NAT（100.64.0.0/10）、基准测试段（198.18.0.0/15）和组播，补上
        foreach ([['100.64.0.0', 10], ['198.18.0.0', 15], ['192.0.0.0', 24], ['224.0.0.0', 4]] as [$net, $bits]) {
            $mask = -1 << (32 - $bits);
            if (($long & $mask) === (ip2long($net) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private static function dnsResolve(string $host): array
    {
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        foreach (is_array($records) ? $records : [] as $r) {
            if (! empty($r['ip'])) {
                $ips[] = (string) $r['ip'];
            } elseif (! empty($r['ipv6'])) {
                $ips[] = (string) $r['ipv6'];
            }
        }
        if ($ips === []) {
            // dns_get_record 不读 /etc/hosts，兜一次系统解析
            $v4 = @gethostbynamel($host);
            $ips = is_array($v4) ? $v4 : [];
        }
        // v4 排前面：固定解析时优先用 v4，线上机器不一定有 v6 出口
        usort($ips, static fn (string $a, string $b): int => str_contains($a, ':') <=> str_contains($b, ':'));

        return array_values(array_unique($ips));
    }
}
