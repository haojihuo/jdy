<?php

namespace App\Http\Controllers;

use App\Jdy2Notify\NotifySmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * jdy2 overlay 新增文件（合作伙伴 I 包；契约 product/13 §6.5）：内部通知短信接口。
 *
 *   POST /api/v1/internal/jdy2/notify-sms
 *   头：X-Notify-Token（= PARTNER_NOTIFY_TOKEN）或 X-Internal-Service-Token（= services.internal.token），任一对上即可，fail-closed
 *   体：{phone? | user_id?, template, vars:{}, bill_company_id?, ref_id?, dry_run?}
 *   回：200 {code:'OK', data:{sent, reason?, detail?, segments?}}（为了照契约字面，sent / reason 在顶层也放一份）
 *       通道没配置 → sent=false, reason=NOT_CONFIGURED；不是错误。
 *       403 NOTIFY_TOKEN_REQUIRED；422 VALIDATION_FAILED。
 */
class Jdy2NotifySmsController extends Controller
{
    public function send(Request $request): JsonResponse
    {
        // 专用口令 X-Notify-Token，或平台公共内部口令 X-Internal-Service-Token（partner-service 现在带的是后者）；任一对上即可，都没配置则一律拒绝
        $expected = (string) config('jdy2_notify_sms.token', '');
        $given = (string) $request->headers->get('X-Notify-Token', '');
        $expectedInt = (string) config('services.internal.token', '');
        $givenInt = (string) $request->headers->get('X-Internal-Service-Token', '');
        $okA = $expected !== '' && $given !== '' && hash_equals($expected, $given);
        $okB = $expectedInt !== '' && $givenInt !== '' && hash_equals($expectedInt, $givenInt);
        if (! $okA && ! $okB) {
            return response()->json(['code' => 'NOTIFY_TOKEN_REQUIRED', 'message' => 'notify token required', 'data' => null], 403);
        }

        $v = Validator::make($request->all(), [
            'phone' => ['nullable', 'string', 'max:20'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'template' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.-]+$/'],
            'vars' => ['nullable', 'array', 'max:20'],
            'bill_company_id' => ['nullable', 'integer', 'min:0'],
            'ref_id' => ['nullable', 'string', 'max:64'],
            'dry_run' => ['nullable', 'boolean'],
        ]);
        if ($v->fails()) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => '参数不对', 'data' => ['errors' => $v->errors()->toArray()]], 422);
        }
        $dry = (bool) $request->boolean('dry_run');
        if (! $dry && trim((string) $request->input('phone', '')) === '' && (int) $request->input('user_id', 0) <= 0) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => 'phone 和 user_id 至少给一个', 'data' => ['errors' => ['phone' => ['phone 和 user_id 至少给一个']]]], 422);
        }

        $result = NotifySmsService::send(
            $request->filled('phone') ? (string) $request->input('phone') : null,
            $request->filled('user_id') ? (int) $request->input('user_id') : null,
            (string) $request->input('template'),
            (array) $request->input('vars', []),
            (int) $request->input('bill_company_id', 0),
            (string) $request->input('ref_id', ''),
            $dry,
        );

        return response()->json(['code' => 'OK', 'message' => $result['sent'] ? 'sent' : 'not sent', 'data' => $result] + $result);
    }
}
