<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay 新增文件（G5，缺口第 5 项）：聚合页运行态「已发布版」和它的数据。
 * 路由由 Jdy2AggregatePageServiceProvider 注册（不改上游 routes/api.php）。
 *
 *   GET /api/v1/system-apps/{s}/columns/{c}/aggregate/published        透传 company-service（照 dashboard/published）：
 *       系统访问成员 + 栏目发布可见性；企业超管不受可见性限制。未发布 200 + schema=null。
 *   GET /api/v1/system-apps/{s}/columns/{c}/aggregate/published/data   已发布聚合页的表格数据（page / per_page ≤ 100）。
 *
 * 员工原来看不到：一是没有 published 接口（前端写死 null）；二是数据走数据工厂通用接口 /data-factory/flows/{id}/output-data，
 * 要「数据工厂」菜单（Jdy2DataFactoryGuard），员工一律 403。这里在网关核对完权限后，用数据工厂的内部只读接口取数。
 *
 * 页内数据「按查看人」，口径同 XJ（自定义页面 page-service QueryRunner::see / 看板 DashboardAccess::flowIsOpen）：
 *   - 数据流的结果不记录每一行是谁的，只能整张给或整张不给：查看人对它用到的每一张表单都有「全部数据」权限才给；
 *     完全不来自表单的（外部库、导入文件）给；企业超管给。
 *   - 否则：聚合页统计范围（schema.dataScope，缺省 all = 改造前就有的页面，同自定义页面老页面）为 all，
 *     且数据流从每个输入到输出都经过「分组 / 多表联查」（all_grouped，整张结果都是汇总数）时，视为设计人公开的统计数，给；
 *     只给页面勾选的列。dataScope = viewer 时不走这条。
 *   - 都不满足：403，提示「结果不区分每条是谁的，你没有来源表单的全部数据权限」。
 *   - 数据工厂还是旧版（字段接口不回 source_forms，XJ 没部署）：只有企业超管能看，其他人 503「权限信息还在更新」。
 * 返回的列只含页面勾选的字段，行按业务列名（field_name）做键，和原 output-data 的形状一致，前端不用改表格。
 */
class Jdy2AggregatePublishedController extends Controller
{
    /** 数据工厂的应用号，和电脑端 VITE_DF_APP_ID、手机端 DF_APP_ID 的缺省值一致 */
    private const DF_APP_ID = 1;

    private const MAX_PER_PAGE = 100;

