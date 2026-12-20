<?php

namespace Jdy2\TenantKit\Merge;

/**
 * XB2（RB2 P1-3）：回滚 / 残留重试前核对「生产现状」用的只读能力。
 *
 * 单独成接口、不往 ProductionWriter 里加方法（同 UndoCapableWriter 的理由）：别的写口实现不必跟着改。
 * Rollbacker 只在写口实现了本接口时才核对；MergeApplier 用它在写完发布范围后读回「发布写进去的样子」记进补偿记录。
 */
interface ProductionStateReader
{
    /**
     * 某栏目当前的表单发布范围（规范化：data_scope、member_scope、iam_user_ids 升序，按 data_scope|member_scope 排序，
     * 不含 sort_order / name）。没有发布配置返回 null。
     *
     * @return list<array{data_scope: string, member_scope: string, iam_user_ids: list<int>}>|null
     */
    public function currentPublishScopes(int $app, int $column): ?array;
}
