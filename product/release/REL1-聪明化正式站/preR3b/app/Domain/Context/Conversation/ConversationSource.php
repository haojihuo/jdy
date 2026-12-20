<?php

namespace App\Domain\Context\Conversation;

use App\Domain\Attachments\AiSessionAttachment;
use App\Domain\Attachments\AttachmentScope;
use App\Domain\Guide\Models\GuideSession;
use App\Domain\Guide\Models\GuideTurn;
use App\Insight\Agent\AnswerBlocks;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use App\Models\AiInsightSession;
use App\Models\AiInsightTurn;

/**
 * 三种对话的「原话」从哪里取（R3）。每一种都只取本会话的，查询都带会话 id（会话本身已按企业 / 本人查到）。
 *
 *  - studio：ai_gen_messages 里 is_conversation 的消息，去掉状态行和思考过程（同 ModifyService 原来的 historyText）；
 *    查出来的业务数据只属于提问的人，换成「（已列出查询结果）」，不进记忆、不发给模型。
 *  - insight：做完的轮次，messages 原样（user + assistant，assistant 已压成短答）。
 *  - guide：做完的轮次，question / support / verdict / answer（同 GuideService 原来的 history）。
 */
final class ConversationSource
{
    /** 一次最多看这么多条；更早的先整理进要点，下一次再接着整理 */
    public const MAX_UNITS = 200;

    /** 状态行（「正在分析您的修改意见」）和思考过程只是给人看的进度，不是对话 */
    private const NOT_HISTORY = ['status', 'thinking'];

    /** @return list<ConversationUnit> */
    public static function studio(AiGenSession $session, int $after): array
    {
        $messages = AiGenMessage::query()
            ->where('session_id', $session->id)
            ->where('is_conversation', true)
            ->where(static fn ($q) => $q->whereNull('kind')->orWhereNotIn('kind', self::NOT_HISTORY))
            ->where('id', '>', $after)
            ->orderByDesc('id')
            ->limit(self::MAX_UNITS)
            ->get()
            ->reverse();

        $units = [];
        foreach ($messages as $m) {
            $text = $m->privateTo() !== null ? '（已列出查询结果）' : trim((string) $m->content);
            if ($text === '') {
                continue;
            }
            $units[] = new ConversationUnit((int) $m->id, [['role' => $m->role === 'user' ? 'user' : 'ai', 'text' => $text]]);
        }

        return $units;
    }

    public static function studioLastId(AiGenSession $session): int
    {
        return (int) (AiGenMessage::query()->where('session_id', $session->id)->max('id') ?? 0);
    }

    /** @return list<ConversationUnit> */
    public static function insight(AiInsightSession $session, int $after): array
    {
        $turns = AiInsightTurn::query()
            ->where('session_id', $session->id)
            ->where('company_id', $session->company_id)
            ->where('status', AiInsightTurn::STATUS_DONE)
            ->where('id', '>', $after)
            ->orderByDesc('id')
            ->limit(self::MAX_UNITS)
            ->get()
            ->reverse();

        $units = [];
        foreach ($turns as $t) {
            $raw = array_values(array_filter((array) ($t->messages ?? []), 'is_array'));
            $lines = [];
            foreach ($raw as $m) {
                if (in_array($m['role'] ?? '', ['user', 'assistant'], true) && trim((string) ($m['content'] ?? '')) !== '') {
                    $lines[] = ['role' => $m['role'] === 'user' ? 'user' : 'ai', 'text' => trim((string) $m['content'])];
                }
            }
            if ($lines === []) {
                $lines = [['role' => 'user', 'text' => (string) $t->question], ['role' => 'ai', 'text' => AnswerBlocks::compactForHistory((string) ($t->answer_md ?? ''))]];
            }
            $units[] = new ConversationUnit((int) $t->id, $lines, $raw);
        }

        return $units;
    }

    public static function insightLastId(AiInsightSession $session): int
    {
        return (int) (AiInsightTurn::query()->where('session_id', $session->id)->max('id') ?? 0);
    }

    /** @return list<ConversationUnit> */
    public static function guide(GuideSession $session, int $after): array
    {
        $turns = GuideTurn::query()
            ->where('session_id', $session->id)
            ->where('status', 'done')
            ->where('id', '>', $after)
            ->orderByDesc('id')
            ->limit(self::MAX_UNITS)
            ->get()
            ->reverse();

        $units = [];
        foreach ($turns as $t) {
            $raw = ['question' => $t->question, 'support' => $t->support, 'verdict' => $t->verdict, 'answer' => $t->answer_md];
            $answer = trim((string) ($t->answer_md ?? ''));
            if ($answer === '') {
                $answer = trim((string) (((array) ($t->verdict ?? []))['summary'] ?? ''));
            }
            $units[] = new ConversationUnit((int) $t->id, [['role' => 'user', 'text' => (string) $t->question], ['role' => 'ai', 'text' => $answer]], $raw);
        }

        return $units;
    }

    public static function guideLastId(GuideSession $session): int
    {
        return (int) (GuideTurn::query()->where('session_id', $session->id)->max('id') ?? 0);
    }

    /**
     * 这次对话（清空以后）发过的附件，以及此刻 AI 能不能读它（附件按消息生效，见 AttachmentScope，不在这里改规则）。
     *
     * @return list<array{id: int, filename: string, in_use: bool}>
     */
    public static function studioAttachments(AiGenSession $session, int $after): array
    {
        $ids = AttachmentScope::ids($session);

        return AiSessionAttachment::query()
            ->where('company_id', $session->company_id)
            ->where('session_id', $session->id)
            ->whereNotNull('message_id')
            ->where('message_id', '>', $after)
            ->orderBy('id')
            ->limit(50)
            ->get(['id', 'filename', 'status'])
            ->map(static fn (AiSessionAttachment $a): array => [
                'id' => (int) $a->id,
                'filename' => (string) $a->filename,
                'in_use' => $a->status === AiSessionAttachment::STATUS_DONE && ($ids === null || in_array((int) $a->id, $ids, true)),
            ])->values()->all();
    }
}
