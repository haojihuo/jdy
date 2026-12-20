<?php

namespace App\Research\Search;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * 网页抓取：Kimi /v1/tools/fetch {url} -> {markdown,...}。
 * 抓取前过白 / 黑名单（防 SSRF：内网、元数据地址、本机服务器一律拒绝）。
 */
final class KimiFetcher
{
    public function __construct(
        private readonly array $cfg,
        private readonly array $denylist = [],
        private readonly array $allowlist = [],
        private readonly int $timeout = 60,
    ) {}

    public static function fromConfig(?array $cfg = null): self
    {
        $cfg ??= (array) config('search');

        return new self(
            (array) ($cfg['providers']['kimi'] ?? []),
            (array) ($cfg['fetch_denylist'] ?? []),
            (array) ($cfg['fetch_allowlist'] ?? []),
            max(30, (int) ($cfg['timeout'] ?? 30) * 2),
        );
    }

    public function configured(): bool
    {
        return ! empty($this->cfg['key']);
    }

    public function allowed(string $url): bool
    {
        $u = parse_url($url);
        $scheme = strtolower((string) ($u['scheme'] ?? ''));
        $host = strtolower((string) ($u['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }
        foreach ($this->denylist as $d) {
            $d = strtolower(trim((string) $d));
            if ($d !== '' && ($host === $d || str_ends_with($host, '.'.$d))) {
                return false;
            }
        }
        if ($this->allowlist !== []) {
            foreach ($this->allowlist as $a) {
                $a = strtolower(trim((string) $a));
                if ($a !== '' && ($host === $a || str_ends_with($host, '.'.$a))) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    /** @return array{url:string, title:string, markdown:string, length:int} */
    public function fetch(string $url): array
    {
        if (! $this->allowed($url)) {
            throw new InvalidArgumentException("抓取被策略拒绝：{$url}");
        }
        if (! $this->configured()) {
            throw new RuntimeException('Kimi fetch 未配置密钥');
        }
        $resp = Http::withToken((string) $this->cfg['key'])->acceptJson()->timeout($this->timeout)
            ->post((string) $this->cfg['fetch_url'], ['url' => $url]);
        if (! $resp->successful()) {
            throw new RuntimeException("抓取失败 HTTP {$resp->status()}: ".mb_substr($resp->body(), 0, 200));
        }
        $j = (array) $resp->json();
        $md = (string) ($j['markdown'] ?? $j['content'] ?? '');

        return [
            'url' => $url,
            'title' => (string) ($j['title'] ?? ''),
            'markdown' => $md,
            'length' => mb_strlen($md),
        ];
    }
}
