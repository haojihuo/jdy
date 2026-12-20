<?php

namespace App\Domain\Context\Http;

use App\Acl\AclService;
use App\Domain\Attachments\AiSessionAttachment;
use App\Domain\Attachments\AnalyzeAttachmentJob;
use App\Domain\Attachments\AttachmentRejected;
use App\Domain\Attachments\AttachmentService;
use App\Domain\Context\AiContextSetting;
use App\Domain\Generation\Turn\TurnStream;
use App\Domain\Research\AiResearchNote;
use App\Domain\Research\ResearchService;
use App\Domain\Research\RunResearchJob;
use App\Http\Controllers\Controller;
use App\Models\AiGenSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * studio 的附件与调研笔记（契约 17 · A4、A5）。路由见 routes/ai_context.php，经网关 /api/v1/ai-generator/* 透传。
 *
 * 上传用 JSON（filename + content_base64）：网关透传 POST 时按 JSON 重发请求体（AiBridgeController::proxy），
 * multipart 文件会丢，所以这里不收 multipart。
 */
class ContextController extends Controller
{
    public function __construct(
        private readonly AttachmentService $attachments,
        private readonly ResearchService $research,
    ) {}

    /** GET sessions/{session}/context：附件卡片 + 调研笔记 + 能力与上限（前端轮询它看识别进度） */
    public function show(Request $request, int $session): JsonResponse
    {
        $s = $this->session($request, $session);
        if ($s === null) {
            return $this->notFound();
        }
        $companyId = (int) $s->company_id;

        return response()->json(['data' => [
            'attachments' => AiSessionAttachment::query()->where('company_id', $companyId)->where('session_id', $s->id)->orderBy('id')->get(AiSessionAttachment::CARD_COLUMNS)
                ->map(static fn (AiSessionAttachment $a): array => $a->toCard())->values(),
            'research' => AiResearchNote::query()->where('company_id', $companyId)->where('session_id', $s->id)->orderBy('id')->get()
                ->map(static fn (AiResearchNote $n): array => $n->toCard())->values(),
            'capabilities' => [
                'attachments' => $this->attachments->capabilities($companyId),
                'research' => $this->research->availability($companyId, (int) $s->id),
            ],
        ]]);
    }

    /**
     * POST sessions/{session}/attachments {filename, content_base64, origin?} → 201，识别在响应发出之后跑。
     * origin=paste：用户粘贴的长文字，当场存好（不识别、不调模型）。传上来的都是草稿，发送时才绑到消息上。
     */
    public function upload(Request $request, int $session): JsonResponse
    {
        $s = $this->session($request, $session);
        if ($s === null) {
            return $this->notFound();
        }
        $data = $request->validate([
            'filename' => ['required', 'string', 'max:200'],
            'content_base64' => ['required', 'string'],
            'origin' => ['sometimes', 'nullable', 'string', 'in:paste,file'],
        ]);
        $raw = (string) $data['content_base64'];
        if (str_starts_with($raw, 'data:') && str_contains($raw, ',')) {
            $raw = substr($raw, strpos($raw, ',') + 1);
        }
        $bytes = base64_decode($raw, true);
        if ($bytes === false) {
            return $this->error('ATTACHMENT_BAD_ENCODING', '文件内容不是合法的 base64。', 422);
        }
        try {
            if (($data['origin'] ?? null) === 'paste') {
                return response()->json(['data' => $this->attachments->storePaste($s, $this->userId($request), (string) $data['filename'], $bytes)->toCard()], 201);
            }
            $a = $this->attachments->store($s, $this->userId($request), (string) $data['filename'], $bytes);
        } catch (AttachmentRejected $e) {
            return $this->error($e->errorCode, $e->getMessage(), 422);
        }
        AnalyzeAttachmentJob::dispatch($a->id, (int) $a->company_id, $a->user_id)->afterResponse();

        return response()->json(['data' => $a->toCard()], 201);
    }

    /** GET sessions/{session}/attachments/{attachment}/text：只给粘贴的文字（「恢复到输入框」用），别的附件不给原文 */
    public function text(Request $request, int $session, int $attachment): JsonResponse
    {
        $a = $this->attachment($request, $session, $attachment);
        if ($a === null || $a->kind !== AiSessionAttachment::KIND_PASTE) {
            return $this->notFound();
        }

        return response()->json(['data' => ['id' => $a->id, 'filename' => $a->filename, 'text' => (string) $a->extract_text]]);
    }

