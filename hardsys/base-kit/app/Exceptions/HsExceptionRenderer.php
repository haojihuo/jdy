<?php

namespace App\Exceptions;

use App\Hs\HsException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * 统一错误输出（ai-locked）：永远是 {code, message}，不回显堆栈 / SQL / 文件路径。
 */
final class HsExceptionRenderer
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->dontReport([HsException::class]);

        $exceptions->render(function (HsException $e, Request $request) {
            return response()->json(array_merge(['code' => $e->errorCode, 'message' => $e->getMessage()], array_filter($e->detail, fn ($v) => $v !== null)), $e->status);
        });

        $exceptions->render(function (ValidationException $e, Request $request) {
            return response()->json(['code' => 'HS_INVALID', 'message' => $e->validator->errors()->first(), 'errors' => $e->errors()], 422);
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            return response()->json(['code' => 'HS_UNAUTHENTICATED', 'message' => '请从津点云平台进入本系统'], 401);
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            if ($e instanceof HttpExceptionInterface) {
                $status = $e->getStatusCode();
                // Laravel 先把 ModelNotFoundException 包成 404 HttpException，这里按原因区分「记录不存在」
                if ($status === 404 && $e->getPrevious() instanceof ModelNotFoundException) {
                    return response()->json(['code' => 'HS_NOT_FOUND', 'message' => '数据不存在'], 404);
                }
                $msg = match ($status) {
                    404 => '接口不存在',
                    405 => '请求方法不允许',
                    429 => '请求太频繁',
                    default => ($e->getMessage() !== '' ? $e->getMessage() : '请求失败'),
                };

                return response()->json(['code' => 'HS_HTTP_'.$status, 'message' => $msg], $status, $e->getHeaders());
            }
            $ref = substr(bin2hex(random_bytes(6)), 0, 12);
            Log::error('hs unhandled ['.$ref.']: '.$e->getMessage(), ['exception' => $e]);

            return response()->json(['code' => 'HS_INTERNAL', 'message' => '系统出错了，请稍后重试（参考号 '.$ref.'）'], 500);
        });
    }
}
