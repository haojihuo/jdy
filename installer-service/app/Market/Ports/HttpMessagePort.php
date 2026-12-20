<?php

namespace App\Market\Ports;

use App\Market\Support\ServiceHttp;
use Jdy2\TenantKit\Adapters\Ports\MessagePort;

/**
 * 消息推送（crontab E2）：直连 127.0.0.1:9217/web/jdy2_market.php（经 nginx /crontab/ 会带反代头被 404）。
 * list 带 sendmanids_format=kit（m:1,m:2,d:3,f:x，kit 三种格式都认，这里取最规整的）；add 新规则默认停用，由 kit 决定是否启用。
 */
final class HttpMessagePort implements MessagePort
{
    public function __construct(private readonly PortContext $c) {}

    public function listMessages(int $systemId): array
    {
        $d = $this->send('GET', 'list', null, ['system_id' => $systemId, 'sendmanids_format' => 'kit']);

        return array_values((array) ($d['messages'] ?? []));
    }

    public function addMessage(array $message): int
    {
        $d = $this->send('POST', 'add', ['message' => $message, 'idempotency_key' => $this->c->idem('msg', $message)]);

        return (int) ($d['id'] ?? 0);
    }

    public function setEnabled(int $id, bool $enabled): void
    {
        $this->send('POST', 'set_enabled', ['id' => $id, 'enabled' => $enabled]);
    }

    public function deleteMessage(int $id): void
    {
        $this->send('POST', 'delete', ['ids' => [$id]]);
    }

    public function suspend(array $ids): array
    {
        return $this->send('POST', 'suspend', ['ids' => array_values($ids)]);
    }

    public function resume(array $items): array
    {
        return $this->send('POST', 'resume', ['items' => array_values($items)]);
    }

    private function send(string $method, string $action, ?array $body, array $query = []): array
    {
        $url = ServiceHttp::url('crontab', '').'?'.http_build_query(['action' => $action] + $query);

        return ServiceHttp::send('crontab', $method, $url, ServiceHttp::marketHeaders('crontab', $this->c->companyId, $this->c->userId), $method === 'GET' ? [] : $body);
    }
}
