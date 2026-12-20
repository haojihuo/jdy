<?php

namespace Jdy2\TenantKit\Tests\Market\Support;

use Jdy2\TenantKit\Adapters\Ports\DocgenPort;
use Jdy2\TenantKit\Adapters\Ports\MessagePort;

/** 消息推送 + 单据转换的内存实现（规则表：id => 规则） */
final class MemoryRules implements MessagePort, DocgenPort
{
    /** @var array<int, array<string, mixed>> */
    public array $messages = [];

    /** @var array<int, array<string, mixed>> */
    public array $rules = [];

    public int $next = 40;

    public function listMessages(int $systemId): array
    {
        return array_values(array_filter($this->messages, static fn ($m) => (int) $m['systemid'] === $systemId));
    }

    public function addMessage(array $message): int
    {
        $id = ++$this->next;
        $this->messages[$id] = ['id' => $id, 'status' => '停用'] + $message;

        return $id;
    }

    public function setEnabled(int $id, bool $enabled): void
    {
        if (isset($this->messages[$id])) {
            $this->messages[$id]['status'] = $enabled ? '启用' : '停用';
        }
        if (isset($this->rules[$id])) {
            $this->rules[$id]['status'] = $enabled ? 'enabled' : 'disabled';
        }
    }

    public function deleteMessage(int $id): void
    {
        unset($this->messages[$id]);
    }

    public function listRules(int $systemId): array
    {
        return array_values(array_filter($this->rules, static fn ($r) => (int) $r['source_system_id'] === $systemId || (int) $r['target_system_id'] === $systemId));
    }

    public function createRule(array $rule): int
    {
        $id = ++$this->next;
        $this->rules[$id] = ['id' => $id, 'status' => 'disabled'] + $rule;

        return $id;
    }

    public function deleteRule(int $id): void
    {
        unset($this->rules[$id]);
    }
}
