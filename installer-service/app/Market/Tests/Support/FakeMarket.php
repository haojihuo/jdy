<?php

namespace App\Market\Tests\Support;

use App\Market\Support\MarketClient;
use App\Support\InstallerException;

/** market 替身：安装令牌按表核（一次性），事件收进数组 */
final class FakeMarket extends MarketClient
{
    /** @var array<string, array> token → verify 结果 */
    public array $tokens = [];

    /** @var list<array> */
    public array $events = [];

    public bool $down = false;

    /** @var list<int>|int|string install-check：召回的版本；数字 = 按这个状态码报错；字符串 = 看不懂的返回 */
    public array|int|string $recalled = [];

    public int $checks = 0;

    public function issue(string $token, int $company, int $license, string $sha, string $mode = 'COPY', int $version = 9): string
    {
        $this->tokens[$token] = ['company_id' => $company, 'license_id' => $license, 'version_id' => $version, 'package_sha256' => $sha, 'mode' => $mode];

        return $token;
    }

    public function platformInfo(): ?array
    {
        return null;
    }

    /** @return list<array> */
    public function ofType(string $type): array
    {
        return array_values(array_filter($this->events, static fn ($e) => $e['type'] === $type));
    }

    protected function call(string $method, string $path, array $body): array
    {
        if ($this->down) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', 'market down', 503);
        }
        if (str_contains($path, 'install-check')) {
            $this->checks++;
            if (is_int($this->recalled)) {
                throw new InstallerException($this->recalled === 404 ? 'NOT_FOUND' : 'UPSTREAM_UNAVAILABLE', 'x', $this->recalled);
            }

            return is_string($this->recalled) ? ['value' => $this->recalled] : ['recalled' => $this->recalled];
        }
        if (str_contains($path, 'install-token/verify')) {
            $t = $this->tokens[$body['token'] ?? ''] ?? null;
            unset($this->tokens[$body['token'] ?? '']);
            if ($t === null) {
                throw new InstallerException('INSTALL_TOKEN_INVALID', '令牌无效或已用过', 403);
            }

            return $t;
        }
        $this->events[] = $body;

        return ['accepted' => true];
    }
}
