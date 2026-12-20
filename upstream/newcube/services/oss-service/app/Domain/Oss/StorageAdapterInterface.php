<?php

namespace App\Domain\Oss;

use DateTimeInterface;

interface StorageAdapterInterface
{
    public function put(string $path, /* jdy2-upload: string|resource */ $content, array $options = []): void;

    public function delete(string $path): bool;

    public function exists(string $path): bool;

    public function url(string $path): string;

    public function temporaryUrl(string $path, DateTimeInterface $expiration): string;
}
