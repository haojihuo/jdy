<?php

namespace App\SiteDomain\Services;

/**
 * 从平台这边敲一下官网机的回源端口。只看通不通、TLS 能不能握手，不发请求、不带密钥。
 * 和 CDN 密钥是两件事：密钥对不对看 account 那一步，端口放没放行看这一步。
 * 注意这是「平台 → 官网机」，机房对 CDN 节点的放行要等真实回源才能确认。
 */
class OriginProbe
{
    /** @return array{ok: ?bool, code: ?string, message: string} ok=null 表示没有测 */
    public function check(array $origin): array
    {
        [$host, $port, $tls] = [(string) $origin['host'], (int) $origin['port'], $origin['scheme'] === 'https'];
        if ($host === '') {
            return ['ok' => null, 'code' => null, 'message' => '还没填官网机地址，没有测'];
        }
        $ip = filter_var($host, FILTER_VALIDATE_IP) !== false ? $host : (string) (gethostbynamel($host)[0] ?? '');
        if ($ip === '') {
            return ['ok' => false, 'code' => 'ORIGIN_DNS_FAILED', 'message' => '官网机域名解析不到地址'];
        }
        $flags = app()->environment('testing') ? 0 : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
            return ['ok' => false, 'code' => 'ORIGIN_NOT_PUBLIC', 'message' => '官网机域名解析到了内网地址，CDN 连不到'];
        }
        $at = (str_contains($ip, ':') ? "[$ip]" : $ip).':'.$port;
        $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => ($origin['host_header'] ?? '') ?: $host]]);
        $s = @stream_socket_client('tcp://'.$at, $errno, $err, 5, STREAM_CLIENT_CONNECT, $ctx);
        if ($s === false && ! config('site_domain.origin_probe', true)) {
            return ['ok' => null, 'code' => 'ORIGIN_PROBE_SKIPPED', 'message' => "这台服务器连不到官网机的 $port 端口。机房会拦境外来源，开发环境连不上是正常的，不代表配置有错；请在正式站点「测试连接」"];
        }
        if ($s === false) {
            return $errno === 111 || $errno === 61
                ? ['ok' => false, 'code' => 'ORIGIN_PORT_REFUSED', 'message' => "官网机能到，但 $port 端口没有服务在听。和 CDN 密钥无关，请检查官网机上的网站服务"]
                : ['ok' => false, 'code' => 'ORIGIN_PORT_BLOCKED', 'message' => "连不上官网机的 $port 端口：可能是机房没放行，或官网机防火墙没放行平台地址。和 CDN 密钥无关，请找机房或运维"];
        }
        if ($tls) {
            stream_set_timeout($s, 5);
            $ok = @stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            fclose($s);
            if ($ok !== true) {
                return ['ok' => false, 'code' => 'ORIGIN_TLS_FAILED', 'message' => "$port 端口通了，但不是 HTTPS 或证书没装好。请核对回源协议"];
            }
        } else {
            fclose($s);
        }

        return ['ok' => true, 'code' => null, 'message' => "$port 端口已通".($tls ? '，HTTPS 正常' : '').'（从平台测的；CDN 节点能不能连，要等接入第一个域名后确认）'];
    }
}
