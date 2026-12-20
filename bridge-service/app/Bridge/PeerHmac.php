<?php

namespace App\Bridge;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * 系统间调用的 HMAC-SHA256 请求签名。
 *
 * 入站（普惠智巡 → /bridge/v1/*）：头 X-Bridge-System / X-Bridge-Timestamp / X-Bridge-Nonce / X-Bridge-Signature(sha256=hex)，
 * canonical 串按 config('bridge.hmac.canonical') 模板拼，path 用公网路径（含 /bridge-api 前缀）。
 * 头名、模板、时间戳单位都可配，以便和《对接契约v1》逐字对齐。
 *
 * 防重放（审计 Z-095）：验签通过后把签名记一次缓存（有效期 = 两倍时间窗），同一个签名再出现即 401。
 * 签名覆盖时间戳、方法、目标和 body，原样重放的请求签名必然相同；对端合法重试必须重新取时间戳并重新签名。
 * nonce 带了就校验格式并同样去重。默认的 canonical 串不含 nonce（攻击者重放时可以随手换一个），所以单靠 nonce 去重防不住，
 * 真正起作用的是按签名去重；等和对端约定把 nonce 拼进 canonical（nonce_in_canonical）之后，nonce 自动变成必填。
 * require_nonce 单独做成开关、默认关：现行契约的请求可以不带 X-Bridge-Nonce（见 tests/Feature/ContractV11Test），
 * 一上来就强制会让对端所有推送 401（对端对 401 标 DEAD 不重试）。
 */
final class PeerHmac
{
    /** @param array<string, mixed> $cfg config('bridge.hmac') */
    public function __construct(
        private readonly array $cfg,
        private readonly string $peerCode,
        private readonly string $inboundSecret,
        private readonly string $outboundSecret,
        private readonly string $publicPrefix,
    ) {}

    /**
     * @return array{system: string, timestamp: string, nonce: string}
     *
     * @throws BridgeException
     */
    public function verify(Request $request): array
    {
        if ($this->inboundSecret === '') {
            throw new BridgeException('BRIDGE_NOT_CONFIGURED', '桥未配置 BRIDGE_INBOUND_SECRET', 503);
        }
        $system = trim((string) $request->header($this->h('header_system'), ''));
        $timestamp = trim((string) $request->header($this->h('header_timestamp'), ''));
        $nonce = trim((string) $request->header($this->h('header_nonce'), ''));
        $signature = trim((string) $request->header($this->h('header_signature'), ''));

        if ($system !== $this->peerCode) {
            throw BridgeException::unauthorized('HMAC_SYSTEM_MISMATCH', '调用方系统编码不正确');
        }
        if ($timestamp === '' || ! is_numeric($timestamp)) {
            throw BridgeException::unauthorized('HMAC_TIMESTAMP_MISSING', '缺少时间戳');
        }
        $ts = (int) $timestamp;
        if (($this->cfg['timestamp_unit'] ?? 's') === 'ms' || $ts > 100000000000) {
            $ts = intdiv($ts, 1000);
        }
        if (abs(time() - $ts) > (int) ($this->cfg['skew'] ?? 300)) {
            throw BridgeException::unauthorized('HMAC_TIMESTAMP_SKEW', '请求时间戳超出允许窗口');
        }
        if ($signature === '') {
            throw BridgeException::unauthorized('HMAC_SIGNATURE_MISSING', '缺少签名');
        }
        $requireNonce = (bool) ($this->cfg['require_nonce'] ?? false) || (bool) ($this->cfg['nonce_in_canonical'] ?? false);
        if ($nonce === '' && $requireNonce) {
            throw BridgeException::unauthorized('HMAC_NONCE_MISSING', '缺少 nonce');
        }
        // nonce 要拿来当缓存键，限定字符集和长度，避免超长值或怪字符
        if ($nonce !== '' && ! preg_match('/^[A-Za-z0-9._:+\/=-]{1,128}$/', $nonce)) {
            throw BridgeException::unauthorized('HMAC_NONCE_INVALID', 'nonce 格式不正确（最长 128 位，字母数字及 . _ : + / = -）');
        }
        $prefix = (string) ($this->cfg['signature_prefix'] ?? '');
        if ($prefix !== '' && str_starts_with(strtolower($signature), strtolower($prefix))) {
            $signature = substr($signature, strlen($prefix));
        }
        $expected = $this->compute(
            $request->getMethod(),
            $this->publicPath($request),
            $request->getQueryString() ?? '',
            $timestamp,
            $nonce,
            (string) $request->getContent(),
            $this->inboundSecret
        );
        if (! hash_equals($expected, strtolower($signature))) {
            throw BridgeException::unauthorized('HMAC_BAD_SIGNATURE', '请求签名不正确');
        }
        // 验签通过之后才记，没有密钥的人不能靠乱发请求把别人的 nonce 占掉。
        // Cache::add 是「不存在才写入」，两个并发的相同请求只有一个能成功
        // GET（只有 ping）是只读的，重放没有后果，不去重——免得对端探活在同一秒内连发两次被误拒
        if ((bool) ($this->cfg['replay_guard'] ?? true) && ! $request->isMethodSafe()) {
            // 复核 R2-27：多留 60 秒。时间窗是正负 skew，去重记录恰好活 2×skew 的话，卡在边界那一秒的请求可以重放一次
            $ttl = max(60, 2 * (int) ($this->cfg['skew'] ?? 300)) + 60;
            $fresh = Cache::add('bridge:hmac:sig:'.$expected, 1, $ttl)
                && ($nonce === '' || Cache::add('bridge:hmac:nonce:'.hash('sha256', $system.'|'.$nonce), 1, $ttl));
            if (! $fresh) {
                throw BridgeException::unauthorized('HMAC_REPLAY', '该请求已处理过（签名或 nonce 重复），请重新取时间戳并签名后再发');
            }
        }

        return ['system' => $system, 'timestamp' => $timestamp, 'nonce' => $nonce];
    }

