<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（审计 Z-022）：公开的启流入口 POST /api/v1/approval-runtime/start 不再相信调用方。
 *
 * 启流本来是 forms-service 在表单提交时从服务端发起的；网关却把同一个接口开给了前端，
 * 发起人（initiator_id）和表单数据（form_data）都取自请求体，也不核对这张单是不是调用者的：
 *   - 可以替任何人发起审批；伪造金额之类的字段让流程走到别的分支；
 *   - 命中已有在办审批时，直接拿回完整详情（含别人的表单数据）；
 *   - 对别人已办结的单据以自己为发起人再起一条审批 → 自己撤回 → 借「撤回后可改」把别人的数据改掉。
 *
 * 现在（保留这个入口，网页端并不直接调它，调它的只可能是脚本或小程序）：
 *   - 请求里的 initiator_id、form_data、field_map、form_definition_id 全部丢掉；
 *   - 向 forms-service 取这张单的真实数据：单据必须存在、已提交、创建人就是调用者，否则拒绝；
 *   - 这张单已经有过审批记录就拒绝（409）：这个入口只留给「提交了但从来没启过流」的单子，
 *     退回 / 撤回后的重新提交走表单保存接口；
 *   - 用真实数据启流，发起人就是调用者本人；
 *   - 响应只回审批实例的 id 和状态，不回详情。
 */
class Jdy2ApprovalStartGuard
{
    /** 调用方不能自己指定的参数 */
    private const UNTRUSTED = ['initiator_id', 'form_data', 'field_map', 'form_definition_id'];

    public function handle(Request $request, Closure $next): Response
    {
        if (config('atomic.mode') !== 'remote') {
            return $next($request);
        }
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        $systemId = (int) $request->input('system_id', 0);
        $columnId = (int) $request->input('column_id', 0);
        $formInstanceId = trim((string) $request->input('form_instance_id', ''));
        if ($companyId <= 0 || $userId <= 0) {
            return $next($request);
        }
        if ($systemId <= 0 || $columnId <= 0 || strlen($formInstanceId) !== 24 || ! ctype_xdigit($formInstanceId)) {
            return response()->json(['message' => 'system_id、column_id、form_instance_id 必填，form_instance_id 须为 24 位表单实例 id'], 422);
        }

        try {
            $r = Http::timeout(15)->acceptJson()
                ->withHeaders(Jdy2FormsGuardSupport::formsHeaders($request, $systemId))
                ->get(rtrim((string) config('atomic.forms_url'), '/').'/api/v1/internal/jdy2/forms/approval-payload', [
                    'system_id' => $systemId,
                    'column_id' => $columnId,
                    'mongo_instance_id' => $formInstanceId,
                ]);
        } catch (\Throwable) {
            return response()->json(['message' => '无法核对单据，请稍后重试'], 502);
        }
        if ($r->status() === 404 && (string) $r->json('message') === 'instance not found') {
            return response()->json(['message' => '单据不存在'], 404);
        }
        $payload = $r->json();
        if (! $r->successful() || ! is_array($payload) || ! array_key_exists('created_by', $payload)) {
            // 核对不了就拒绝，不放行
            return response()->json(['message' => '无法核对单据，请稍后重试', 'upstream_status' => $r->status()], 502);
        }

        if ((int) $payload['created_by'] !== $userId) {
            Log::warning('jdy2.approval_start_denied', [
                'company_id' => $companyId,
                'user_id' => $userId,
                'system_id' => $systemId,
                'column_id' => $columnId,
                'form_instance_id' => $formInstanceId,
            ]);

            return Jdy2FormsGuardSupport::forbidden('只能为自己提交的单据发起审批');
        }
        if ((string) ($payload['status'] ?? '') !== 'submitted') {
            return response()->json(['message' => '单据还没有提交，不能发起审批'], 422);
        }

        // 这张单已经有过审批记录（在办、已通过、已拒绝、已撤回……）就不能从这里再起一条：
        // 否则提交人可以对自己已办结的单据重新起审批、马上撤回，借「撤回后可改」绕开审批改数据。
        // 退回 / 撤回后的重新提交走的是表单保存接口，不经过这里。这个入口只留给「提交了但从来没有启过流」的单子。
        try {
            $state = Http::timeout(15)->acceptJson()
                ->withHeaders([
                    'X-Company-Id' => (string) $companyId,
                    'X-User-Id' => (string) $userId,
                ])
                ->get(rtrim((string) config('atomic.workflow_url'), '/').'/api/v1/approval-runtime/instance-state', [
                    'system_id' => $systemId,
                    'form_instance_id' => $formInstanceId,
                ]);
        } catch (\Throwable) {
            return response()->json(['message' => '无法核对审批状态，请稍后重试'], 502);
        }
        $stateBody = $state->json();
        if (! $state->successful() || ! is_array($stateBody) || ! array_key_exists('status', $stateBody)) {
            return response()->json(['message' => '无法核对审批状态，请稍后重试', 'upstream_status' => $state->status()], 502);
        }
        if ($stateBody['status'] !== null) {
            return response()->json([
                'message' => '该单据已有审批记录，不能重复发起；如需重新提交请在表单里操作',
                'instance' => [
                    'id' => (int) ($stateBody['instance_id'] ?? 0),
                    'status' => (string) $stateBody['status'],
                    'form_instance_id' => $formInstanceId,
                ],
            ], 409);
        }

        // 丢掉调用方自带的，换成服务端取到的。三个参数袋都要清：JSON 体、表单体、查询串
        foreach (self::UNTRUSTED as $key) {
            $request->query->remove($key);
            $request->request->remove($key);
            $request->json()->remove($key);
        }
        $trusted = [
            'form_data' => is_array($payload['form_data'] ?? null) ? $payload['form_data'] : [],
            'field_map' => is_array($payload['field_map'] ?? null) ? $payload['field_map'] : [],
        ];
        if ((int) ($payload['definition_id'] ?? 0) > 0) {
            $trusted['form_definition_id'] = (int) $payload['definition_id'];
        }
        $request->merge($trusted);

        $response = $next($request);

        // 新建和命中已有实例两种情况都只回 id 和状态；原来会把整份详情（含 form_data）带回来
        if ($response instanceof JsonResponse) {
            $data = $response->getData(true);
            if (is_array($data) && is_array($data['instance'] ?? null)) {
                $data['instance'] = [
                    'id' => $data['instance']['id'] ?? null,
                    'status' => $data['instance']['status'] ?? null,
                    'form_instance_id' => $formInstanceId,
                ];
                $response->setData($data);
            }
        }

        return $response;
    }
}
