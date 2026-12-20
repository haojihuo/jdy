<?php

namespace App\Domain\Context\Http;

use App\Domain\Context\Conversation\ConversationContext;
use App\Domain\Context\Conversation\ConversationSource;
use App\Http\Controllers\Controller;
use App\Models\AiGenSession;
use App\Models\AiInsightSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * R3 对话上下文：悬浮窗里看「AI 记得什么」、手动整理、清空 / 新开话题。路由见 routes/ai_context.php。
 *
 *  - 工作台会话 sessions/{session}/conversation：同企业才找得到（和会话本身、附件一样），别的企业一律 404；
 *    绑定了手建系统的会话再由 BoundSessionGuard 按搭建权限拦；只读成员能看、不能整理 / 清空（AiAccessControl）。
 *  - AI 问数 insight/sessions/{session}/conversation：会话只属于开它的人，别人（同企业也一样）一律 404。
 */
class ConversationController extends Controller
{
    public function __construct(private readonly ConversationContext $context) {}

    // ---------- 工作台 ----------

    public function studio(Request $request, int $session): JsonResponse
    {
        $s = $this->studioSession($request, $session);
        if ($s === null) {
            return $this->notFound();
        }

        return $this->ok($this->studioView($s));
    }

    public function studioCompress(Request $request, int $session): JsonResponse
    {
        $s = $this->studioSession($request, $session);
        if ($s === null) {
            return $this->notFound();
        }
        $r = $this->context->compress(ConversationContext::KIND_STUDIO, (int) $s->company_id, (int) $s->id, $this->userId($request),
            static fn (int $after): array => ConversationSource::studio($s, $after),
            static fn (): array => ConversationSource::studioGuard($s));

        return $this->ok($this->studioView($s), $r);
    }

    public function studioClear(Request $request, int $session): JsonResponse
    {
        $s = $this->studioSession($request, $session);
        if ($s === null) {
            return $this->notFound();
        }
        $this->context->clear(ConversationContext::KIND_STUDIO, (int) $s->company_id, (int) $s->id, ConversationSource::studioLastId($s));

        return $this->ok($this->studioView($s), ['status' => 'cleared', 'message' => '已经新开话题：之前的对话不再交给 AI，系统和需求清单不受影响。']);
    }

    // ---------- AI 问数 ----------

    public function insight(Request $request, int $session): JsonResponse
    {
        $s = $this->insightSession($request, $session);
        if ($s === null) {
            return $this->notFound();
        }

        return $this->ok($this->insightView($s));
    }

    public function insightCompress(Request $request, int $session): JsonResponse
    {
        $s = $this->insightSession($request, $session);
        if ($s === null) {
            return $this->notFound();
        }
        $r = $this->context->compress(ConversationContext::KIND_INSIGHT, (int) $s->company_id, (int) $s->id, $this->userId($request),
            static fn (int $after): array => ConversationSource::insight($s, $after));

        return $this->ok($this->insightView($s), $r);
    }

    public function insightClear(Request $request, int $session): JsonResponse
    {
        $s = $this->insightSession($request, $session);
        if ($s === null) {
            return $this->notFound();
        }
        $this->context->clear(ConversationContext::KIND_INSIGHT, (int) $s->company_id, (int) $s->id, ConversationSource::insightLastId($s));

        return $this->ok($this->insightView($s), ['status' => 'cleared', 'message' => '已经新开话题：之前的问答不再交给 AI。']);
    }

    // ---------- 内部 ----------

    private function studioView(AiGenSession $s): array
    {
        return $this->context->view(ConversationContext::KIND_STUDIO, (int) $s->company_id, (int) $s->id,
            static fn (int $after): array => ConversationSource::studio($s, $after),
            static fn (int $after): array => ConversationSource::studioAttachments($s, $after));
    }

    private function insightView(AiInsightSession $s): array
    {
        return $this->context->view(ConversationContext::KIND_INSIGHT, (int) $s->company_id, (int) $s->id,
            static fn (int $after): array => ConversationSource::insight($s, $after));
    }

    private function companyId(Request $request): int
    {
        return (int) $request->headers->get('X-Company-Id', 0);
    }

    private function userId(Request $request): ?int
    {
        $u = (int) $request->headers->get('X-User-Id', 0);

        return $u > 0 ? $u : null;
    }

    private function studioSession(Request $request, int $id): ?AiGenSession
    {
        $companyId = $this->companyId($request);

        return $companyId > 0 ? AiGenSession::query()->where('company_id', $companyId)->find($id) : null;
    }

    private function insightSession(Request $request, int $id): ?AiInsightSession
    {
        $companyId = $this->companyId($request);
        $userId = (int) $this->userId($request);
        if ($companyId <= 0 || $userId <= 0) {
            return null;
        }

        return AiInsightSession::query()->where('company_id', $companyId)->where('user_id', $userId)->find($id);
    }

    private function ok(array $view, ?array $result = null): JsonResponse
    {
        return response()->json(['data' => $view + ($result === null ? [] : ['result' => $result])]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['code' => 'NOT_FOUND', 'message' => '会话不存在。'], 404);
    }
}
