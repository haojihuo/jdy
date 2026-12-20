<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\PublishDefinitionFill;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（FD8 修复 E03 P1-2）：发布表单后，发布记录的 definition_id 为空就补上栏目最新一版定义。
 *
 * 只认一条路径：PUT api/v1/system-apps/{系统}/columns/{栏目}/publish，且上游已经成功（200）。
 * 上游控制器已经切好了租户库连接、核过搭建权限，这里只做补值（见 App\Support\Jdy2\PublishDefinitionFill），
 * 并把回包里的 definition_id 改成补上的值。补值出错只记日志，不影响发布本身。
 */
class Jdy2PublishDefinitionFill
{
    private const PATH = '#^api/v1/system-apps/(\d+)/columns/(\d+)/publish$#';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('PUT') || preg_match(self::PATH, $request->path(), $m) !== 1) {
            return $response;
        }
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || (int) ($data['definition_id'] ?? 0) > 0) {
            return $response;
        }
        $companyId = (int) $request->header('X-Company-Id', $request->query('company_id'));
        if ($companyId <= 0) {
            return $response;
        }

        try {
            $defId = app(PublishDefinitionFill::class)->fill($companyId, (int) $m[1], (int) $m[2]);
        } catch (Throwable $e) {
            Log::warning('jdy2.publish_definition_fill.failed', ['company_id' => $companyId, 'system_app_id' => (int) $m[1], 'column_id' => (int) $m[2], 'error' => $e->getMessage()]);

            return $response;
        }
        if ($defId !== null) {
            $data['definition_id'] = $defId;
            $response->setData($data);
        }

        return $response;
    }
}
