<?php

namespace App\Pipeline;

use App\Deploy\DeployService;
use App\Gateway\IdentitySigner;
use App\Models\HsSystem;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 自检第七项：沙箱冒烟。部署完成（DeployService 已等到 /healthz）后，经容器入口 socket 直接打接口（和 nginx 走同一条路，
 * 身份头由控制面用该系统的 identity_secret 签）：
 *   每个 GET 列表接口：匿名 → 401；企业超管 → 200；员工对「默认级别不含 employee」的接口 → 403。
 * 不打写接口（会产生数据）。
 */
final class Smoke
{
    public function __construct(private readonly DeployService $deploy, private readonly IdentitySigner $signer) {}

    /**
     * @param  array<string, mixed>  $spec
     * @return array{ok: bool, detail: string, files: list<string>, cases: list<array{path: string, who: string, expect: int, got: int|string, ok: bool}>}
     */
    public function run(HsSystem $system, array $spec): array
    {
        $system->refresh();
        $secret = (string) $system->serviceAccount?->identity_secret;
        $sock = $this->deploy->webSocketPath($system);
        $base = "/hs/{$system->slug}";
        $permLevels = [];
        foreach ((array) ($spec['permissions'] ?? []) as $p) {
            $permLevels[$p['key']] = (array) (($p['default'] ?? [])['levels'] ?? []);
        }
        $cases = [];
        $health = $this->hit($sock, 'GET', "{$base}/healthz", []);
        $cases[] = ['path' => '/healthz', 'who' => '-', 'expect' => 200, 'got' => $health, 'ok' => $health === 200];
        foreach (CodeSpec::endpoints($spec) as $ep) {
            if ($ep['method'] !== 'GET' || str_contains($ep['path'], '{')) {
                continue;
            }
            $uri = "{$base}/api".$ep['path'];
            $got = $this->hit($sock, 'GET', $uri, []);
            $cases[] = ['path' => $ep['path'], 'who' => '匿名', 'expect' => 401, 'got' => $got, 'ok' => $got === 401];
            if ($secret !== '') {
                $got = $this->hit($sock, 'GET', $uri, $this->signer->headers($secret, ['user_id' => 1, 'company_id' => $system->company_id, 'user_name' => '冒烟·超管', 'level' => 'super_admin', 'dept_ids' => [], 'primary_dept_id' => null], 'GET', $uri));
                $cases[] = ['path' => $ep['path'], 'who' => '超管', 'expect' => 200, 'got' => $got, 'ok' => $got === 200];
                $perm = $ep['permission'] ?? null;
                if ($perm !== null && isset($permLevels[$perm]) && ! in_array('employee', $permLevels[$perm], true)) {
                    $got = $this->hit($sock, 'GET', $uri, $this->signer->headers($secret, ['user_id' => 999999, 'company_id' => $system->company_id, 'user_name' => '冒烟·员工', 'level' => 'employee', 'dept_ids' => [], 'primary_dept_id' => null], 'GET', $uri));
                    $cases[] = ['path' => $ep['path'], 'who' => '员工（无权限）', 'expect' => 403, 'got' => $got, 'ok' => $got === 403];
                }
            }
        }
        $bad = array_values(array_filter($cases, fn (array $c): bool => ! $c['ok']));
        $detail = $bad === []
            ? '冒烟 '.count($cases).' 项全部通过'
            : "沙箱冒烟失败（接口的鉴权 / 数据范围行为与规格不符）：\n- ".implode("\n- ", array_map(fn (array $c): string => "GET {$c['path']} 以「{$c['who']}」请求：期望 {$c['expect']}，实际 {$c['got']}", $bad));
        $files = $bad === [] ? [] : ['routes/business.php', 'hardsys.json'];
        foreach ($bad as $c) {
            foreach (CodeSpec::endpoints($spec) as $ep) {
                if ($ep['path'] === $c['path']) {
                    $files[] = "app/Http/Controllers/Biz/{$ep['controller']}.php";
                }
            }
        }

        return ['ok' => $bad === [], 'detail' => $detail, 'files' => array_values(array_unique($files)), 'cases' => $cases];
    }

    /** @param array<string, string> $headers */
    private function hit(string $sock, string $method, string $uri, array $headers): int|string
    {
        try {
            $r = Http::timeout(max(3, (int) config('hardsys.pipeline.smoke_timeout', 10)))
                ->withOptions(['curl' => [CURLOPT_UNIX_SOCKET_PATH => $sock]])
                ->withHeaders($headers + ['Accept' => 'application/json'])
                ->send($method, 'http://hs-sandbox'.$uri);

            return $r->status();
        } catch (Throwable $e) {
            return mb_substr($e->getMessage(), 0, 80);
        }
    }
}
