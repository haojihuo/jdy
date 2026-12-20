<?php

namespace App\Publish\Sync;

use App\Domain\Generation\Exceptions\StageConflictException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 「同步没完成」期间蓝图被锁（契约 43 · 7.5）。
 *
 * 是 StageConflictException 的子类：各处已有的 catch / 统一 409 处理照样生效；
 * 自带 render()，API 请求的回应码是 SYNC_INCOMPLETE 而不是通用的 STAGE_CONFLICT，前端据此提示「先继续同步」。
 */
class SyncIncompleteException extends StageConflictException
{
    public const CODE = 'SYNC_INCOMPLETE';

    public function __construct()
    {
        parent::__construct('上次同步没完成，先点「继续同步」，再接着改。', 409);
    }

    public function render(Request $request): ?JsonResponse
    {
        if (! $request->expectsJson() && ! $request->is('api/*')) {
            return null;
        }

        return response()->json(['code' => self::CODE, 'message' => $this->getMessage()], $this->status);
    }
}
