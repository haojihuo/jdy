<?php

namespace Jdy2\TenantKit\Merge;

/**
 * 第二批（W1，G §5 ①）：回滚要用、但上游公开接口没有的三个反操作，由 overlay 内部口提供
 * （forms-service DELETE /api/v1/internal/jdy2/form-definitions/{id}、print-service POST /api/v1/internal/jdy2/print-templates/{id}/restore、
 *  company-service DELETE /api/v1/internal/jdy2/form-publish/{app}/{column}，补丁 57-sandbox-delete-endpoints.mjs 注册）。
 *
 * 单独成接口、不往 ProductionWriter 里加方法：别的实现（市场的写口、测试替身）不必跟着改；
 * Rollbacker 只在写口实现了本接口时才用，否则退回原来的做法（另存一版旧定义 / 重建打印模板得到新 id）。
 */
interface UndoCapableWriter
{
    /**
     * 删掉一版表单定义（MySQL 索引行 + Mongo 正文）。
     * 返回 false = 这一版已经被数据引用（验收期里录过数据），不能删，由调用方退回「另存一版旧定义」；
     * 已经不存在也算成功（幂等）。其他失败抛 WriteFailure。
     */
    public function deleteDefinition(int $app, int $column, int $definitionId): bool;

    /** 恢复软删的打印模板（原 id 原内容）；本来就没删也算成功。失败抛 WriteFailure */
    public function restorePrintTemplate(int $app, int $templateId): void;

    /** 删掉某栏目的表单发布配置（发布前没有、发布时新写的那份）；本来就没有也算成功。失败抛 WriteFailure */
    public function unpublishForm(int $app, int $column): void;
}
