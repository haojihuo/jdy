<?php

namespace Jdy2\TenantKit\Tests\Market\Support;

use Jdy2\TenantKit\Adapters\Ports\AssetPort;

final class MemoryAssets implements AssetPort
{
    /** @var array<int, array{bytes: string, mime: string, name: string}> */
    public array $files = [];

    public int $next = 500;

    public function fetch(int $fileId): ?array
    {
        return $this->files[$fileId] ?? null;
    }

    public function upload(string $bytes, string $mime, string $name): array
    {
        $id = $this->next++;
        $this->files[$id] = ['bytes' => $bytes, 'mime' => $mime, 'name' => $name];

        return ['id' => $id, 'url' => '/oss/files/'.$id];
    }

    public function delete(int $fileId): void
    {
        unset($this->files[$fileId]);
    }
}