    public function published(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        [$companyId, $userId] = $this->context($request);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['message' => '缺少登录信息'], 401);
        }
        try {
            $r = $this->company($companyId, $userId)->get($this->companyUrl($systemAppId, $columnId, 'aggregate/published'));
        } catch (\Throwable) {
            return response()->json(['message' => '企业服务暂时不可用，请稍后重试'], 502);
        }

        return response()->json($r->json() ?? ['message' => '读取聚合页失败'], $r->status());
    }

    public function data(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        [$companyId, $userId] = $this->context($request);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['message' => '缺少登录信息'], 401);
        }
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) $request->query('per_page', 20)));

        try {
            // 1) 已发布版（company-service 已核对系统访问成员 + 栏目可见性）
            $pub = $this->company($companyId, $userId)->get($this->companyUrl($systemAppId, $columnId, 'aggregate/published'));
            if (! $pub->successful()) {
                return response()->json($pub->json() ?? ['message' => '读取聚合页失败'], $pub->status() >= 400 ? $pub->status() : 502);
            }
            $schema = $pub->json('schema');
            if (! is_array($schema)) {
                return response()->json(['code' => 'AGGREGATE_UNPUBLISHED', 'message' => '聚合页尚未发布'], 404);
            }
            $flowId = (int) ($schema['source']['flowId'] ?? 0);
            if ($flowId <= 0) {
                return response()->json(['ok' => true, 'data' => $this->emptyData($page, $perPage)]);
            }

            // 2) 数据流字段 + 来源表单（XJ）
            $fieldsResp = $this->dataFactory($companyId)->get(
                $this->dfUrl('/api/v1/internal/data-factory/dashboard-query/flows/'.$flowId.'/fields'),
                ['app_id' => self::DF_APP_ID]
            );
            if ($fieldsResp->status() === 404 || $fieldsResp->status() === 422) {
                return response()->json(['code' => 'AGGREGATE_FLOW_STALE', 'message' => '数据流现在没有可用的结果（没发布、还没跑过，或者已删除）'], 404);
            }
            if (! $fieldsResp->successful() || ! is_array($fieldsResp->json('fields'))) {
                return response()->json(['message' => '读取数据流字段失败，请稍后重试'], 502);
            }
            $info = $fieldsResp->json();

            // 3) 权限
            $superAdmin = $this->isSuperAdmin($companyId, $userId, $systemAppId, $columnId);
            $sources = $info['source_forms'] ?? null;
            if (! $superAdmin) {
                if (! is_array($sources)) {
                    return response()->json(['code' => 'AGGREGATE_ACCESS_UPDATING', 'message' => '数据流的权限信息还在更新，请过几分钟再试'], 503);
                }
                $open = $this->flowIsOpen($companyId, $userId, $sources);
                if (! $open) {
                    $scope = ($schema['dataScope'] ?? 'all') === 'viewer' ? 'viewer' : 'all';
                    $open = $scope === 'all' && ($info['all_grouped'] ?? false) === true;
                }
                if (! $open) {
                    return response()->json([
                        'code' => 'AGGREGATE_SOURCE_DENIED',
                        'message' => '这个聚合页的结果不区分每条是谁的，你没有来源表单的全部数据权限，这里不显示',
                    ], 403);
                }
            }

            // 4) 只取页面勾选的列
            $columns = $this->selectedColumns($info['fields'], $schema['selectedFields'] ?? []);
            if ($columns === []) {
                return response()->json(['ok' => true, 'data' => $this->emptyData($page, $perPage, (string) ($info['dataset_name'] ?? ''))]);
            }
            $rowsResp = $this->dataFactory($companyId)->post($this->dfUrl('/api/v1/internal/data-factory/dashboard-query/rows'), [
                'app_id' => self::DF_APP_ID,
                'flow_id' => $flowId,
                'field_codes' => array_column($columns, 'code'),
                'page' => $page,
                'per_page' => $perPage,
            ]);
            if (! $rowsResp->successful() || ! is_array($rowsResp->json('items'))) {
                return response()->json(['message' => '读取聚合页数据失败，请稍后重试'], $rowsResp->status() === 404 ? 404 : 502);
            }
        } catch (\Throwable $e) {
            Log::warning('jdy2.aggregate_published.failed', ['error' => $e->getMessage(), 'company_id' => $companyId, 'column_id' => $columnId]);

            return response()->json(['message' => '服务暂时不可用，请稍后重试'], 502);
        }

        $rows = [];
        foreach ($rowsResp->json('items') as $item) {
            if (! is_array($item)) {
                continue;
            }
            $line = [];
            foreach ($columns as $col) {
                $line[$col['name']] = $item[$col['code']] ?? null;
            }
            $rows[] = $line;
        }
        $total = (int) $rowsResp->json('total');

        return response()->json(['ok' => true, 'data' => [
            'dataset_name' => (string) ($info['dataset_name'] ?? ''),
            'table_name' => '',
            'last_update_time' => is_string($info['last_update_time'] ?? null) ? $info['last_update_time'] : null,
            'columns' => $columns,
            'rows' => $rows,
            'pagination' => [
                'current_page' => (int) ($rowsResp->json('page') ?: $page),
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]]);
    }

    /**
     * 页面勾选的字段（存的是业务列名，老页面也可能存了列编码）→ 输出表的列。保持输出表的列顺序。
     *
     * @param  array<int, mixed>  $fields
     * @return list<array{code: string, name: string, type: string}>
     */
    private function selectedColumns(array $fields, mixed $selected): array
    {
        $want = [];
        foreach (is_array($selected) ? $selected : [] as $s) {
            if (is_string($s) && trim($s) !== '') {
                $want[trim($s)] = true;
            }
        }
        $out = [];
        foreach ($fields as $f) {
            if (! is_array($f)) {
                continue;
            }
            $code = (string) ($f['field_code'] ?? '');
            $name = trim((string) ($f['field_name'] ?? '')) ?: $code;
            if ($code === '' || (! isset($want[$name]) && ! isset($want[$code]))) {
                continue;
            }
            $out[] = ['code' => $code, 'name' => $name, 'type' => (string) ($f['field_type'] ?? 'text')];
        }

        return $out;
    }

    /** 和 XJ DashboardAccess::flowIsOpen 同一口径：每张来源表单都要能看、且不限提交人 */
    private function flowIsOpen(int $companyId, int $userId, array $sources): bool
    {
        foreach ($sources as $source) {
            $sys = (int) (is_array($source) ? ($source['system_id'] ?? 0) : 0);
            $col = (int) (is_array($source) ? ($source['column_id'] ?? 0) : 0);
            if ($sys <= 0 || $col <= 0) {
                return false; // 登记信息不全，认不出是哪张表单：只有超管能看（超管在上面已放行）
            }
            $r = $this->company($companyId, $userId)->get($this->companyUrl($sys, $col, 'publish/effective-access'));
            if (in_array($r->status(), [403, 404], true)) {
                return false;
            }
            if (! $r->successful() || ! is_array($r->json())) {
                throw new \RuntimeException('effective-access unavailable');
            }
            $d = $r->json();
            if (! empty($d['is_super_admin'])) {
                continue;
            }
            if (empty($d['can_read']) || ($d['data_scope'] ?? null) !== 'manage_all'
                || ! array_key_exists('created_by_user_ids', $d) || $d['created_by_user_ids'] !== null) {
                return false;
            }
        }

        return true;
    }

    private function isSuperAdmin(int $companyId, int $userId, int $systemAppId, int $columnId): bool
    {
        $r = $this->company($companyId, $userId)->get($this->companyUrl($systemAppId, $columnId, 'publish/effective-access'));

        return $r->successful() && ! empty($r->json('is_super_admin'));
    }

    /** @return array<string, mixed> */
    private function emptyData(int $page, int $perPage, string $datasetName = ''): array
    {
        return [
            'dataset_name' => $datasetName,
            'table_name' => '',
            'last_update_time' => null,
            'columns' => [],
            'rows' => [],
            'pagination' => ['current_page' => $page, 'per_page' => $perPage, 'total' => 0, 'last_page' => 1],
        ];
    }

    /** @return array{0: int, 1: int} */
    private function context(Request $request): array
    {
        return [(int) $request->attributes->get('company_id', 0), (int) $request->attributes->get('user_id', 0)];
    }

    private function company(int $companyId, int $userId): PendingRequest
    {
        return Http::timeout((int) config('atomic.company_timeout', 15))->acceptJson()->withHeaders([
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
        ]);
    }

    private function companyUrl(int $systemId, int $columnId, string $tail): string
    {
        return rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/'.$systemId.'/columns/'.$columnId.'/'.$tail;
    }

    /** 数据工厂可信内部调用（企业号来自登录态；服务间口令由 Jdy2GatewayGuardServiceProvider 统一带） */
    private function dataFactory(int $companyId): PendingRequest
    {
        return Http::timeout(30)->acceptJson()->asJson()->withHeaders(['X-Company-Id' => (string) $companyId]);
    }

    private function dfUrl(string $path): string
    {
        return rtrim((string) config('atomic.data_factory_url'), '/').$path;
    }
}
