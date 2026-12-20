<?php

namespace Jdy2\TenantKit\Adapters\Ports;

/** 二维码配置（qrstudio E3，方案 B 内部口令，二批；MG 交付 server/market-patches/qrstudio/**）。 */
interface QrCodePort
{
    /** @return list<array<string, mixed>> 该系统下的二维码配置（含 id、display_fields） */
    public function listConfigs(int $systemId): array;

    /** @param array<string, mixed> $config @return int 配置 id */
    public function createConfig(array $config): int;

    public function setEnabled(int $id, bool $enabled): void;

    public function deleteConfig(int $id): void;
}
