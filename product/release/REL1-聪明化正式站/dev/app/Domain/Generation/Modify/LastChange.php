<?php

namespace App\Domain\Generation\Modify;

use App\Models\AiGenMessage;
use App\Models\AiGenSession;

/**
 * 「改错了 / 不是这样 / 怎么变成…了」：先认是上一步改的，再给撤回。
 *
 * 实测里用户两次指出问题（「督导开单怎么就要传整改后照片」「怎么成了部门领导批」），AI 都当成新的「配置问题」
 * 重新出方案，没说是自己上一步改的，也没提能撤回。这里认出这类话，并找到最近那次真正改了系统的消息，
 * 拼一句开头：上一步改了什么、怎么撤回。
 */
final class LastChange
{
    public const PAYLOAD_KEY = 'changes';

    private const COMPLAINT = '/(改错|改坏|弄错|弄坏|不对|不是这样|不是我要的|跟我想的不一样|和我想的不一样|怎么(又|还|就|成了|变成|没了)|变成了|怎么没了|全没了|给我改回|改回去|恢复)/u';

    public static function isComplaint(string $text): bool
    {
        return preg_match(self::COMPLAINT, $text) === 1;
    }

    /** 最近那次改了系统的消息，以及中间隔了几句用户的话 */
    public static function latest(AiGenSession $session): ?AiGenMessage
    {
        $messages = AiGenMessage::query()
            ->where('session_id', $session->id)
            // 进度行和思考过程不占「最近几条」的名额
            ->where(static fn ($q) => $q->whereNull('kind')->orWhereNotIn('kind', ['status', 'thinking']))
            ->orderByDesc('id')
            ->limit(12)
            ->get(['id', 'role', 'blueprint_id', 'payload_json', 'content']);

        $userTurns = 0;

        foreach ($messages as $message) {
            if ($message->role === 'user') {
                $userTurns++;

                // 当前这句话自己已经记下了，再往前隔了三句以上就不算「刚才」
                if ($userTurns > 3) {
                    return null;
                }

                continue;
            }

            if ($message->blueprint_id !== null && is_array($message->payload_json) && is_array($message->payload_json[self::PAYLOAD_KEY] ?? null)) {
                // 已经撤回过的那一步不再算「刚才的改动」：不会被认账第二次，也不会被重复撤回
                return ($message->payload_json['undone'] ?? false) ? null : $message;
            }
        }

        return null;
    }

    /** 明说撤回撤错了、要重做：「撤错了」「刚才那个撤回是撤错了」「不该撤」 */
    private const REDO_EXPLICIT = '/(撤错|撤回(是|得|的)?(撤)?错|不该撤|不应该撤|白撤|撤多了|重做一?遍?(刚才|那个)?的?改动|redo)/iu';

    /** 「恢复回去」「刚才那个还原」：刚撤回过、又没有可撤的改动时，说的就是把撤回再恢复 */
    private const RESTORE = '/(恢复|还原|改回来|弄回来|变回来|再改回去|回来)/u';

    /**
     * 复测 D4 · N6：「哎不对 刚才那个撤回是撤错了，拆开是对的，恢复回去」以前回「最近没有可以撤回的改动」。
     * 刚撤回过一次、这句话是要把它恢复：明说「撤错了」的直接算；只说「恢复回去 / 还原」的，要眼下没有可撤的改动才算
     * （有刚做的改动时，「还原」还是撤回它）。
     */
    public static function wantsRedo(AiGenSession $session, string $text): bool
    {
        $text = trim($text);

        if ($text === '' || mb_strlen($text) > 40 || self::latestUndone($session) === null) {
            return false;
        }

        if (preg_match(self::REDO_EXPLICIT, $text) === 1) {
            return true;
        }

        return preg_match(self::RESTORE, $text) === 1 && self::latest($session) === null;
    }

    /** 最近一次被撤回的改动消息（撤回之后又改过别的、或者隔了三句以上，就不算） */
    public static function latestUndone(AiGenSession $session): ?AiGenMessage
    {
        $messages = AiGenMessage::query()
            ->where('session_id', $session->id)
            ->where(static fn ($q) => $q->whereNull('kind')->orWhereNotIn('kind', ['status', 'thinking']))
            ->orderByDesc('id')
            ->limit(30)
            ->get(['id', 'role', 'blueprint_id', 'payload_json', 'content']);

        $userTurns = 0;

        foreach ($messages as $message) {
            if ($message->role === 'user') {
                // 来回说「撤回」「恢复」不算隔开了：那几句本身就是在撤这一处
                if (! \App\Domain\Generation\Chat\IntentRouter::wantsUndo((string) $message->content) && ++$userTurns > 3) {
                    return null;
                }

                continue;
            }

            if ($message->blueprint_id !== null && is_array($message->payload_json) && is_array($message->payload_json[self::PAYLOAD_KEY] ?? null)) {
                return ($message->payload_json['undone'] ?? false) ? $message : null;
            }
        }

        return null;
    }

    /** 用户在抱怨刚才的改动时，回复开头那一句；不是抱怨或者找不到改动就返回空 */
    public static function acknowledge(AiGenSession $session, string $text): string
    {
        if (! self::isComplaint($text)) {
            return '';
        }

        $message = self::latest($session);

        if ($message === null) {
            return '';
        }

        $changes = array_slice(array_values(array_filter($message->payload_json[self::PAYLOAD_KEY], 'is_string')), 0, 3);

        if ($changes === []) {
            return '';
        }

        return '这是我上一步改的：'.implode('；', $changes).'。要回到改之前，点那条消息下面的「撤回这次改动」就行；也可以直接告诉我该怎么改。';
    }
}
