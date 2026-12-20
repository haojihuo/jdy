<?php

namespace App\SiteAi\Reference;

/**
 * 抓一跳（不跟随跳转）。连接钉在 UrlGuard 给出的 IP 上（CURLOPT_RESOLVE），不走代理，只认 http / https，
 * 超过 $maxBytes 立即掐断。测试里换成假的。
 */
class HttpTransport
{
    /**
     * @param  array{url: string, scheme: string, host: string, port: int, ip: string}  $target
     * @return array{status: int, location: ?string, content_type: string, body: string, too_large: bool}
     *
     * @throws ReferenceRejected
     */
    public function fetch(array $target, float $timeout, int $maxBytes, string $userAgent): array
    {
        if (! function_exists('curl_init')) {
            throw new ReferenceRejected('服务器不支持抓取参考网址');
        }
        $body = '';
        $tooLarge = false;
        $headers = [];
        $ip = str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'];
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $target['url'],
            CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.$ip],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_CONNECTTIMEOUT_MS => (int) max(500, min($timeout, 5) * 1000),
            CURLOPT_TIMEOUT_MS => (int) max(500, $timeout * 1000),
            CURLOPT_MAXFILESIZE => $maxBytes,
            CURLOPT_USERAGENT => $userAgent,
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.1', 'Accept-Language: zh-CN,zh;q=0.9'],
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$body, &$tooLarge, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;

                    return 0; // 掐断
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($ok === false && ! $tooLarge) {
            throw new ReferenceRejected($errno === CURLE_OPERATION_TIMEDOUT ? '参考网址打开超时（8 秒）' : '参考网址打不开');
        }

        return [
            'status' => $status,
            'location' => $headers['location'] ?? null,
            'content_type' => strtolower($headers['content-type'] ?? ''),
            'body' => $body,
            'too_large' => $tooLarge,
        ];
    }
}
