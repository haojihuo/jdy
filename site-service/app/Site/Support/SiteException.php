<?php

namespace App\Site\Support;

use RuntimeException;

/** 业务错误：统一渲染成 {code, message, data}（bootstrap/app.php） */
class SiteException extends RuntimeException
{
    /** @param  array<string, mixed>|null  $data */
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message, public readonly ?array $data = null)
    {
        parent::__construct($message);
    }

    public static function notFound(string $message = '还没有开通官网'): self
    {
        return new self(404, 'SITE_NOT_FOUND', $message);
    }

    /** @param  list<array{path: string, code: string, message: string}>  $errors */
    public static function invalid(array $errors, string $message = ''): self
    {
        $first = $errors[0]['message'] ?? '配置不合法';

        return new self(422, 'SITE_INVALID', $message !== '' ? $message : '配置有误：'.$first, ['errors' => array_slice($errors, 0, 100)]);
    }

    public static function conflict(int $revision): self
    {
        return new self(409, 'SITE_REVISION_CONFLICT', '站点已被其他人修改，请刷新后再改', ['revision' => $revision]);
    }

    public static function forbidden(string $code, string $message): self
    {
        return new self(403, $code, $message);
    }
}
