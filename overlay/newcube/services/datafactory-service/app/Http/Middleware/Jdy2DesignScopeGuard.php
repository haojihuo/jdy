<?php

namespace App\Http\Middleware;

use App\Models\DfDataSource;
use App\Models\DfExternalConnection;
use App\Models\DfFileImportJob;
use App\Models\DfFlow;
use App\Support\Jdy2DesignScope;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay（XL，RG-2）：数据工厂按「可搭建范围」管。规则见 Jdy2DesignScope。
 * 排在 Jdy2DataFactoryServiceGuard 后面（它先核对企业归属）。列表由 Jdy2DataFactoryGuardServiceProvider 里的查询条件过滤。
 */
class Jdy2DesignScopeGuard
{
    public const VISIBLE = 'jdy2_df_visible';

    public function handle(Request $request, Closure $next): Response
    {
        $uri = (string) $request->route()?->uri();
        if (! str_starts_with($uri, 'api/v1/') || str_starts_with($uri, 'api/v1/internal/')) {
            return $next($request);
        }
        $scope = Jdy2DesignScope::of($request);
        if ($scope === null) {
            return $next($request);
        }
        $uri = substr($uri, 7);
        $companyId = (int) $request->headers->get('X-Company-Id', 0);

        $appId = (int) self::scalar($request->input('app_id'));
        if ($appId > 0 && ! $scope->allowsApp($appId)) {
            return $this->deny($request, $uri);
        }

        $flowId = (int) ($request->route('flowId') ?? (in_array($uri, ['flows/title', 'flows/save'], true) ? self::scalar($request->input('flow_id')) : 0));
        if ($flowId > 0 && DfFlow::query()->where('id', $flowId)->where('company_id', $companyId)->exists() && ! $scope->allowsFlow($flowId)) {
            return $this->deny($request, $uri);
        }
        if ($uri === 'flows/save') {
            $codes = [];
            foreach ((array) $request->input('nodes') as $node) {
                $config = is_array($node) && is_array($node['config'] ?? null) ? $node['config'] : [];
                $codes[] = trim((string) self::scalar($config['dataset_code'] ?? $config['datasetCode'] ?? ''));
            }
            if (! $scope->allowsCodes(array_values(array_unique(array_filter($codes, static fn (string $c): bool => $c !== ''))), $appId, $flowId)) {
                return $this->deny($request, $uri);
            }
        }

        $code = $request->route('sourceCode');
        if ($code !== null) {
            foreach (DfDataSource::query()->where('company_id', $companyId)->where('app_id', $appId)->where('source_code', trim((string) $code))->get() as $source) {
                if (! $scope->allowsSource($source)) {
                    return $this->deny($request, $uri);
                }
            }
        }

        $connectionId = (int) ($request->route('connectionId') ?? (in_array($uri, ['connections/test', 'datasets/database'], true) ? self::scalar($request->input('connection_id')) : 0));
        if ($connectionId > 0) {
            $connection = DfExternalConnection::query()->find($connectionId);
            if ($connection !== null && ! $scope->allowsConnection($connection)) {
                return $this->deny($request, $uri);
            }
        }

        $jobId = (int) ($request->route('jobId') ?? 0);
        if ($jobId > 0) {
            $job = DfFileImportJob::query()->where('company_id', $companyId)->find($jobId);
            if ($job !== null && ! $scope->allowsImportJob($job)) {
                return $this->deny($request, $uri);
            }
        }

        // 从表单选数据：表单所在的系统
        $systemId = match (true) {
            $uri === 'cube/apps/{appId}/menus' => (int) $request->route('appId'),
            str_starts_with($uri, 'cube/menus/'), $uri === 'datasets/cube-menu' => (int) self::scalar($request->input('system_id')),
            default => null,
        };
        if ($systemId !== null && $systemId > 0 && ! $scope->allowsSystem($systemId)) {
            return $this->deny($request, $uri);
        }

        if ($request->isMethod('GET')) {
            $visible = match ($uri) {
                'flows' => [DfFlow::class, $scope->visibleFlowIds()],
                'data-sources' => [DfDataSource::class, $scope->visibleSourceIds()],
                'connections' => [DfExternalConnection::class, $scope->visibleConnectionIds()],
                default => null,
            };
            if ($visible !== null) {
                $request->attributes->set(self::VISIBLE, [$visible[0] => $visible[1]]);
            }
        }

        $response = $next($request);
        if ($uri === 'cube/apps' && $response instanceof JsonResponse && is_array($data = $response->getData(true)) && is_array($data['data'] ?? null)) {
            $data['data'] = array_values(array_filter($data['data'], static fn ($row): bool => is_array($row) && $scope->allowsSystem((int) ($row['id'] ?? 0))));
            $response->setData($data);
        }

        return $response;
    }

    private static function scalar(mixed $value): int|float|string|bool
    {
        return is_scalar($value) ? $value : 0;
    }

    private function deny(Request $request, string $uri): JsonResponse
    {
        Log::warning('jdy2.datafactory.design_scope_denied', ['uri' => $uri, 'method' => $request->method(), 'company_id' => (int) $request->headers->get('X-Company-Id', 0), 'user_id' => (int) $request->headers->get('X-Operator-Id', 0)]);

        return response()->json(['ok' => false, 'code' => 'DESIGN_SCOPE_DENIED', 'message' => '您没有管理这项数据的权限：它用到的系统不在您的可搭建范围内，或者不是您建的。请联系企业超级管理员', 'data' => null], 403);
    }
}
