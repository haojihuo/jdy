<?php

namespace Jdy2\TenantKit\Adapters\Ports;

/**
 * oss 文件读写（打印模板图片、图标、富文本图片、示例数据附件）。installer 用 oss-service 内部口实现。
 * 安装时一律复制进目标企业 oss（biz_domain=market-asset），按 sha256 去重**仅限同一企业内**，绝不跨企业引用 url（M3 §8.3）。
 */
interface AssetPort
{
    /** @return array{bytes: string, mime: string, name?: string}|null 源企业文件；不存在返回 null */
    public function fetch(int $fileId): ?array;

    /** @return array{id: int, url?: string} 目标企业新文件 */
    public function upload(string $bytes, string $mime, string $name): array;

    public function delete(int $fileId): void;
}