    /**
     * 给调普惠智巡 /api/bridge/v1/* 用的签名头。
     *
     * @return array<string, string>
     */
    public function signHeaders(string $method, string $path, string $query, string $body, string $selfCode): array
    {
        $ts = (string) ((($this->cfg['timestamp_unit'] ?? 's') === 'ms') ? (int) (microtime(true) * 1000) : time());
        $nonce = bin2hex(random_bytes(12));
        $sig = $this->compute($method, $path, $query, $ts, $nonce, $body, $this->outboundSecret);

        return [
            $this->h('header_system') => $selfCode,
            $this->h('header_timestamp') => $ts,
            $this->h('header_nonce') => $nonce,
            $this->h('header_signature') => ((string) ($this->cfg['signature_prefix'] ?? '')).$sig,
        ];
    }

    public function compute(string $method, string $path, string $query, string $timestamp, string $nonce, string $body, string $secret): string
    {
        $template = (string) ($this->cfg['canonical'] ?? '{timestamp}\n{method}\n{target}\n{body_sha256}');
        $template = str_replace(['\\n', '\\t'], ["\n", "\t"], $template);
        // 与对端约定好之后打开：nonce 进签名（模板里已经自己写了 {nonce} 的不重复追加）
        if ((bool) ($this->cfg['nonce_in_canonical'] ?? false) && ! str_contains($template, '{nonce}')) {
            $template .= "\n{nonce}";
        }
        $canonical = strtr($template, [
            '{method}' => strtoupper($method),
            '{path}' => $path,
            '{query}' => $query,
            '{target}' => $query !== '' ? $path.'?'.$query : $path,
            '{timestamp}' => $timestamp,
            '{nonce}' => $nonce,
            '{body}' => $body,
            '{body_sha256}' => hash('sha256', $body),
            '{body_md5}' => md5($body),
        ]);

        return hash_hmac('sha256', $canonical, $secret);
    }

    /** 公网路径：nginx 去掉了 /bridge-api，签名按 /bridge-api/bridge/v1/events 还原 */
    public function publicPath(Request $request): string
    {
        $path = '/'.ltrim($request->getPathInfo(), '/');
        $forwarded = trim((string) $request->header('X-Forwarded-Prefix', ''));
        $prefix = $forwarded !== '' ? '/'.trim($forwarded, '/') : $this->publicPrefix;
        if ($prefix === '/' || str_starts_with($path, $prefix.'/')) {
            return $path;
        }

        return $prefix.$path;
    }

    private function h(string $key): string
    {
        return (string) ($this->cfg[$key] ?? '');
    }
}
