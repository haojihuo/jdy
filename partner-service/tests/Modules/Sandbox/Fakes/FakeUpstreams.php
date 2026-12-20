<?php

namespace Tests\Modules\Sandbox\Fakes;

use App\Modules\Sandbox\Services\Upstreams;
use App\Support\PartnerException;

/** 假的 installer / company / users / billing：记录调用，任务结果可按需改 */
class FakeUpstreams extends Upstreams
{
    /** @var list<array{0:string,1:mixed}> */
    public array $calls = [];

    /** @var array<int, array<string, mixed>> */
    public array $tasks = [];

    /** @var array<string, int> 幂等键 → 任务号 */
    public array $keys = [];

    public int $nextTask = 100;

    public int $nextCompany = 5000;

    public array $conflicts = [];

    public array $blockingLint = [];

    /** @var array<string, bool> meter → allowed */
    public array $quota = [];

    public bool $companyDown = false;

    public bool $snapshotRunsNow = true;

    public function createTask(string $kind, string $idempotencyKey, array $payload, int $delegationId, bool $runNow = false): array
    {
        $this->calls[] = ['task:'.$kind, $idempotencyKey];
        if (isset($this->keys[$idempotencyKey])) {
            return $this->tasks[$this->keys[$idempotencyKey]];
        }
        $id = $this->nextTask++;
        $this->keys[$idempotencyKey] = $id;
        $t = ['id' => $id, 'kind' => $kind, 'status' => 'PENDING', 'progress' => 0, 'error' => null, 'payload' => $payload, 'result' => null, 'logs' => [], 'next_seq' => 0];
        if ($kind === 'delegation_snapshot' && $runNow && $this->snapshotRunsNow) {
            $t['status'] = 'SUCCEEDED';
            $t['result'] = [
                'submission_package' => ['path' => '/pkg/'.$id.'-submission.json', 'hash' => 'sha256:sub'.$id],
                'summary' => ['added' => 2, 'modified' => 1, 'removed' => 1, 'lint_errors' => 0, 'lint_warnings' => 1],
                'tree' => [['key' => 'sys:5', 'type' => 'system', 'name' => '安全管理', 'op' => 'modified', 'children' => []]],
                'items' => [],
                'lint' => [['level' => 'warning', 'code' => 'DATAFACTORY_REF', 'msg' => '看板引用数据流', 'ref' => 'page:9']],
                'quota' => ['new_systems' => 1, 'forms_per_system' => ['sys:5' => 3]],
            ];
        }

        return $this->tasks[$id] = $t;
    }

    public function finish(int $taskId, string $status, array $result = []): void
    {
        $this->tasks[$taskId]['status'] = $status;
        $this->tasks[$taskId]['progress'] = 100;
        $this->tasks[$taskId]['result'] = $result;
        $this->tasks[$taskId]['error'] = $status === 'SUCCEEDED' ? null : ($result['error'] ?? $status);
    }

    public function task(int $taskId, int $afterSeq = 0): array
    {
        if (! isset($this->tasks[$taskId])) {
            throw new PartnerException('NOT_FOUND', '任务不存在', 404);
        }

        return $this->tasks[$taskId];
    }

    public function precheck(array $body): array
    {
        $this->calls[] = ['precheck', $body];

        return ['conflicts' => $this->conflicts, 'blocking_lint' => $this->blockingLint];
    }

    public function createSandboxCompany(int $originCompanyId, int $delegationId, string $delegationNo): array
    {
        if ($this->companyDown) {
            throw PartnerException::upstream('company');
        }
        $this->calls[] = ['company:create', $delegationId];

        return ['sandbox_company_id' => $this->nextCompany++];
    }

    public function destroySandboxCompany(int $sandboxCompanyId): array
    {
        $this->calls[] = ['company:destroy', $sandboxCompanyId];

        return [];
    }

    public function markUsersSandbox(int $sandboxCompanyId, int $delegationId): array
    {
        $this->calls[] = ['users:mark', $sandboxCompanyId];

        return [];
    }

    public function unmarkUsersSandbox(int $sandboxCompanyId): array
    {
        $this->calls[] = ['users:unmark', $sandboxCompanyId];

        return [];
    }

    public function revokeSandboxGrant(int $sandboxCompanyId): array
    {
        $this->calls[] = ['installer:revoke', $sandboxCompanyId];

        return ['revoked' => true];
    }

    public function putBillingAlias(int $sandboxCompanyId, int $originCompanyId, int $payerCompanyId, int $delegationId): array
    {
        $this->calls[] = ['billing:alias', [$sandboxCompanyId, $originCompanyId, $payerCompanyId, $delegationId]];

        return [];
    }

    public function deleteBillingAlias(int $sandboxCompanyId): array
    {
        $this->calls[] = ['billing:unalias', $sandboxCompanyId];

        return [];
    }

    public function billingCheck(int $companyId, string $meter, int $qty, ?int $current = null): array
    {
        $this->calls[] = ['billing:check', [$companyId, $meter, $qty]];
        $ok = $this->quota[$meter] ?? true;

        return $ok ? ['allowed' => true, 'meter' => $meter] : ['allowed' => false, 'meter' => $meter, 'reason_code' => 'QUOTA_EXCEEDED', 'limit' => 3, 'used' => 3];
    }

    public function count(string $what): int
    {
        return count(array_filter($this->calls, static fn ($c) => $c[0] === $what));
    }
}
