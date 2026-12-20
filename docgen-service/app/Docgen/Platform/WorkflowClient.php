<?php

namespace App\Docgen\Platform;

use App\Docgen\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 只读地问平台 workflow-service，两件事：
 *  - 「最近有哪些审批流程结束了」（finished）：走 overlay 加的内部入口，只认内部口令。
 *    问不到返回 null，调用方下一轮再问——不会因此漏掉（每轮都往回看一段时间）。
 *  - 「这个人是不是这个审批实例的参与人」（participantRecord）：走上游自己的详情接口，用这个人的身份问。
 * 企业号只从 CompanyContext 取，调用方传不进来。
 */
class WorkflowClient
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly string $baseUrl,
        private readonly string $token,
        private readonly int $timeout,
    ) {}

    /**
     * @param  int  $asUserId  用谁的身份问。扫描没有正在操作的人，调用方给的是这个系统里开了自动生成的规则的最后修改人
     *                         （企业管理员）；入口本身只认内部口令，身份头是给下游的统一校验和日志看的。
     * @param  list<int>  $columnIds
     * @param  list<string>  $statuses  approved / rejected
     * @param  array{after_updated_at: string, after_id: int}|null  $cursor  上一页回的 next，原样传回来
     * @return array{items: list<array{id: int, column_id: int, record_id: string, status: string, initiator_id: int, ended_ts: int}>, next: array{after_updated_at: string, after_id: int}|null}|null
     */
    public function finished(int $asUserId, int $systemId, array $columnIds, array $statuses, int $lookbackSeconds, ?array $cursor = null, int $limit = 200): ?array
    {
        $companyId = $this->context->id();
        if ($this->token === '' || $asUserId <= 0 || $systemId <= 0 || $columnIds === [] || $statuses === []) {
            return null;
        }
        $query = [
            'company_id' => $companyId,
            'system_id' => $systemId,
            'column_ids' => implode(',', array_map('intval', $columnIds)),
            'statuses' => implode(',', $statuses),
            'lookback' => max(1, $lookbackSeconds),
            'limit' => $limit,
        ];
        if ($cursor !== null) {
            $query['after_updated_at'] = (string) $cursor['after_updated_at'];
            $query['after_id'] = (int) $cursor['after_id'];
        }
        try {
            $resp = Http::timeout($this->timeout)->acceptJson()
                ->withHeaders(['X-Docgen-Internal-Token' => $this->token] + ServiceAuth::identity($companyId, $asUserId))
                ->get($this->baseUrl.'/api/v1/internal/docgen/finished-instances', $query);
        } catch (Throwable $e) {
            Log::warning('docgen.workflow.unreachable', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return null;
        }
        if (! $resp->successful() || ! is_array($resp->json('items'))) {
            Log::warning('docgen.workflow.rejected', ['company_id' => $companyId, 'status' => $resp->status()]);

            return null;
        }

        $items = [];
        foreach ($resp->json('items') as $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            $recordId = (string) ($row['form_instance_id'] ?? '');
            $status = (string) ($row['status'] ?? '');
            // 记录号不是 24 位十六进制的（不是表单记录）不要；状态只认问的那几种
            if ($id <= 0 || strlen($recordId) !== 24 || ! ctype_xdigit($recordId) || ! in_array($status, $statuses, true)) {
                continue;
            }
            $items[] = [
                'id' => $id,
                'column_id' => (int) ($row['column_id'] ?? 0),
                'record_id' => $recordId,
                'status' => $status,
                'initiator_id' => (int) ($row['initiator_id'] ?? 0),
                // 流程最后是谁办的（平台用户号）；审批服务那边是旧版、没回这一项时是 0
                'finisher_id' => max(0, (int) ($row['finisher_id'] ?? 0)),
                'ended_ts' => (int) ($row['ended_ts'] ?? 0),
            ];
        }
        $next = $resp->json('next');
        $next = is_array($next) && isset($next['after_updated_at'], $next['after_id'])
            ? ['after_updated_at' => (string) $next['after_updated_at'], 'after_id' => (int) $next['after_id']]
            : null;

        return ['items' => $items, 'next' => $next];
    }

    /**
     * 一条记录的主表字段被回写了：把审批实例里存的那份单据内容上的这几个字段同步过去
     * （overlay 加的内部入口 DocgenInstanceSnapshotController，只认内部口令；只改那份内容，不动流程状态和时间）。
     * 审批中心的详情接口回的是实例里存的这一份，不同步的话那里看到的还是流程启动时的值。
     * 这条记录没有审批实例（普通表单）也算成功（instances = 0）。同样的请求再发一遍结果一样。
     *
     * @param  array<string, mixed>  $set  字段 code => 值
     * @return array{ok: bool, instances: int, changed: int, message: string}
     */
    public function syncSnapshot(int $systemId, int $columnId, string $recordId, array $set): array
    {
        $companyId = $this->context->id();
        $fail = static fn (string $message): array => ['ok' => false, 'instances' => 0, 'changed' => 0, 'message' => $message];
        if ($this->token === '') {
            return $fail('没有配置内部口令');
        }
        if ($systemId <= 0 || $columnId <= 0 || $set === [] || strlen($recordId) !== 24 || ! ctype_xdigit($recordId)) {
            return $fail('要同步的内容不对');
        }
        try {
            $resp = Http::timeout($this->timeout)->acceptJson()->asJson()
                ->withHeaders(['X-Docgen-Internal-Token' => $this->token])
                ->patch($this->baseUrl.'/api/v1/internal/docgen/instance-snapshots/fields', [
                    'company_id' => $companyId,
                    'system_id' => $systemId,
                    'column_id' => $columnId,
                    'record_id' => $recordId,
                    'set' => $set,
                ]);
        } catch (Throwable $e) {
            Log::warning('docgen.workflow.unreachable', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return $fail('连不上审批服务或超时');
        }
        if ($resp->status() === 200 && $resp->json('ok') === true) {
            return ['ok' => true, 'instances' => (int) $resp->json('instances'), 'changed' => (int) $resp->json('changed'), 'message' => ''];
        }
        if (in_array($resp->status(), [404, 405], true)) {
            return $fail('审批服务没有同步入口（overlay 没叠上）');
        }

        return $fail('审批服务返回 '.$resp->status().($resp->status() === 422 ? '（内容不合要求）' : ''));
    }

    /**
     * 这个人是不是某个审批实例的参与人（发起人，或者有他的审批 / 抄送任务）；是的话返回这个实例是哪张单据的。
     *
     * 走的是审批中心自己打开详情用的那个接口（上游 ApprovalRuntimeController::showInstance），
     * 用这个人的身份去问：不是参与人上游就回 404（ApprovalRuntimeService::scopeToViewer），这里不另做判断。
     * 只取「是哪个栏目的哪条记录」，表单内容不取、不往外传。问不到、不是参与人都返回 null。
     *
     * @return array{column_id: int, record_id: string}|null
     */
    public function participantRecord(int $userId, int $systemId, int $instanceId): ?array
    {
        $companyId = $this->context->id();
        if ($userId <= 0 || $systemId <= 0 || $instanceId <= 0) {
            return null;
        }
        try {
            $resp = Http::timeout($this->timeout)->acceptJson()
                ->withHeaders(ServiceAuth::identity($companyId, $userId))
                ->get($this->baseUrl.'/api/v1/approval-runtime/instances/'.$instanceId, ['system_id' => $systemId]);
        } catch (Throwable $e) {
            Log::warning('docgen.workflow.unreachable', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return null;
        }
        if (! $resp->successful() || (int) $resp->json('id') !== $instanceId) {
            return null;
        }
        $recordId = (string) ($resp->json('form_instance_id') ?? '');
        $columnId = (int) ($resp->json('column_id') ?? 0);
        if ($columnId <= 0 || strlen($recordId) !== 24 || ! ctype_xdigit($recordId)) {
            return null;
        }

        return ['column_id' => $columnId, 'record_id' => $recordId];
    }
}
