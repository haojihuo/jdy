<?php

namespace App\Http\Concerns;

use App\Http\Support\StreamSlots;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SSE 接口的并发名额（规则见 Http\Support\StreamSlots，审计 Z-047）。
 */
trait LimitsStreams
{
    /**
     * 给这条流申请名额。拿不到返回 null，控制器应当回 {@see tooManyStreams()}。
     *
     * @return array{company: int, token: string}|null
     */
    protected function acquireStream(Request $request, string $scope): ?array
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        $token = app(StreamSlots::class)->acquire($companyId, $userId, $scope);

        return $token === null ? null : ['company' => $companyId, 'token' => $token];
    }

    /** 续期；false = 已被同一用户的新连接顶掉，应当收尾 */
    protected function streamAlive(array $slot): bool
    {
        return app(StreamSlots::class)->touch($slot['company'], $slot['token']);
    }

    protected function releaseStream(array $slot): void
    {
        app(StreamSlots::class)->release($slot['company'], $slot['token']);
    }

    /** 429：前端的事件流订阅拿到非 200 会退回轮询接口，不影响后台任务 */
    protected function tooManyStreams(): JsonResponse
    {
        return response()->json([
            'code' => 'AI_STREAM_LIMIT',
            'message' => '同时打开的实时进度连接过多，已改为定时刷新。请关闭多余的页签。',
        ], 429, ['Retry-After' => '15']);
    }
}
