<?php

namespace App\Hs;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * 平台 SDK（ai-locked）：沙箱里访问平台数据的唯一通道。
 * 走 unix socket（nginx 监听 /run/hs/gw/gateway.sock → 控制面 /internal/v1/*），服务账号 Bearer；
 * 哪些能调由控制面 scope 决定，关掉就是 403 HS_SCOPE_DENIED。
 */
final class PlatformClient
{
    /** @param array<string, mixed> $cfg config('hs.platform') */
    public function __construct(private readonly array $cfg) {}

    /** @return array<string, mixed> */
    public function whoami(): array
    {
        return $this->get('/whoami');
    }

    /**
     * 企业成员搜索（只回 user_id / display_name / level / 部门，不回手机号）。
     *
     * @param  list<int>  $ids
     * @return array{items: list<array<string, mixed>>}
     */
    public function users(?Identity $onBehalf, string $keyword = '', ?int $deptId = null, array $ids = [], int $limit = 50): array
    {
        $q = array_filter(['keyword' => $keyword, 'dept_id' => $deptId, 'ids' => $ids ? implode(',', $ids) : null, 'limit' => $limit], fn ($v) => $v !== null && $v !== '');

        return $this->get('/users', $q, $onBehalf);
    }

    /** @return array{items: list<array<string, mixed>>} */
    public function orgTree(?Identity $onBehalf = null): array
    {
        return $this->get('/org/tree', [], $onBehalf);
    }

    /**
     * 解析某成员在本系统的权限点与数据范围。
     *
     * @return array{user: array<string, mixed>, permissions: array<string, string>, ttl: int}
     */
    public function resolvePermissions(int $userId): array
    {
        $r = $this->get('/perms/resolve', ['user_id' => $userId]);
        $r['permissions'] = (array) ($r['permissions'] ?? []);

        return $r;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = [], ?Identity $onBehalf = null): array
    {
        $resp = $this->http($onBehalf)->get($this->cfg['base_url'].$path, $query);

        return $this->unwrap($resp);
    }

    private function http(?Identity $onBehalf): PendingRequest
    {
        $req = Http::timeout((int) $this->cfg['timeout'])
            ->acceptJson()
            ->withToken((string) $this->cfg['token']);
        if ($onBehalf !== null) {
            $req = $req->withHeaders(['X-HS-On-Behalf' => (string) $onBehalf->userId]);
        }
        $socket = (string) $this->cfg['socket'];
        if ($socket !== '') {
            $req = $req->withOptions(['curl' => [CURLOPT_UNIX_SOCKET_PATH => $socket]]);
        }

        return $req;
    }

    /** @return array<string, mixed> */
    private function unwrap(Response $resp): array
    {
        if ($resp->successful()) {
            return (array) $resp->json();
        }
        $code = (string) ($resp->json('code') ?? 'HS_PLATFORM_ERROR');
        $msg = (string) ($resp->json('message') ?? ('平台接口 http '.$resp->status()));
        throw new HsException($code, $msg, $resp->status() === 403 ? 403 : 502, ['scope' => $resp->json('scope')]);
    }
}
