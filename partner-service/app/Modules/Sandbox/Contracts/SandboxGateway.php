<?php

namespace App\Modules\Sandbox\Contracts;

/**
 * 契约 product/13 §7：F 调 G 只通过这个接口（签名逐字照抄契约）。实现：App\Modules\Sandbox\Services\SandboxService。
 */
interface SandboxGateway {
  public function create(int $delegationId, int $customerCompanyId, array $systemIds, bool $withSampleData): array; // {sandbox_company_id, task_id}
  public function status(int $delegationId): array;      // {state: CREATING|READY|FAILED|PUBLISHING|PUBLISHED|ROLLED_BACK|DESTROYED, progress, error?}
  public function snapshotForReview(int $delegationId, int $submissionId): array; // {diff_id, lint:[{level, msg, ref}], summary}
  public function precheckPublish(int $delegationId, int $submissionId): array;   // {ok, quota_issues:[], conflicts:[]}
  public function publish(int $delegationId, int $submissionId, array $options): array; // {task_id}
  public function rollback(int $delegationId): array;    // {task_id}；验收期 14 天内
  public function destroy(int $delegationId): void;      // 委托结束 30 天后
}