    public function retry(Request $request, int $session, int $attachment): JsonResponse
    {
        $a = $this->attachment($request, $session, $attachment);
        if ($a === null) {
            return $this->notFound();
        }
        // 粘贴的文字没有识别这一步
        if ($a->kind === AiSessionAttachment::KIND_PASTE) {
            return response()->json(['data' => $a->toCard()]);
        }
        if ($a->status === AiSessionAttachment::STATUS_PROCESSING && $a->updated_at !== null && $a->updated_at->gt(now()->subMinutes(10))) {
            return $this->error('ATTACHMENT_BUSY', '这份附件正在识别中。', 409);
        }
        $a->forceFill(['status' => AiSessionAttachment::STATUS_PENDING, 'error' => null])->save();
        AnalyzeAttachmentJob::dispatch($a->id, (int) $a->company_id, $a->user_id ?? $this->userId($request))->afterResponse();

        return response()->json(['data' => $a->toCard()], 202);
    }

    public function destroy(Request $request, int $session, int $attachment): JsonResponse
    {
        $a = $this->attachment($request, $session, $attachment);
        if ($a === null) {
            return $this->notFound();
        }
        // 已经发出去、正在被这一回合读的，等回合结束再删
        if ($a->message_id !== null) {
            $s = $this->session($request, $session);
            if ($s !== null && TurnStream::isRunning($s) && ! TurnStream::isStale($s)) {
                return $this->error('TURN_RUNNING', 'AI 正在处理这条消息，等它完成后再删除附件。', 409);
            }
        }
        $this->attachments->delete($a);

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** POST sessions/{session}/research {query} → 202，搜索在响应发出之后跑 */
    public function research(Request $request, int $session): JsonResponse
    {
        $s = $this->session($request, $session);
        if ($s === null) {
            return $this->notFound();
        }
        $data = $request->validate(['query' => ['required', 'string', 'min:2', 'max:200']]);
        $avail = $this->research->availability((int) $s->company_id, (int) $s->id);
        if (! $avail['available']) {
            return $this->error('RESEARCH_UNAVAILABLE', (string) $avail['message'], 409, ['reason' => $avail['reason']]);
        }
        $note = $this->research->open($s, $this->userId($request), (string) $data['query'], 'manual');
        if ($note->status !== \App\Domain\Research\AiResearchNote::STATUS_PENDING) {
            // 并发请求里超出上限的那些（open() 里原子判定）：不搜、不扣点
            return $this->error('RESEARCH_UNAVAILABLE', (string) $note->error, 409, ['reason' => 'session_limit']);
        }
        RunResearchJob::dispatch($note->id, (int) $note->company_id, $note->user_id)->afterResponse();

        return response()->json(['data' => $note->toCard()], 202);
    }

    /** GET context/settings：企业的联网 / 附件开关 */
    public function settings(Request $request): JsonResponse
    {
        return response()->json(['data' => AiContextSetting::forCompany($this->companyId($request))]);
    }

    /** PUT context/settings：只有 AI 管理员（企业超管天然是）能改 */
    public function saveSettings(Request $request): JsonResponse
    {
        if ((bool) config('atomic.acl_enabled', true) && ! AclService::allows((string) $request->attributes->get('ai_role', AclService::ROLE_NONE), 'acl')) {
            return $this->error('AI_FORBIDDEN', '只有 AI 管理员可以修改联网与附件开关。', 403);
        }
        $data = $request->validate([
            'web_search_enabled' => ['sometimes', 'boolean'],
            'attachments_enabled' => ['sometimes', 'boolean'],
        ]);
        $companyId = $this->companyId($request);
        $current = AiContextSetting::forCompany($companyId);
        AiContextSetting::query()->updateOrCreate(['company_id' => $companyId], [
            'web_search_enabled' => (bool) ($data['web_search_enabled'] ?? $current['web_search_enabled']),
            'attachments_enabled' => (bool) ($data['attachments_enabled'] ?? $current['attachments_enabled']),
            'updated_by' => $this->userId($request),
        ]);

        return response()->json(['data' => AiContextSetting::forCompany($companyId)]);
    }

    // ---------- 内部 ----------

    private function companyId(Request $request): int
    {
        return (int) $request->headers->get('X-Company-Id', 0);
    }

    private function userId(Request $request): ?int
    {
        $u = (int) $request->headers->get('X-User-Id', 0);

        return $u > 0 ? $u : null;
    }

    private function session(Request $request, int $id): ?AiGenSession
    {
        $companyId = $this->companyId($request);
        if ($companyId <= 0) {
            return null;
        }

        return AiGenSession::query()->where('company_id', $companyId)->find($id);
    }

    private function attachment(Request $request, int $session, int $id): ?AiSessionAttachment
    {
        $s = $this->session($request, $session);
        if ($s === null) {
            return null;
        }

        return AiSessionAttachment::query()->where('company_id', $s->company_id)->where('session_id', $s->id)->find($id);
    }

    private function notFound(): JsonResponse
    {
        return $this->error('NOT_FOUND', '会话或附件不存在。', 404);
    }

    private function error(string $code, string $message, int $status, array $extra = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message] + $extra, $status);
    }
}
