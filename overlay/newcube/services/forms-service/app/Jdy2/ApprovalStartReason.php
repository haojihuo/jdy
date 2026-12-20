<?php

namespace App\Jdy2;

/** jdy2 overlay 新增文件（P4 审批兜底）：单据退回草稿时告诉发起人为什么。审批服务给的是中文原因就带上，英文报错不给用户看。 */
final class ApprovalStartReason
{
    /** @param array<string, mixed> $result 启流结果（WorkflowRuntimeClient::startApproval 的返回） */
    public static function draftMessage(array $result): string
    {
        $reason = trim((string) (is_array($result['body'] ?? null) ? ($result['body']['message'] ?? '') : ''));
        if (preg_match('/\p{Han}/u', $reason) === 1) {
            return '单据已退回草稿，还没有进入审批：'.$reason;
        }

        return '审批没有发起成功，单据已退回草稿，请稍后重新提交';
    }
}
