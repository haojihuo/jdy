<?php

namespace App\Tools\Runtime;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 小工具抓取外部地址（图片 / 附件）的统一出口，ImageFetcher 与 FileFetcher 共用（审计 Z-046）。
 *
 * 原来两个 Fetcher 各有一份「防内网」检查，有四个洞：
 *   1. 自动跟随重定向，只校验第一跳 —— 公网地址 302 到 127.0.0.1 就进来了；
 *   2. 带方括号的 IPv6 字面量（含 v4 映射的回环地址 [::ffff:127.0.0.1]）被当成「不是 IP」放行；
 *   3. 先解析检查、再由 HTTP 客户端重新解析，中间可以换解析结果（DNS 重绑定）；
 *   4. 解析失败当成「不是内网」放行。
 * 现在：
 *   - 关掉自动重定向，自己一跳一跳跟（最多 MAX_REDIRECTS 跳），每一跳都重新过全部校验；
 *   - 主机名只解析一次，把连接固定到校验过的那个 IP（CURLOPT_RESOLVE），HTTP 客户端不再自己解析；
 *   - 去掉方括号再判 IP；v4 映射地址取出内嵌的 v4 再判；IPv6 只认全球单播 2000::/3（并排除 6to4 / Teredo 等内嵌 v4 的前缀）；
 *     回环、私网、链路本地、保留段、运营商 NAT 段一律拒绝；
 *   - 解析不出来 = 拒绝。
 * 白名单域名（本站、OSS、AI_TOOL_IMAGE_ALLOW_HOSTS）可以解析到内网（内网部署时本站就在内网），
 * 但端口必须和配置的一致，不能借白名单域名去探同一台机器的其它端口。
 * 白名单之外的公网地址是否允许由 tools.fetch.allow_public 决定（默认允许：表单里可能贴外链图）。
 */
class SafeHttpFetcher
{
    public const MAX_REDIRECTS = 2;

    /** @var (callable(string): list<string>)|null 测试用：替换 DNS 解析（主机名 → IP 列表） */
    private static $resolver = null;

    /** @param  (callable(string): list<string>)|null  $resolver */
    public static function resolveUsing(?callable $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * GET 一个地址。校验不过抛 ToolException（400 / 403），网络失败抛 unavailable。
     *
     * @param  string  $what  报错里的称呼：「图片」「文件」
     * @return array{status: int, body: string, content_type: ?string, url: string}
     */
    public function get(string $url, int $timeout, string $what = '文件', int $maxBytes = 0): array
    {
        $current = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->inspect($current, $what);

            try {
                // stream：响应体边读边数，超过上限就停，不把一个超大文件整包读进内存再比大小（复核 R2-18）
                $options = ['allow_redirects' => false, 'stream' => true];
                if ($target['pin'] !== null) {
                    // 固定解析结果：host:port:ip。之后 curl 不会再做 DNS 查询
                    $options['curl'] = [CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.$target['pin']]];
                }
                $response = Http::timeout($timeout)->withOptions($options)->get($current);
            } catch (Throwable $e) {
                // 不把底层错误原文（可能带内网地址、端口探测结果）回给调用者
                // 扩展中心开着：底层错误里有整个地址（可能带签名、令牌），日志只记哪台主机、哪种错
                report(\App\Extensions\ExtName::enabled() ? new \RuntimeException('下载'.$what.'失败：'.$target['host'].' '.$e::class) : $e);
                throw ToolException::own('下载'.$what.'失败，请稍后重试', retryable: true);
            }

            $status = $response->status();
            if ($status >= 300 && $status < 400 && $response->header('Location') !== '') {
                if ($hop === self::MAX_REDIRECTS) {
                    throw ToolException::badRequest($what.'地址重定向次数过多');
                }
                try {
                    $current = (string) UriResolver::resolve(new Uri($current), new Uri($response->header('Location')));
                } catch (Throwable) {
                    throw ToolException::badRequest($what.'地址重定向目标不合法');
                }

                continue;
            }

            return [
                'status' => $status,
                'body' => $this->readBody($response, $maxBytes, $what),
                'content_type' => $response->header('Content-Type') !== '' ? $response->header('Content-Type') : null,
                'url' => $current,
            ];
        }

