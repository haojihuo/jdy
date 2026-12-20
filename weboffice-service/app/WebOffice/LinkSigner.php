<?php

namespace App\WebOffice;

/**
 * 给 WPS 集群用的直链（拉文件 / 推保存）签名：路径 + 过期时间 + 自定义参数，HMAC-SHA256(APP_KEY)。
 * 这些直链没有用户态，只靠签名和短有效期保护。
 */
final class LinkSigner
{
    public function __construct(private readonly string $secret) {}

    /**
     * @param  array<string, string|int>  $params
     */
    public function sign(string $path, int $expiresAt, array $params = []): string
    {
        return hash_hmac('sha256', $this->payload($path, $expiresAt, $params), $this->secret);
    }

    /**
     * @param  array<string, string|int>  $params
     */
    public function verify(string $path, int $expiresAt, array $params, string $sig, ?int $now = null): bool
    {
        if ($expiresAt < ($now ?? time())) {
            return false;
        }

        return hash_equals($this->sign($path, $expiresAt, $params), $sig);
    }

    /**
     * @param  array<string, string|int>  $params
     */
    public function url(string $base, string $path, int $expiresAt, array $params = []): string
    {
        $query = $params + ['exp' => $expiresAt, 'sig' => $this->sign($path, $expiresAt, $params)];

        return rtrim($base, '/').$path.'?'.http_build_query($query);
    }

    /**
     * @param  array<string, string|int>  $params
     */
    private function payload(string $path, int $expiresAt, array $params): string
    {
        ksort($params);

        return $path."\n".$expiresAt."\n".http_build_query($params);
    }
}
