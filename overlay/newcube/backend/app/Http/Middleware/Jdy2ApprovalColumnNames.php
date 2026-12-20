<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（走查-主线 第 1 条）：审批单据带上自己的栏目名 column_name。
 *
 * 电脑端的审批列表和详情要显示栏目名，原来去读搭建用的栏目接口，没有搭建权限的员工和审批人拿到 403，标题只剩一串编号。
 * 这里只看审批服务已经判过权限、确实回给本人的单据：按单据的（系统，栏目）补一个名字，别的栏目名、系统名一律不带出去。
 * 搭建接口的权限不变。企业号只取登录态；问不到名字时原样返回，前端显示「审批单 + 编号」。
 */
class Jdy2ApprovalColumnNames
{
    private const MAX_SYSTEMS = 50;

    private const TTL = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200 || config('atomic.mode') !== 'remote') {
            return $response;
        }
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        $data = $response->getData();
        $rows = is_array($data->items ?? null) ? $data->items : [$data];
        $rows = array_filter($rows, static fn ($r) => is_object($r) && (int) ($r->system_id ?? 0) > 0 && (int) ($r->column_id ?? 0) > 0);
        if ($companyId <= 0 || $userId <= 0 || $rows === []) {
            return $response;
        }

        try {
            $systems = array_slice(array_values(array_unique(array_map(static fn ($r) => (int) $r->system_id, $rows))), 0, self::MAX_SYSTEMS);
            $names = $this->names($companyId, $userId, $systems);
        } catch (\Throwable) {
            return $response;
        }
        $hit = false;
        foreach ($rows as $row) {
            $name = $names[(int) $row->system_id][(int) $row->column_id] ?? null;
            if (is_string($name)) {
                $row->column_name = $name;
                $hit = true;
            }
        }

        return $hit ? $response->setData($data) : $response;
    }

    /**
     * @param  list<int>  $systems
     * @return array<int, array<int, string>> 系统 id => 栏目 id => 名字
     */
    private function names(int $companyId, int $userId, array $systems): array
    {
        $key = static fn (int $sid): string => "jdy2:approval_column_names:{$companyId}:{$sid}";
        $out = [];
        foreach ($systems as $sid) {
            $hit = Cache::get($key($sid));
            if (is_array($hit)) {
                $out[$sid] = $hit;
            }
        }
        $missing = array_values(array_diff($systems, array_keys($out)));
        if ($missing === []) {
            return $out;
        }
        $base = rtrim((string) config('atomic.company_url'), '/');
        $headers = ['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId];
        $replies = Http::pool(static fn (Pool $pool) => array_map(
            static fn (int $sid) => $pool->as((string) $sid)->acceptJson()->timeout(5)->withHeaders($headers)->get("{$base}/api/v1/system-apps/{$sid}/columns"),
            $missing
        ));
        foreach ($missing as $sid) {
            $r = $replies[(string) $sid] ?? null;
            if (! $r instanceof \Illuminate\Http\Client\Response || ! $r->successful()) {
                continue; // 不缓存失败，下次再问
            }
            $list = $r->json('data') ?? $r->json();
            $map = [];
            foreach (is_array($list) ? $list : [] as $c) {
                $name = is_array($c) ? trim((string) ($c['name'] ?? '')) : '';
                if ($name !== '' && (int) ($c['id'] ?? 0) > 0) {
                    $map[(int) $c['id']] = $name;
                }
            }
            $out[$sid] = $map;
            Cache::put($key($sid), $map, self::TTL);
        }

        return $out;
    }
}
