<?php

namespace App\Jdy2Io;

use App\Domain\Forms\FormInstanceQueryService;

/**
 * jdy2 overlay（第四波 Z1）：导出取数（契约 Z1 导出第 1–2 条）。
 *
 * 直接调上游 FormInstanceQueryService::queryPage——就是 POST /forms/instances/query 背后那一个，
 * 带同一份数据权限（access）、同一套筛选 / 关键词 / 排序，每页 200 条一页页取，所以不会绕过数据权限，
 * 导出的范围和列表看到的一致。超过上限（10000）直接拒绝，提示缩小范围。
 * 返回原始值，显示格式化（选项文字、成员姓名、日期）由前端用列表同一套代码做。
 */
final class ExportService
{
    public function __construct(private readonly IoContext $ctx) {}

    /**
     * @param  array<string, mixed>  $query  已校验的 query 参数（与 /forms/instances/query 同名）
     * @return array{total: int, items: list<array<string, mixed>>}
     */
    public function fetch(array $query): array
    {
        $max = (int) config('jdy2_forms_io.max_export_rows', 10000);
        $perPage = 200;
        $base = [
            'company_id' => $this->ctx->companyId,
            'system_id' => $this->ctx->headerSystemId,
            'definition_id' => $this->ctx->requestDefinitionId,
            'field_ids' => array_values($query['field_ids'] ?? []),
            'per_page' => $perPage,
            'status' => trim((string) ($query['status'] ?? '')),
            'sort_field' => trim((string) ($query['sort_field'] ?? '')),
            'sort_order' => (string) ($query['sort_order'] ?? 'asc'),
            'with_subform_counts' => true,
            'with_status_counts' => false,
            'filters' => is_array($query['filters'] ?? null) ? $query['filters'] : [],
            'filter_match_mode' => (string) ($query['filter_match_mode'] ?? 'all'),
            'keyword' => trim((string) ($query['keyword'] ?? '')),
            'keyword_field_ids' => array_values($query['keyword_field_ids'] ?? []),
            'field_types' => is_array($query['field_types'] ?? null) ? $query['field_types'] : [],
            'subform_specs' => [],
            'access' => $this->ctx->access,
        ];
        $svc = app(FormInstanceQueryService::class);
        $first = $svc->queryPage($base + ['page' => 1]);
        $total = (int) ($first['pagination']['total'] ?? 0);
        if ($total > $max) {
            throw new IoRejected(422, 'FORM_EXPORT_TOO_MANY', "符合条件的数据有 {$total} 条，一次最多导出 {$max} 条，请先筛选缩小范围", ['total' => $total, 'limit' => $max]);
        }
        // 套餐单次导出上限（form_export_max_rows）：超过就问 billing，拒绝时 402 QUOTA_EXCEEDED（带 limit / upgrade_to）
        if ($total > IoBilling::exportLimit($this->ctx->companyId)) {
            IoBilling::checkExportRows($this->ctx->companyId, $this->ctx->userId, $total);
        }
        $items = $first['items'] ?? [];
        $pages = (int) ceil($total / $perPage);
        for ($page = 2; $page <= $pages && count($items) < $max; $page++) {
            $this->ctx->reconnect();
            $res = $svc->queryPage($base + ['page' => $page]);
            $chunk = $res['items'] ?? [];
            if ($chunk === []) {
                break;
            }
            array_push($items, ...$chunk);
        }
        $this->ctx->reconnect();

        return ['total' => count($items), 'items' => array_slice($items, 0, $max)];
    }

    /** 给记录看的筛选摘要：只有条件的个数和种类，不带任何值（契约：审计不带数据内容） */
    public static function filterSummary(array $query): string
    {
        $parts = [];
        $status = trim((string) ($query['status'] ?? ''));
        $parts[] = '视图：'.($status === 'draft' ? '草稿' : ($status === 'submitted' ? '已提交' : '全部'));
        $n = is_array($query['filters'] ?? null) ? count($query['filters']) : 0;
        if ($n > 0) {
            $parts[] = "筛选条件 {$n} 个";
        }
        if (trim((string) ($query['keyword'] ?? '')) !== '') {
            $parts[] = '有关键词';
        }
        if (trim((string) ($query['sort_field'] ?? '')) !== '') {
            $parts[] = '自定义排序';
        }
        $cols = is_array($query['columns'] ?? null) ? count($query['columns']) : 0;
        if ($cols > 0) {
            $parts[] = "导出 {$cols} 列";
        }

        return mb_substr(implode('；', $parts), 0, 480);
    }

    /** 文件名用的表单名：去掉文件系统和表格软件不认的字符 */
    public static function safeFileBase(string $title): string
    {
        $s = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F\x7F]+/u', '', $title) ?? '';
        $s = ltrim(trim($s), '.=+-@');
        $s = mb_substr($s, 0, 60);

        return $s !== '' ? $s : '表单数据';
    }
}
