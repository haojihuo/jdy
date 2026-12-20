<?php

namespace App\Domain\Org;

/**
 * 部门关系同步 diff 结果（P0-5 转岗日志使用）。
 */
final class DeptSyncResult
{
    /**
     * @param  list<array{dept_id: int, is_dept_head: bool, is_primary: bool}>  $added
     * @param  list<array{dept_id: int, dept_name: string}>  $removed
     * @param  list<array{dept_id: int, is_dept_head_changed: bool, is_primary_changed: bool}>  $updated
     */
    public function __construct(
        public readonly array $added = [],
        public readonly array $removed = [],
        public readonly array $updated = [],
    ) {}

    public function hasChanges(): bool
    {
        return $this->added !== [] || $this->removed !== [] || $this->updated !== [];
    }
}
