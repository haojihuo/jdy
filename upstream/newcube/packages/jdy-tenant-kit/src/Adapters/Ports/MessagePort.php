<?php

namespace Jdy2\TenantKit\Adapters\Ports;

/**
 * 消息推送（crontab E2：认 X-Market-Internal-Token，cid 从可信头取，MG 交付 server/crontab-patches/market-*）。
 * 原始消息的字段照 companymessagedetail（含拼错的键 imageUr1 / clickAetionWrl / specifial，原样保留）。
 */
interface MessagePort
{
    /** @return list<array<string, mixed>> 该系统下的消息规则（含 id） */
    public function listMessages(int $systemId): array;

    /** @param array<string, mixed> $message @return int 新规则 id（crontab 不回 id 时由实现按标题回查） */
    public function addMessage(array $message): int;

    public function setEnabled(int $id, bool $enabled): void;

    public function deleteMessage(int $id): void;
}
