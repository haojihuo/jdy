<?php

namespace App\Domain\Guide\Http;

use App\Domain\Context\Conversation\ConversationContext;
use App\Domain\Context\Conversation\ConversationSource;
use App\Domain\Guide\Models\GuideSession;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * R3 对话上下文：教程问答 / 平台配置助手这个会话「AI 记得什么」、手动整理、清空。前缀 platform-content/guide。
 * 和会话本身一样只有本人看得到（别人一律 404），每个动作先过平台管理员判定。
 */
class GuideConversationController extends Controller
{
    use GuideGate;

    public function __construct(private readonly ConversationContext $context) {}

    public function show(Request $request, int $session): JsonResponse
    {
        return $this->guard($request, fn () => $this->view($this->session($request, $session)));
    }

    public function compress(Request $request, int $session): JsonResponse
    {
        return $this->guard($request, function () use ($request, $session) {
            $s = $this->session($request, $session);
            $r = $this->context->compress(ConversationContext::KIND_GUIDE, (int) $s->company_id, (int) $s->id, $this->actorId($request) ?: null,
                static fn (int $after): array => ConversationSource::guide($s, $after),
                static fn (): array => ConversationSource::guideGuard($s));

            return $this->view($s) + ['result' => $r];
        });
    }

    public function clear(Request $request, int $session): JsonResponse
    {
        return $this->guard($request, function () use ($request, $session) {
            $s = $this->session($request, $session);
            $this->context->clear(ConversationContext::KIND_GUIDE, (int) $s->company_id, (int) $s->id, ConversationSource::guideLastId($s));

            return $this->view($s) + ['result' => ['status' => 'cleared', 'message' => '已经新开话题：之前的问答不再交给 AI。']];
        });
    }

    private function view(GuideSession $s): array
    {
        return $this->context->view(ConversationContext::KIND_GUIDE, (int) $s->company_id, (int) $s->id,
            static fn (int $after): array => ConversationSource::guide($s, $after));
    }

    private function session(Request $request, int $id): GuideSession
    {
        return GuideSession::query()
            ->where('company_id', (int) $request->headers->get('X-Company-Id', 0))
            ->where('user_id', $this->actorId($request))
            ->whereKey($id)->first() ?? throw $this->missing('会话不存在');
    }
}
