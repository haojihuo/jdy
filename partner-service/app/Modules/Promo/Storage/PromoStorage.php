<?php

namespace App\Modules\Promo\Storage;

use Symfony\Component\HttpFoundation\Response;

/**
 * 成片存储（PROMO_STORAGE=local|oss）。键形如 renders/2026/12/<id>-<s>.mp4，只由本模块生成，不接受外部输入。
 */
interface PromoStorage
{
    /** 把本地临时文件存进去（存完调用方删临时文件） */
    public function put(string $key, string $localFile, string $mime): void;

    public function delete(string $key): void;

    public function exists(string $key): bool;

    /** 给浏览器的下载响应：local 直接回文件（附件），oss 302 到短时效的预签名地址 */
    public function respond(string $key, string $downloadName, string $mime, bool $inline = false): Response;
}
