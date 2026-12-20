<?php

namespace App\Domain\Expert;

use App\Domain\Requirements\AttachmentTables;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 调 AG1 的会话上下文（契约 17 · §2：App\Domain\Context\SessionContext）。
 *
 *   attachmentsDigest(sessionId): array   附件摘要（识别出的表单字段、表格列、流程步骤、页面草图要素）
 *   researchNotes(sessionId): array       联网调研笔记（带来源链接）
 *   research(sessionId, query): array     现在就搜一次，回新的笔记
 *
 * AG1 还没交付、或者容器里没有这个类时一律回空：通用模式照样能跑，只是少了附件和调研这两块参考。
 * 测试里用 app()->instance(SessionContextBridge::CONTEXT, $fake) 换成假实现。
 */
final class SessionContextBridge
{
    private const MEMORY = 'App\\Domain\\Memory\\MemoryPrompt';

    /**
     * 把「记住的偏好」（B3 的 MemoryPrompt）接在任务前面。没有记忆、或者还没有这个功能时原样返回。
     *
     * 只给工作台会话：老向导的提示词不许变。长度上限由 MemoryPrompt 自己管，这里不截 —— 截断会丢掉收尾的标签。
     */
    public static function withMemory(AiGenSession $session, string $user): string
    {
        if (! $session->isStudio() || ! class_exists(self::MEMORY) || ! method_exists(self::MEMORY, 'block')) {
            return $user;
        }

        try {
            $memory = trim((string) call_user_func([self::MEMORY, 'block'], $session));
        } catch (Throwable $e) {
            Log::warning('ai.memory.block_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return $user;
        }

        return $memory === '' ? $user : $memory."\n\n".$user;
    }

    public const CONTEXT = 'App\\Domain\\Context\\SessionContext';

    /** @return array<int, mixed> */
    public function attachmentsDigest(int $sessionId): array
    {
        return $this->call('attachmentsDigest', [$sessionId]);
    }

    /** @return array<int, mixed> */
    public function researchNotes(int $sessionId): array
    {
        return $this->call('researchNotes', [$sessionId]);
    }

    /** @return array<int, mixed> */
    public function research(int $sessionId, string $query): array
    {
        return $this->call('research', [$sessionId, $query]);
    }

    /**
     * 让 AI 判断要不要联网补行业知识，要就搜（AG1：联网不可用时不调模型、不花钱，searched=false + message）。
     *
     * @return array<string, mixed>  {searched, reason, message, queries, notes}；出错回 []
     */
    public function autoResearch(int $sessionId, string $requirement): array
    {
        if (! $this->available()) {
            return [];
        }
        try {
            $out = app(self::CONTEXT)->autoResearch($sessionId, $requirement);

            return is_array($out) ? $out : [];
        } catch (Throwable $e) {
            Log::warning('ai.session_context.failed', ['method' => 'autoResearch', 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return [];
        }
    }

    /**
     * 需要时自动联网（B2 的 SessionContext::researchIfNeeded）：同一阶段同一段话只判断一次，搜不了就安静跳过。
     */
    public function researchIfNeeded(AiGenSession $session, string $text, string $stage): void
    {
        if (! $this->available()) {
            return;
        }
        try {
            $context = app(self::CONTEXT);

            if (method_exists($context, 'researchIfNeeded')) {
                $context->researchIfNeeded($session, $text, $stage);
            }
        } catch (Throwable $e) {
            Log::warning('ai.session_context.failed', ['method' => 'researchIfNeeded', 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    /**
     * 附件里的表格与单据（B2 的 AttachmentTables）：工作表、列名、类型、样例。读不到回空。
     *
     * @return array<int, array<string, mixed>>
     */
    public function attachmentTables(AiGenSession $session): array
    {
        try {
            return app(AttachmentTables::class)->forSession($session);
        } catch (Throwable $e) {
            Log::warning('ai.session_context.failed', ['method' => 'attachmentTables', 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return [];
        }
    }

    public function available(): bool
    {
        return app()->bound(self::CONTEXT) || class_exists(self::CONTEXT);
    }

    /** @return array<int, mixed> */
    private function call(string $method, array $args): array
    {
        if (! $this->available()) {
            return [];
        }
        try {
            $context = app(self::CONTEXT);
            $out = method_exists($context, $method) ? $context->{$method}(...$args) : [];

            return is_array($out) ? array_values($out) : [];
        } catch (Throwable $e) {
            Log::warning('ai.session_context.failed', ['method' => $method, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return [];
        }
    }
}
