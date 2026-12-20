<?php

namespace App\Domain\Oss;

use DateTimeInterface;
use Illuminate\Support\Facades\Storage;

class ObjectStorageAdapter implements StorageAdapterInterface
{
    public function __construct(private string $disk)
    {
    }

    public function put(string $path, /* jdy2-upload: string|resource */ $content, array $options = []): void
    {
        // jdy2-upload: write failure
        if (Storage::disk($this->disk)->put($path, $content, $options) === false) {
            throw new \RuntimeException('文件保存失败，请重试');
        }
    }

    public function delete(string $path): bool
    {
        return Storage::disk($this->disk)->delete($path);
    }

    public function exists(string $path): bool
    {
        return Storage::disk($this->disk)->exists($path);
    }

    public function url(string $path): string
    {
        return Storage::disk($this->disk)->url($path);
    }

    public function temporaryUrl(string $path, DateTimeInterface $expiration): string
    {
        return Storage::disk($this->disk)->temporaryUrl($path, $expiration);
    }
}
