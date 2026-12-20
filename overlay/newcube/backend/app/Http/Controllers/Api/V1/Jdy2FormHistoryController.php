<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\SystemApps\DesignableSystemAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * jdy2 overlay 新增文件（第四波 Z3 数据修改留痕）：网关的历史查询入口，只转发 + 算权限头。
 *
 *   GET /api/v1/forms/instances/history?system_id=&column_id=&mongo_instance_id=[&definition_id=]&page=&per_page=
 *       一条记录的修改历史。权限 = 能看这条记录的人：和 GET /forms/instances/detail 完全同一套——
 *       路径在 forms/instances/ 下，C 包的 Jdy2FormsInstanceScope 会先把 system_id / column_id 换成定义真实所属的栏目，
 *       再用上游 FormsEngineController::resolvePublishAccessHeaders 算 X-Form-* 头（反射调用同一个私有方法，不另写一套），
 *       forms-service 那边再核对 can_read、创建人范围、记录没删。
 *   GET /api/v1/forms/instances/history/recent?definition_id=&page=&per_page=&actor_user_id=&field=&op=&from=&to=
 *       按表单查最近修改（给表单管理员）：先要求该系统在「我可搭建的系统」里（超管 = 全部，上游 DesignableSystemAuthorizer），
 *       然后同样带数据权限头，只看得到自己数据范围内记录的历史。
 *
 * 没算出权限头（栏目对不上、权限服务不可用）一律拒绝，不像上游实例接口那样「不带栏目就不限」。
 */
class Jdy2FormHistoryController extends Controller
{
    public function instance(Request $request): JsonResponse
    {
        $engine = app(FormsEngineController::class);
        if (($ctx = $this->call($engine, 'ensureFormsContext', $request)) !== null) {
            return $ctx;
        }
        $validated = $request->validate([
            'definition_id' => 'sometimes|integer|min:1',
            'mongo_instance_id' => ['required', 'string', 'regex:/^[0-9a-fA-F]{24}$/'],
            'page' => 'sometimes|integer|min:1|max:100000',
            'per_page' => 'sometimes|integer|min:1|max:50',
            'system_id' => 'sometimes|integer|min:1',
            'column_id' => 'sometimes|integer|min:1',
        ]);

        return $this->forward($engine, $request, $validated, '/api/v1/forms/instances/history');
    }

    public function recent(Request $request, DesignableSystemAuthorizer $designable): JsonResponse
    {
        $engine = app(FormsEngineController::class);
        if (($ctx = $this->call($engine, 'ensureFormsContext', $request)) !== null) {
            return $ctx;
        }
        $validated = $request->validate([
            'definition_id' => 'sometimes|integer|min:1',
            'page' => 'sometimes|integer|min:1|max:100000',
            'per_page' => 'sometimes|integer|min:1|max:50',
            'actor_user_id' => 'sometimes|nullable|integer|min:0',
            'field' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'op' => 'sometimes|nullable|string|max:32',
            'from' => 'sometimes|nullable|date_format:Y-m-d',
            'to' => 'sometimes|nullable|date_format:Y-m-d',
            'system_id' => 'sometimes|integer|min:1',
            'column_id' => 'sometimes|integer|min:1',
        ]);
        $denied = $designable->authorize(
            (int) $request->attributes->get('company_id', 0),
            (int) $request->attributes->get('user_id', 0),
            (int) ($validated['system_id'] ?? 0)
        );
        if ($denied !== null) {
            return $denied;
        }

        return $this->forward($engine, $request, $validated, '/api/v1/forms/instances/history/recent');
    }

    /** @param array<string, mixed> $validated */
    private function forward(FormsEngineController $engine, Request $request, array $validated, string $path): JsonResponse
    {
        // 权限头按 system_id + column_id 算：带了 definition_id 时 Jdy2FormsInstanceScope 已把这两个换成定义真实所属的栏目；
        // 没带时就是调用方声明的栏目，forms-service 只返回这个栏目里的记录，所以声明别的栏目也拿不到别处的数据
        if ((int) ($validated['system_id'] ?? 0) <= 0 || (int) ($validated['column_id'] ?? 0) <= 0) {
            return response()->json(['message' => '缺少 system_id / column_id'], 422);
        }
        $headers = $this->call($engine, 'resolvePublishAccessHeaders', $request, $validated);
        if ($headers instanceof JsonResponse) {
            return $headers;
        }
        if (! is_array($headers)) {
            return response()->json(['message' => '无权查看该记录的修改历史'], 403);
        }
        $query = array_filter($validated, static fn ($v): bool => $v !== null && $v !== '');
        $r = $this->call($engine, 'formsClient', $request, $headers)
            ->get(rtrim((string) config('atomic.forms_url'), '/').$path, $query);

        return response()->json($r->json(), $r->status());
    }

    /** 调上游控制器的私有方法：权限头、forms 客户端都和实例详情接口用同一份代码 */
    private function call(FormsEngineController $engine, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod(FormsEngineController::class, $method);

        return $m->invoke($engine, ...$args);
    }
}
