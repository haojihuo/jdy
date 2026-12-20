<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyStatusService;
use App\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * jdy2 overlay 新增文件（Y2 客户运维动作）：暂停 / 恢复企业的内部执行口（见 Jdy2CustomerOpsServiceProvider）。
 * 发起 / 复核 / 2FA / 双人都在 custops 做完了；这里只校验、执行、回结果。返回 {code, message, data}。
 */
class Jdy2CustomerOpsController
{
    public function __construct(private readonly CompanyStatusService $status)
    {
    }

    public function execute(Request $request, int $cid, string $op): JsonResponse
    {
        $in = $request->validate([
            'reason' => 'required|string|max:500',
            'reason_type' => 'sometimes|nullable|in:violation,overdue,other',
            'operator_user_id' => 'sometimes|nullable|integer|min:0',
            'ops_request_id' => 'sometimes|nullable|integer|min:1',
        ]);
        $company = Company::query()->find($cid);
        if ($company === null) {
            return $this->out(404, 'COMPANY_NOT_FOUND', '企业不存在');
        }
        $status = (string) ($company->status ?? Company::STATUS_ACTIVE);
        $params = [
            'reason' => mb_substr(trim((string) $in['reason']), 0, 500),
            'operator_id' => ($in['operator_user_id'] ?? 0) > 0 ? (int) $in['operator_user_id'] : null,
            'operator_name' => '平台运维单'.(isset($in['ops_request_id']) ? ' #'.$in['ops_request_id'] : ''),
        ];

        if ($op === 'suspend') {
            if ($status === Company::STATUS_SUSPENDED) {
                return $this->out(200, 'OK', 'ok', ['company_id' => $cid, 'company_status' => $status, 'status' => $status, 'already' => true]);
            }
            if ($status === Company::STATUS_CANCELLED) {
                return $this->out(422, 'OPS_COMPANY_CANCELLED', '企业已注销，不能暂停');
            }
            $params += ['reason_type' => (string) ($in['reason_type'] ?? 'other'), 'notify_admin' => false];
            try {
                $r = $this->status->suspend($cid, $params);
            } catch (InvalidArgumentException $e) {
                return $this->out(422, 'OPS_COMPANY_STATE', $e->getMessage());
            }
            Log::info('jdy2.customer_ops.suspended', ['company_id' => $cid, 'ops_request_id' => $in['ops_request_id'] ?? null]);

            return $this->out(200, 'OK', 'ok', ['company_id' => $cid, 'company_status' => Company::STATUS_SUSPENDED, 'status' => Company::STATUS_SUSPENDED,
                'logged_out_count' => (int) ($r['logged_out_count'] ?? 0), 'already' => false]);
        }

        if ($status === Company::STATUS_ACTIVE) {
            return $this->out(200, 'OK', 'ok', ['company_id' => $cid, 'company_status' => $status, 'status' => $status, 'already' => true]);
        }
        if ($status !== Company::STATUS_SUSPENDED) {
            // 已注销的企业不在客户中心恢复（上游 restore 会连注销一起恢复，那是「客户管理」里单独的决定）
            return $this->out(422, 'OPS_COMPANY_CANCELLED', '企业已注销，不能在客户中心恢复');
        }
        try {
            $this->status->restore($cid, $params);
        } catch (InvalidArgumentException $e) {
            return $this->out(422, 'OPS_COMPANY_STATE', $e->getMessage());
        }
        Log::info('jdy2.customer_ops.restored', ['company_id' => $cid, 'ops_request_id' => $in['ops_request_id'] ?? null]);

        return $this->out(200, 'OK', 'ok', ['company_id' => $cid, 'company_status' => Company::STATUS_ACTIVE, 'status' => Company::STATUS_ACTIVE, 'already' => false]);
    }

    /** @param array<string, mixed>|null $data */
    private function out(int $http, string $code, string $message, ?array $data = null): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $http, [], JSON_UNESCAPED_UNICODE);
    }
}
