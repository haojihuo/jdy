<?php

namespace App\Support\Jdy2;

use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

/**
 * jdy2 overlay 新增文件（契约 product/31 第 7 节「日志不写密钥、code、票据」）。company-service 与 users-service 各有一份同样的。
 *
 * 微信的接口把密钥、code、access_token 放在网址里。连不上微信时，HTTP 客户端抛的异常原文带着完整网址，
 * 会原样进日志，上游「成员绑定确认」那个公开接口甚至直接把异常原文回给调用方 —— 等于把密钥发出去。
 * 这里把「连不上 / 传到一半断了」换成一个没有内容的 504 响应：调用方本来就有「微信返回非 2xx」的处理，网址不会再出现在任何地方。
 * 用法和 Http::timeout() 一样，后面照常接 ->acceptJson()->get(...)。
 */
final class WeixinHttp
{
    public static function timeout(int $seconds): PendingRequest
    {
        return Http::timeout($seconds)->connectTimeout(min($seconds, 4))->withMiddleware(
            static fn (callable $handler): callable => static function (RequestInterface $request, array $options) use ($handler) {
                try {
                    $promise = $handler($request, $options);
                } catch (TransferException) {
                    return Create::promiseFor(new Response(504));
                }

                return $promise->then(
                    null,
                    static fn ($reason) => $reason instanceof TransferException
                        ? new Response(504)
                        : Create::rejectionFor($reason)
                );
            }
        );
    }
}
