<?php

namespace Jdy2\TenantKit\Adapters;

use Jdy2\TenantKit\Adapters\Ports\AiToolPort;

/**
 * AI 小工具（M3 §3.5，E1）。工具定义自包含、无租户引用（04 §1.3），所以在合并之前装（phase=pre）：
 * 表单字段 specialSettings.aiBindings[].toolId 要在建表单时就指向目标企业的新工具。
 *
 * 导出：包内表单绑定到的工具 + 导出向导勾选的（options.ai_tools）；kind=ai_tool 时只导出勾选的。
 * 定义里的运行痕迹（id、版本号、统计、来源）去掉；reads[] / writes[]（M3 §8.4 声明）原样保留，由 ContentScanner 检查。
 */
final class AiTool implements Adapter
{
    private const DROP = ['id', 'company_id', 'created_by', 'created_at', 'updated_at', 'deleted_at', 'version', 'current_version', 'published_version', 'published_at', 'status', 'source', 'license_id', 'run_count', 'usage', 'stats', 'last_run_at'];

    public function __construct(private readonly AiToolPort $port) {}

    public function type(): string
    {
        return 'ai_tool';
    }

    public function phase(): string
    {
        return 'pre';
    }

    public function batch(): int
    {
        return 1;
    }

    public function prepare(ExportContext $ctx): void
    {
        $ids = array_map('intval', (array) ($ctx->options['ai_tools'] ?? []));
        if ($ctx->kind() !== 'ai_tool') {
            foreach ($ctx->logical->ofType('form') as $k => $f) {
                if ($ctx->scope->keys->known($k) === null) {
                    continue;
                }
                foreach ((array) ($f['data']['fieldSchema'] ?? []) as $field) {
                    foreach ((array) ($field['specialSettings']['aiBindings'] ?? []) as $b) {
                        if (is_array($b) && (int) ($b['toolId'] ?? 0) > 0) {
                            $ids[] = (int) $b['toolId'];
                        }
                    }
                }
            }
        }
        $ids = array_values(array_unique(array_filter($ids, static fn ($i) => $i > 0)));
        sort($ids);
        foreach ($ids as $id) {
            $tool = $this->port->exportTool($id);
            if ($tool === null) {
                $ctx->scope->report->error('AI_TOOL_NOT_EXPORTABLE', 'AI 小工具 #'.$id.' 导不出来（不存在、未发布或是市场来源工具不允许再导出）', 'tool:'.$id);

                continue;
            }
            $ctx->scope->keys->assign('tool:'.$id, 'tool', (string) ($tool['name'] ?? 'tool'.$id));
            $ctx->raw['ai_tool'][$id] = $tool;
        }
    }

    public function export(ExportContext $ctx): void
    {
        foreach ($ctx->raw['ai_tool'] ?? [] as $id => $tool) {
            $biz = (string) $ctx->scope->keys->known('tool:'.$id);
            $data = array_diff_key($tool, array_flip(self::DROP));
            $ctx->package->put($biz, 'ai_tool', (string) ($tool['name'] ?? $biz), null, $ctx->refs->toPortable($data, $ctx->scope, $biz));
        }
    }

    public function install(InstallContext $ctx): void
    {
        foreach ($ctx->package->ofType('ai_tool') as $biz => $o) {
            try {
                $def = $ctx->decode($o['data'], $biz);
                $id = $this->port->importTool($def, [
                    'source' => 'market',
                    'license_id' => $ctx->options['license_id'] ?? null,
                    'product_code' => $ctx->package->manifest['package']['id'] ?? null,
                    'sandbox' => $ctx->sandbox(),
                ]);
                $ctx->installed[$biz] = 'tool:'.$id;
                $ctx->record(['adapter' => $this->type(), 'op' => 'tool_imported', 'tool' => $id, 'name' => (string) $o['name']], '导入 AI 小工具「'.$o['name'].'」');
            } catch (\Throwable $e) {
                $ctx->fail('ai_tools', $biz, $e);
            }
        }
    }

    public function undo(array $entry): ?string
    {
        if (($entry['op'] ?? '') === 'tool_imported') {
            $this->port->deleteTool((int) $entry['tool']);

            return '删除导入的 AI 小工具「'.($entry['name'] ?? $entry['tool']).'」';
        }

        return null;
    }
}
