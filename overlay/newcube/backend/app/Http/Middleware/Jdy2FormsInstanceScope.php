<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（审计 Z-018，网关这一层）：表单实例接口的数据权限按「表单定义真正所属的栏目」算。
 * 由 Jdy2FormsGuardServiceProvider 挂在 /api/v1/forms/instances* 的全部路由上，排在登录中间件之后、控制器之前。
 *
 * 原来的问题（FormsEngineController::resolvePublishAccessHeaders）：
 *   - 请求里 system_id、column_id 任缺一个，就不算权限、不下发任何权限头，forms-service 当成「不设限」；
 *   - 带了也只是拿请求里的 column_id 去算，而数据是按 definition_id 找的——用自己有权的栏目 A 的 column_id
 *     配栏目 B 的 definition_id，就能拿 A 的权限读写 B 的数据。
 *   结果是企业内任何成员都能读、改、删本企业任意表单的任意数据。
 *
 * 现在：先向 forms-service 问清 definition_id 属于哪个应用、哪个栏目，把请求参数里的 system_id / column_id
 * 换成这个真实值，控制器随后的权限计算和转发用的就都是它。调用方不带或带错都不影响结果，所以不需要调用方改代码；
 * 没有权限的人以前靠「不带栏目」绕过去的，现在会按栏目权限被拒绝（这正是要修的）。
 * 问不到归属时拒绝，不放行。
 *
 * 应急开关：网关 .env 的 JDY2_FORMS_SCOPE_GUARD=off 可以整个关掉（回到原来的行为），只用于排障。
 */
class Jdy2FormsInstanceScope
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('atomic.mode') !== 'remote' || ! (bool) config('jdy2_forms.scope_guard', true)) {
            return $next($request);
        }
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        $definitionId = (int) $request->input('definition_id', 0);
        if ($companyId <= 0 || $userId <= 0 || $definitionId <= 0) {
            // 没登录、缺 definition_id：控制器自己会回 401 / 422
            return $next($request);
        }

        $scope = Jdy2FormsGuardSupport::definitionScope($request, $definitionId);
        if ($scope instanceof JsonResponse) {
            return $scope;
        }

        $givenSystemId = (int) $request->input('system_id', 0);
        $givenColumnId = (int) $request->input('column_id', 0);
        if (($givenSystemId > 0 && $givenSystemId !== $scope['system_id'])
            || ($givenColumnId > 0 && $givenColumnId !== $scope['column_id'])) {
            // 带错了：可能是旧配置的回退写法，也可能是有人在试。按真实栏目算权限，同时留一条记录
            Log::notice('jdy2.forms_scope_corrected', [
                'company_id' => $companyId,
                'user_id' => $userId,
                'definition_id' => $definitionId,
                'given_system_id' => $givenSystemId,
                'given_column_id' => $givenColumnId,
                'path' => $request->path(),
            ]);
        }

        $request->merge(['system_id' => $scope['system_id'], 'column_id' => $scope['column_id']]);

        return $next($request);
    }
}
