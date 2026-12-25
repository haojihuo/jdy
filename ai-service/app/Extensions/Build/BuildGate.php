<?php

namespace App\Extensions\Build;

use App\Tools\Runtime\ToolException;
use Illuminate\Http\Request;

/**
 * 对话里的这一句要不要花钱（PlanGate 用）。认证照、点选项、改名、做不了的事都由程序回答，不冻结点数：
 * 企业点数用完了也要能把话说完、能发布。真正的底线在执行层：说好不花钱的，服务里不许再调模型。
 */
class BuildGate
{
    /** 请求属性：这一句按不花钱放行的 */
    public const FREE = 'ext_build_free';

    public function __construct(private readonly BuildService $service) {}

    public function free(Request $request, string $rel, int $companyId, int $userId): bool
    {
        if (! (bool) config('extensions.chat', false)) {
            return true; // 没开放：控制器回 404
        }
        try {
            if ($rel === 'tools/build-sessions') {
                $open = BuildInput::open($request);
                $s = $this->service->opened($companyId, $userId, $open['client_token'])
                    ?? new BuildSession(['company_id' => $companyId, 'user_id' => $userId, 'rev' => 1, 'stage' => 'ask', 'status' => BuildSession::ACTIVE] + BuildService::blank($open));
                $rev = 1;
            } else {
                $s = $this->service->find($companyId, $userId, (int) $request->route('build', 0));
                $rev = BuildInput::rev($request);
            }
            if ($s->status !== BuildSession::ACTIVE || $s->busy() || $s->rev !== $rev || $this->service->done($s, BuildInput::token($request))) {
                return true; // 只会把现在的会话还回去，或者退回
            }

            return ! str_ends_with($rel, '/trial') && ! $this->service->plan($s, BuildInput::message($request, $s))[1]['model'];
        } catch (ToolException) {
            return true; // 参数不对、密钥、没有这个会话：控制器会退回
        }
    }
}
