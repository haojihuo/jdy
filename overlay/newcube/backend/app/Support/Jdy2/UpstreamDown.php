<?php

namespace App\Support\Jdy2;

use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 网关转发时上游连不上、超时，控制器自己又没接住的，在这里统一回 502 加一句中文；以前是 500「Server Error」。
 *
 * 只认 ConnectionException，日志照常记。控制器和中间件自己接住的走不到这里，不受影响。
 * 不给 code：页面上有几处看到 502 又没有 code，才当成「不确定办成没有」来处理。
 */
final class UpstreamDown
{
    /** 给机器调的地址，对方只看状态码，没有人看提示：保持原样（500） */
    public const MACHINE = [
        'api/v1/weixin/callback',                      // 微信服务器推消息
        'api/v1/weixin/domain-verify/file/*',          // 微信来取域名校验文件
        'api/v1/pay/notify/*',                         // 微信、支付宝等支付结果通知
        'api/v1/mp/notify',                            // 小程序平台通知
        'api/v1/data-factory/flows/*/scheduled-run',   // 定时平台来触发数据流
        'api/v1/internal/*',                           // 自家服务之间互相调的
    ];

    public static function register(Exceptions $exceptions): void
    {
        $exceptions->render(static fn (ConnectionException $e, Request $request): ?JsonResponse => self::answer($e, $request));
    }

    public static function answer(ConnectionException $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*') || $request->is(...self::MACHINE)) {
            return null;
        }
        // 保存、提交这类请求如果是等超时，对方可能已经办成了，不能让人直接再点一次
        $message = $request->isMethodSafe() || self::neverReached($e)
            ? '服务暂时连不上，请稍后再试。'
            : '等了很久没有收到结果，不确定办成没有。请先刷新看一下，再决定要不要重做。';

        return new JsonResponse(['message' => $message], 502);
    }

    /** 域名解析不了（6）、端口连不上（7）：请求根本没发出去 */
    private static function neverReached(ConnectionException $e): bool
    {
        $from = $e->getPrevious();
        $errno = $from instanceof \GuzzleHttp\Exception\ConnectException ? ($from->getHandlerContext()['errno'] ?? null) : null;

        return in_array($errno, [6, 7], true);
    }
}
