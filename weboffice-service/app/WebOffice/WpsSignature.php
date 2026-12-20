<?php

namespace App\WebOffice;

/**
 * WPS-2 签名（WebOffice 开放平台回调请求用的那套）。
 *
 * 文档：回调请求头
 *   Date          RFC1123
 *   Content-Type  Body 的 mime；GET 无 Body 时按实际请求头取（通常为空串）
 *   Content-Md5   Body 的 md5 hex 小写；Body 为空时改用 URI（路径）算 md5
 *   Authorization WPS-2:AppId:SHA1( AppSecret + Content-Md5 + Content-Type + Date ) hex 小写
 *
 * 同一套算法也用于我们主动调 WPS 开放接口（转换服务等）时给自己的请求签名。
 */
final class WpsSignature
{
    public function __construct(
        private readonly string $appId,
        private readonly string $appSecret,
    ) {}

    public function appId(): string
    {
        return $this->appId;
    }

    public static function contentMd5(string $body, string $uriPath): string
    {
        return md5($body !== '' ? $body : $uriPath);
    }

    public function sign(string $contentMd5, string $contentType, string $date): string
    {
        return 'WPS-2:'.$this->appId.':'.sha1($this->appSecret.$contentMd5.$contentType.$date);
    }

    /**
     * 校验一条回调请求。Content-Md5 为空 Body 时按「URI」算：WPS 算的是它请求的完整路径
     * （含控制台回调地址里的前缀，如 /wps/v3/3rd/files/x），我们在反代后面只看得到去前缀的路径，
     * 所以调用方把可能的几种 URI 写法都传进来，有一个对得上就行。
     *
     * @param  string|string[]  $path  不带 query 的候选 URI
     * @param  string|string[]  $pathWithQuery  带 query 的候选 URI
     * @return string|null 错误原因；null = 通过
     */
    public function verify(string $authorization, string $contentMd5Header, string $contentType, string $date, string $body, string|array $path, string|array $pathWithQuery): ?string
    {
        if ($this->appId === '' || $this->appSecret === '') {
            return 'app_not_configured';
        }
        if (! preg_match('/^WPS-2:([^:]+):([0-9a-f]{40})$/i', trim($authorization), $m)) {
            return 'authorization_malformed';
        }
        if ($m[1] !== $this->appId) {
            return 'app_id_mismatch';
        }
        if ($body !== '') {
            $candidates = [md5($body)];
        } else {
            // 空 Body 时签的是 URI。候选里不能有空串：否则一条「对空串签名」的请求可以挪到任何路径上用（Z-161）
            $uris = array_merge((array) $path, (array) $pathWithQuery);
            $candidates = array_values(array_unique(array_map('md5', array_filter($uris, fn ($u): bool => is_string($u) && $u !== ''))));
        }

        if ($contentMd5Header !== '' && ! in_array(strtolower($contentMd5Header), $candidates, true)) {
            return 'content_md5_mismatch';
        }

        $md5s = $contentMd5Header !== '' ? [strtolower($contentMd5Header)] : $candidates;
        foreach ($md5s as $md5) {
            $expected = sha1($this->appSecret.$md5.$contentType.$date);
            if (hash_equals($expected, strtolower($m[2]))) {
                return null;
            }
        }

        return 'signature_mismatch';
    }

    /** Date 头与本机时钟偏差是否可接受（防重放）。$skew ≤ 0 表示不校验。 */
    public static function dateFresh(string $date, int $skew, ?int $now = null): bool
    {
        if ($skew <= 0) {
            return true;
        }
        $ts = self::parseDate($date);
        if ($ts === null) {
            return false;
        }

        return abs(($now ?? time()) - $ts) <= $skew;
    }

    /**
     * WPS 的 Date 头形如 `Fri, 17 Oct 2026 19:03:04 CST`。PHP 把 CST 当美国中部时间（UTC-6），
     * 而 WPS 指的是中国标准时间（UTC+8），差 14 小时会被当成过期；这里把中国这边的缩写都换成明确的偏移。
     */
    public static function parseDate(string $date): ?int
    {
        $date = trim($date);
        if ($date === '') {
            return null;
        }
        $normalized = preg_replace('/\s+(CST|CDT|Asia\/Shanghai)$/i', ' +0800', $date) ?? $date;
        $ts = strtotime($normalized);

        return $ts === false ? null : $ts;
    }
}
