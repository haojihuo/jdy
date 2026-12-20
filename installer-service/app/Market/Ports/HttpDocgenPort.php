<?php

namespace App\Market\Ports;

use App\Market\Support\Operator;
use App\Market\Support\ServiceHttp;
use Jdy2\TenantKit\Adapters\Ports\DocgenPort;

/**
 * 单据转换（docgen 9223，/api/v1/internal/market/docgen/*）。
 * set-enabled true 必须带 X-User-Id，且此人要有来源 / 目标表单的设计权限（MG 注意项）：PortContext 的 userId = 安装人
 * （市场安装要求超管或该系统可设计的管理员，契约 §2 STAFF_FORBIDDEN），审核沙箱里用沙箱超管。
 */
final class HttpDocgenPort implements DocgenPort
{
    private const P = '/api/v1/internal/market/docgen';

    public function __construct(private readonly PortContext $c) {}

    public function listRules(int $systemId): array
    {
        $d = ServiceHttp::send('docgen', 'GET', ServiceHttp::url('docgen', self::P.'/rules'), $this->h(), ['system_id' => $systemId, 'raw' => 1]);

        return array_values((array) ($d['rules'] ?? []));
    }

    public function createRule(array $rule): int
    {
        $d = ServiceHttp::send('docgen', 'POST', ServiceHttp::url('docgen', self::P.'/rules/create'), $this->h(), ['rule' => $rule, 'idempotency_key' => $this->c->idem('dg', $rule)]);

        return (int) ($d['id'] ?? 0);
    }

    public function setEnabled(int $id, bool $enabled): void
    {
        ServiceHttp::send('docgen', 'POST', ServiceHttp::url('docgen', self::P.'/rules/set-enabled'), $this->h(), ['id' => $id, 'enabled' => $enabled]);
    }

    public function deleteRule(int $id): void
    {
        ServiceHttp::send('docgen', 'POST', ServiceHttp::url('docgen', self::P.'/rules/delete'), $this->h(), ['ids' => [$id]]);
    }

    public function suspend(array $ids): array
    {
        return ServiceHttp::send('docgen', 'POST', ServiceHttp::url('docgen', self::P.'/rules/suspend'), $this->h(), ['ids' => array_values($ids)]);
    }

    public function resume(array $items): array
    {
        return ServiceHttp::send('docgen', 'POST', ServiceHttp::url('docgen', self::P.'/rules/resume'), $this->h(), ['items' => array_values($items)]);
    }

    private function h(): array
    {
        // K1：审核沙箱试装 / 撤装没有「点按钮的人」（userId=0），docgen 要求 X-User-Id → 用系统操作人（沙箱超管，见 Support/Operator.php）
        return ServiceHttp::marketHeaders('docgen', $this->c->companyId, Operator::id($this->c->userId));
    }
}
