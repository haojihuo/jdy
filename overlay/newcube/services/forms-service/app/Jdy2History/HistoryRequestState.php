<?php

namespace App\Jdy2History;

use Illuminate\Http\Client\Events\RequestSending;

/**
 * jdy2 overlay 新增文件（第四波 Z3）：本次请求里有没有调过 workflow-service 的 sync-form-data。
 *
 * 上游 FormInstanceService::updateInstance 只有在「在办审批人按节点授权改字段」时才调这个接口
 *（把改后的数据同步进审批快照），所以调过 = 这次修改是审批中改的，历史记 op=approval。
 * 用 Laravel HTTP 客户端的 RequestSending 事件观察，不改上游文件。单例，中间件每次进来先 reset。
 */
class HistoryRequestState
{
    private bool $approvalSynced = false;

    public function reset(): void
    {
        $this->approvalSynced = false;
    }

    public function approvalSynced(): bool
    {
        return $this->approvalSynced;
    }

    public function onRequestSending(RequestSending $event): void
    {
        try {
            if (str_contains($event->request->url(), '/approval-runtime/sync-form-data')) {
                $this->approvalSynced = true;
            }
        } catch (\Throwable) {
        }
    }
}
