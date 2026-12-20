<?php

namespace Tests\Modules\Delegation\Fakes;

require_once __DIR__.'/sandbox_contract.php';

use App\Modules\Sandbox\Contracts\SandboxGateway;

/** 测试用沙箱：create 立即给沙箱企业号，status 按 $state 返回；记录调用顺序 */
class FakeSandboxGateway implements SandboxGateway
{
    public string $state = 'CREATING';

    /** @var list<string> */
    public array $calls = [];

    public int $sandboxCompanyId = 9001;

    public bool $precheckOk = true;

    public function create(int $delegationId, int $customerCompanyId, array $systemIds, bool $withSampleData): array
    {
        $this->calls[] = 'create:'.$customerCompanyId.':'.implode(',', $systemIds);

        return ['sandbox_company_id' => $this->sandboxCompanyId, 'task_id' => 'T'.$delegationId];
    }

    public function status(int $delegationId): array
    {
        $this->calls[] = 'status';

        return ['state' => $this->state, 'progress' => 100];
    }

    public function snapshotForReview(int $delegationId, int $submissionId): array
    {
        $this->calls[] = 'snapshot:'.$submissionId;

        return ['diff_id' => 'D'.$submissionId, 'lint' => [['level' => 'warn', 'msg' => 'x', 'ref' => 'f1']], 'summary' => ['forms' => 1]];
    }

    public function precheckPublish(int $delegationId, int $submissionId): array
    {
        $this->calls[] = 'precheck:'.$submissionId;

        return ['ok' => $this->precheckOk, 'quota_issues' => [], 'conflicts' => []];
    }

    public function publish(int $delegationId, int $submissionId, array $options): array
    {
        $this->calls[] = 'publish:'.$submissionId;

        return ['task_id' => 'P'.$delegationId];
    }

    public function rollback(int $delegationId): array
    {
        $this->calls[] = 'rollback';

        return ['task_id' => 'R'.$delegationId];
    }

    public function destroy(int $delegationId): void
    {
        $this->calls[] = 'destroy';
    }
}
