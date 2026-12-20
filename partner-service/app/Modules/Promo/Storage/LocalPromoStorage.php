<?php

namespace App\Modules\Promo\Storage;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/** 本地目录（默认 storage/app/promo）。部署时这个目录要在备份范围内、不在 public 下 */
final class LocalPromoStorage implements PromoStorage
{
    public function __construct(private readonly string $root) {}

    public function put(string $key, string $localFile, string $mime): void
    {
        $dst = $this->path($key);
        if (! is_dir(dirname($dst))) {
            mkdir(dirname($dst), 0750, true);
        }
        if (! @rename($localFile, $dst)) {
            // 跨挂载点（php-fpm PrivateTmp 等）rename 会失败：复制后删掉临时文件（RP R-10）
            if (! copy($localFile, $dst)) {
                throw new \RuntimeException('成片保存失败');
            }
            @unlink($localFile);
        }
        @chmod($dst, 0640);
    }

    public function delete(string $key): void
    {
        $p = $this->path($key);
        if (is_file($p)) {
            @unlink($p);
        }
    }

    public function exists(string $key): bool
    {
        return is_file($this->path($key));
    }

    public function respond(string $key, string $downloadName, string $mime, bool $inline = false): Response
    {
        $r = new BinaryFileResponse($this->path($key), 200, ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store'], false);
        $r->setContentDisposition($inline ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT, $downloadName, 'promo.mp4');

        return $r;
    }

    private function path(string $key): string
    {
        if (! preg_match('#^[a-z0-9][a-z0-9/_.-]{0,200}$#', $key) || str_contains($key, '..')) {
            throw new \InvalidArgumentException('非法存储键');
        }

        return rtrim($this->root, '/').'/'.$key;
    }
}
