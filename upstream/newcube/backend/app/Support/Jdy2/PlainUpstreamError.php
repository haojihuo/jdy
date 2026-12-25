<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Client\Response as UpstreamResponse;
use Illuminate\Http\JsonResponse;

/**
 * 上游服务自己出错（500）时给人看的话。
 *
 * 上游的 500 多半是框架自带的「Server Error」，或一页英文报错。这里只在它没给中文说明、或说明里带网址和数据库报错时换掉；
 * 别的状态码、已经写好中文说明的 500，一律返回 null，由调用方原样透传。
 */
final class PlainUpstreamError
{
    public static function of(UpstreamResponse $response, string $code, string $message): ?JsonResponse
    {
        if ($response->status() !== 500) {
            return null;
        }
        $said = $response->json('message');
        if (is_string($said) && preg_match('/\p{Han}/u', $said) === 1 && preg_match('#https?://|\d+\.\d+\.\d+\.\d+|localhost|SQLSTATE#i', $said) !== 1) {
            return null;
        }
        $own = $response->json('code');

        return response()->json(['code' => is_string($own) && preg_match('/^[A-Z][A-Z0-9_]{1,63}$/', $own) === 1 ? $own : $code, 'message' => $message], 500);
    }
}
