<?php

namespace App\Modules\Promo\Zhenyin;

/**
 * 帧印回调验签（jianji/README.md「回调」）：
 *   X-Zhenyin-Signature: t=<时间戳>,v1=<hex>，hex = HMAC-SHA256(webhook_secret, "<时间戳>.<原始请求体>")
 * 另外：
 *   - 时间戳与本机时间相差超过 PROMO_WEBHOOK_TOLERANCE（默认 300 秒）拒收，防旧包重放；
 *   - X-Zhenyin-Delivery 去重（调用方用 pv_webhook_events 记），同一投递重放只回 200 不再处理。
 * 秘钥没配置时一律拒收（不因为「没配」而放行）。
 */
final class WebhookVerifier
{
    /** @return array{ok:bool, reason:?string} */
    public static function verify(string $header, string $rawBody, ?int $now = null): array
    {
        $secret = (string) config('promo.zhenyin.webhook_secret');
        if ($secret === '') {
            return ['ok' => false, 'reason' => 'secret_not_configured'];
        }
        $t = null;
        $sigs = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't' && ctype_digit($v)) {
                $t = (int) $v;
            } elseif ($k === 'v1' && preg_match('/^[0-9a-f]{64}$/', $v)) {
                $sigs[] = $v;
            }
        }
        if ($t === null || $sigs === []) {
            return ['ok' => false, 'reason' => 'malformed'];
        }
        $now ??= time();
        if (abs($now - $t) > (int) config('promo.zhenyin.webhook_tolerance', 300)) {
            return ['ok' => false, 'reason' => 'stale'];
        }
        $expected = hash_hmac('sha256', $t.'.'.$rawBody, $secret);
        foreach ($sigs as $s) {
            if (hash_equals($expected, $s)) {
                return ['ok' => true, 'reason' => null];
            }
        }

        return ['ok' => false, 'reason' => 'bad_signature'];
    }

    /** 测试与 mock 服务用：按帧印的算法签一个头 */
    public static function sign(string $secret, string $rawBody, int $t): string
    {
        return 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$rawBody, $secret);
    }
}
