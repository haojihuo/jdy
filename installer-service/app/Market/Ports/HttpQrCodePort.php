<?php

namespace App\Market\Ports;

use App\Market\Support\ServiceHttp;
use Jdy2\TenantKit\Adapters\Ports\QrCodePort;

/** 二维码（qrstudio 9218 /internal/market，二批）。setEnabled(false) 走 disable（按包停用，之后 resume 不会打开它）。 */
final class HttpQrCodePort implements QrCodePort
{
    public function __construct(private readonly PortContext $c) {}

    public function listConfigs(int $systemId): array
    {
        $d = ServiceHttp::send('qrstudio', 'GET', ServiceHttp::url('qrstudio', '/qr-configs/export'), $this->h(), ['system_id' => $systemId, 'raw' => 1]);

        return array_values((array) ($d['items'] ?? []));
    }

    public function createConfig(array $config): int
    {
        // kit 的 QrCode::install 建好后自己决定启停（沙箱里停用），这里先按启用建
        $d = ServiceHttp::send('qrstudio', 'POST', ServiceHttp::url('qrstudio', '/qr-configs/raw-create'), $this->h(), ['config' => $config, 'enable' => true, 'idempotency_key' => $this->c->idem('qr', $config)]);

        return (int) ($d['id'] ?? 0);
    }

    public function setEnabled(int $id, bool $enabled): void
    {
        ServiceHttp::send('qrstudio', 'POST', ServiceHttp::url('qrstudio', $enabled ? '/qr-configs/enable' : '/qr-configs/disable'), $this->h(), ['ids' => [$id]]);
    }

    public function deleteConfig(int $id): void
    {
        ServiceHttp::send('qrstudio', 'POST', ServiceHttp::url('qrstudio', '/qr-configs/delete'), $this->h(), ['ids' => [$id]]);
    }

    public function suspend(array $ids): array
    {
        return ServiceHttp::send('qrstudio', 'POST', ServiceHttp::url('qrstudio', '/qr-configs/suspend'), $this->h(), ['ids' => array_values($ids)]);
    }

    public function resume(array $items): array
    {
        return ServiceHttp::send('qrstudio', 'POST', ServiceHttp::url('qrstudio', '/qr-configs/resume'), $this->h(), ['items' => array_values($items)]);
    }

    private function h(): array
    {
        return ServiceHttp::marketHeaders('qrstudio', $this->c->companyId, $this->c->userId);
    }
}
