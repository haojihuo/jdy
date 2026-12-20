<?php

namespace App\Domain\Weixin;

use Illuminate\Support\Facades\Log;

/**
 * Structured WeChat ops logging: always includes cid/company_id, masks openid, extracts errcode.
 */
final class WeixinOpsLogger
{
    public static function maskOpenid(?string $openid): ?string
    {
        $openid = trim((string) $openid);
        if ($openid === '') {
            return null;
        }

        $len = mb_strlen($openid);
        if ($len <= 8) {
            return '****'.mb_substr($openid, -2);
        }

        return mb_substr($openid, 0, 4).'****'.mb_substr($openid, -4);
    }

    public static function extractErrcode(?string $message): ?int
    {
        $message = (string) $message;
        if ($message === '') {
            return null;
        }

        if (preg_match('/errcode\s*=\s*(\d+)/i', $message, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function context(int $companyId, array $extra = []): array
    {
        $ctx = [
            'company_id' => $companyId,
            'cid' => $companyId,
        ];

        if (array_key_exists('openid', $extra)) {
            $ctx['openid_masked'] = self::maskOpenid(
                is_scalar($extra['openid']) || $extra['openid'] === null
                    ? (string) ($extra['openid'] ?? '')
                    : ''
            );
            unset($extra['openid']);
        }

        if (isset($extra['error']) && is_string($extra['error']) && ! array_key_exists('errcode', $extra)) {
            $code = self::extractErrcode($extra['error']);
            if ($code !== null) {
                $extra['errcode'] = $code;
            }
        }

        return array_merge($ctx, $extra);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public static function info(string $event, int $companyId, array $extra = []): void
    {
        Log::info($event, self::context($companyId, $extra));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public static function warning(string $event, int $companyId, array $extra = []): void
    {
        Log::warning($event, self::context($companyId, $extra));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public static function error(string $event, int $companyId, array $extra = []): void
    {
        Log::error($event, self::context($companyId, $extra));
    }
}
