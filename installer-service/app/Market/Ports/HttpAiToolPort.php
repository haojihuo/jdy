<?php

namespace App\Market\Ports;

use App\Market\Support\ServiceHttp;
use App\Support\InstallerException;
use Jdy2\TenantKit\Adapters\Ports\AiToolPort;

/** AI 小工具（ai-service E1，MG.md §6）。mirror=true 只在升级时导出客户现状用（上架打包不带，否则买来的工具可被重新上架）。 */
final class HttpAiToolPort implements AiToolPort
{
    public function __construct(private readonly PortContext $c, private readonly bool $mirror = false) {}

    public function exportTool(int $toolId): ?array
    {
        try {
            return ServiceHttp::send('ai', 'GET', ServiceHttp::url('ai', '/api/v1/internal/tools/'.$toolId.'/export'.($this->mirror ? '?purpose=mirror' : '')), $this->h());
        } catch (InstallerException $e) {
            if (in_array($e->status, [403, 404], true)) {
                return null;
            }
            throw $e;
        }
    }

    public function importTool(array $tool, array $options): int
    {
        $body = ['tool' => $tool, 'source' => 'market', 'license_id' => $options['license_id'] ?? null, 'product_code' => $options['product_code'] ?? null,
            'sandbox' => (bool) ($options['sandbox'] ?? $this->c->sandbox), 'idempotency_key' => $this->c->idem('tool', $tool)];
        if (! empty($options['existing_tool_id'])) {
            $body['existing_tool_id'] = (int) $options['existing_tool_id'];
        }
        $d = ServiceHttp::send('ai', 'POST', ServiceHttp::url('ai', '/api/v1/internal/tools/import'), $this->h(), $body);

        return (int) ($d['tool_id'] ?? 0) ?: throw new InstallerException('UPSTREAM_ERROR', 'ai-service 没有返回工具号', 502);
    }

    public function deleteTool(int $toolId): void
    {
        ServiceHttp::send('ai', 'POST', ServiceHttp::url('ai', '/api/v1/internal/tools/'.$toolId.'/delete'), $this->h());
    }

    /** license_enforce：停用 / 还原（ai-service 自己记 prev 状态） */
    public function suspend(int $toolId): array
    {
        return ServiceHttp::send('ai', 'POST', ServiceHttp::url('ai', '/api/v1/internal/tools/'.$toolId.'/suspend'), $this->h());
    }

    public function resume(int $toolId): array
    {
        return ServiceHttp::send('ai', 'POST', ServiceHttp::url('ai', '/api/v1/internal/tools/'.$toolId.'/resume'), $this->h());
    }

    private function h(): array
    {
        return ServiceHttp::marketHeaders('ai', $this->c->companyId, $this->c->userId);
    }
}