        throw ToolException::badRequest($what.'地址重定向次数过多');
    }

    /**
     * 读响应体，最多读 $maxBytes（0 = 不限）。超限抛 400，不继续读。
     */
    private function readBody(\Illuminate\Http\Client\Response $response, int $maxBytes, string $what): string
    {
        if ($maxBytes <= 0) {
            return $response->body();
        }
        $tooBig = fn (): ToolException => ToolException::badRequest(sprintf('%s超过 %d MB 上限', $what, (int) ceil($maxBytes / 1024 / 1024)));

        // 对方老实报了长度就不用读了
        $declared = $response->header('Content-Length');
        if ($declared !== '' && ctype_digit($declared) && (int) $declared > $maxBytes) {
            throw $tooBig();
        }

        $stream = $response->toPsrResponse()->getBody();
        $body = '';
        try {
            while (! $stream->eof()) {
                $body .= $stream->read(65536);
                if (strlen($body) > $maxBytes) {
                    throw $tooBig();
                }
            }
        } catch (ToolException $e) {
            throw $e;
        } catch (Throwable $e) {
            report(ErrorText::wrap($e));
            throw ToolException::own('下载'.$what.'失败，请稍后重试', retryable: true);
        } finally {
            $stream->close();
        }

        return $body;
    }

    /**
     * 校验一个地址能不能抓，返回连接要固定到的 IP。
     *
     * @return array{host: string, port: int, pin: ?string}
     */
    public function inspect(string $url, string $what = '文件'): array
    {
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw ToolException::badRequest($what.'地址不合法');
        }
        // parse_url 对 IPv6 字面量保留方括号，去掉才能当 IP 判
        $bare = trim($host, '[]');
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        $listed = $this->allowListed($bare, $port);
        if ($listed === 'port') {
            throw ToolException::forbidden('不允许抓取该端口上的'.$what);
        }

        $isIp = filter_var($bare, FILTER_VALIDATE_IP) !== false;
        if (! $isIp && ($bare === 'localhost' || str_ends_with($bare, '.localhost') || str_ends_with($bare, '.local') || str_ends_with($bare, '.internal'))) {
            throw ToolException::forbidden('不允许抓取内网地址的'.$what);
        }

        $ips = $isIp ? [$bare] : $this->resolve($bare);
        if ($ips === []) {
            throw ToolException::badRequest($what.'地址无法解析');
        }

        if ($listed !== 'ok') {
            if (! (bool) config('tools.fetch.allow_public', true)) {
                throw ToolException::forbidden('只允许抓取本站或白名单域名下的'.$what);
            }
            // 任何一个解析结果落在内网都拒绝（不挑一个「看起来安全」的用）
            foreach ($ips as $ip) {
                if (self::isPrivateIp($ip)) {
                    throw ToolException::forbidden('不允许抓取内网地址的'.$what);
                }
            }
        }

        return ['host' => $bare, 'port' => $port, 'pin' => $isIp ? null : $ips[0]];
    }

    /** 回环 / 私网 / 链路本地 / 保留段 / 运营商 NAT / v4 映射到上述地址 */
    public static function isPrivateIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true; // 不是合法 IP 一律按不安全处理
        }

        if (strlen($packed) === 16) {
            // ::ffff:a.b.c.d（v4 映射）：取出内嵌的 v4 再判
            if (substr($packed, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") {
                $v4 = inet_ntop(substr($packed, 12));

                return $v4 === false || self::isPrivateIp($v4);
            }

            /*
             * 其余 IPv6 用白名单而不是黑名单（复核 R2-17）：只有全球单播 2000::/3 算公网。
             * 这样 ::/8（回环、未指定、v4 兼容）、64:ff9b::/96 与 64:ff9b:1::/48（NAT64）、fc00::/7、fe80::/10、
             * fec0::/10（已废弃的站点本地）、ff00::/8（组播）自然都在外面，不用一段一段列，也不会再漏新的。
             */
            $first = ord($packed[0]);
            if (($first & 0xE0) !== 0x20) {
                return true;
            }
            // 2000::/3 里仍然不能当公网用的：内嵌 v4 的隧道前缀（能把请求带到任意 v4，包括内网）和文档 / 测试保留段
            foreach ([
                ['2002::', 16],       // 6to4，内嵌 v4
                ['2001::', 32],       // Teredo，内嵌 v4
                ['2001:db8::', 32],   // 文档示例
                ['2001:2::', 48],     // 基准测试
                ['2001:10::', 28],    // ORCHID
                ['2001:20::', 28],    // ORCHIDv2
                ['3fff::', 20],       // 文档示例（新）
            ] as [$net, $bits]) {
                if (self::inV6Prefix($packed, (string) inet_pton($net), $bits)) {
                    return true;
                }
            }

            return false;
        }

        $long = ip2long($ip);
        if ($long === false) {
            return true;
        }
        // 100.64.0.0/10（运营商 NAT，云上常用作内网）、192.0.0.0/24、198.18.0.0/15 不在 PHP 的保留段标志里，单独判
        foreach ([['100.64.0.0', 10], ['192.0.0.0', 24], ['198.18.0.0', 15], ['224.0.0.0', 4]] as [$net, $bits]) {
            $mask = -1 << (32 - $bits);
            if (($long & $mask) === (ip2long($net) & $mask)) {
                return true;
            }
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** 两个 16 字节地址的前 $bits 位是否相同 */
    private static function inV6Prefix(string $packed, string $net, int $bits): bool
    {
        $bytes = intdiv($bits, 8);
        if (strncmp($packed, $net, $bytes) !== 0) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }

    /**
     * 白名单判定。
     *
     * @return 'ok'|'port'|'no'  ok = 主机和端口都对；port = 主机在白名单但端口不对；no = 不在白名单
     */
    private function allowListed(string $host, int $port): string
    {
        $hostHit = false;
        foreach ($this->allowEntries() as [$pattern, $ports]) {
            if ($pattern === $host || str_ends_with($host, '.'.$pattern)) {
                $hostHit = true;
                if (in_array($port, $ports, true)) {
                    return 'ok';
                }
            }
        }

        return $hostHit ? 'port' : 'no';
    }

    /**
     * @return list<array{0: string, 1: list<int>}> [主机（小写、无方括号）, 允许的端口]
     */
    private function allowEntries(): array
    {
        $entries = [];
        // 本站 / OSS：端口取配置地址上的端口，没写按协议默认，同时放行另一个协议的默认端口（http ↔ https 跳转）
        foreach (['tools.image.public_base', 'tools.image.oss_public_url'] as $key) {
            $parts = parse_url((string) config($key, ''));
            $h = is_array($parts) ? strtolower(trim((string) ($parts['host'] ?? ''), '[]')) : '';
            if ($h === '') {
                continue;
            }
            $entries[] = [$h, isset($parts['port']) ? [(int) $parts['port']] : [80, 443]];
        }
        // AI_TOOL_IMAGE_ALLOW_HOSTS：元素是 host 或 host:port；不写端口只放行 80 / 443
        foreach ((array) config('tools.image.allow_hosts', []) as $item) {
            if (! is_string($item) || trim($item) === '') {
                continue;
            }
            $item = strtolower(trim($item));
            if (preg_match('/^(.+):(\d{1,5})$/', $item, $m) === 1 && ! str_contains($m[1], ':')) {
                $entries[] = [$m[1], [(int) $m[2]]];
            } else {
                $entries[] = [trim($item, '[]'), [80, 443]];
            }
        }

        return $entries;
    }

    /** @return list<string> */
    private function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return array_values(array_filter((array) (self::$resolver)($host), 'is_string'));
        }
        // 只取 A 记录并把连接固定到它：不解析 AAAA，免得校验的是 v4、连的是 v6
        $ips = @gethostbynamel($host);

        return is_array($ips) ? array_values($ips) : [];
    }
}
