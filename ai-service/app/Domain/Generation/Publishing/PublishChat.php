<?php

namespace App\Domain\Generation\Publishing;

use App\Domain\Generation\Approver\ApproverFix;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\SessionService;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 对话里说到发布时，由程序照记录回答：不调模型、不扣点、不改任何东西，也不发布。
 *
 * 按钮不写死在消息里：消息只标 card = publish，点得了哪个按钮由前端按会话上最新的 publish_facts.actions 画。
 */
final class PublishChat
{
    public const CARD = 'publish';

    public function __construct(private readonly SessionService $sessions) {}

    /**
     * 这句话归不归这里管；归的话要回答哪一种。PlanGate（不扣点）、StudioSender、RunChatJob、ChatService 问的是同一个答案。
     */
    public static function asks(AiGenSession $session, string $text): ?string
    {
        return self::asksPublish($session, $text) ?? (self::answersApprover($session, $text) ? ApproverFix::CARD : null);
    }

    /** 有步骤没审批人、发布不了，这句话是在说让谁批 */
    private static function answersApprover(AiGenSession $session, string $text): bool
    {
        try {
            return $session->isStudio() && ! $session->isBlank() && app(ApproverFix::class)->understands($session, $text);
        } catch (Throwable $e) {
            Log::warning('ai.publish_chat.approver_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return false;
        }
    }

    private static function asksPublish(AiGenSession $session, string $text): ?string
    {
        try {
            if (! $session->isStudio() || $session->isBlank() || mb_strlen($text) > 80) {
                return null;
            }
            // 绝大多数话和发布无关：先用不查库的规则挡掉
            $ask = PublishIntent::match($text);
            $context = $ask === null ? PublishIntent::matchInContext($text) : null;
            $nod = $ask === null && $context === null && PublishIntent::nods($text);
            if ($ask === null && $context === null && ! $nod) {
                return null;
            }

            $facts = PublishFacts::of($session);
            if ($facts === null) {
                return null;
            }
            if ($ask !== null) {
                return PublishIntent::match($text, self::names($session));
            }

            $onCard = self::lastSayIsCard($session);
            if ($context !== null) {
                $running = in_array($facts['state'], [PublishFacts::PUBLISHING, PublishFacts::SYNCING], true);

                return $onCard || $running ? $context : null;
            }

            // 「可以」：发布卡摆着、按钮也在，而且没有别的事在等他点头
            return $onCard && array_intersect(array_column($facts['actions'], 'key'), ['publish', 'resume', 'sync']) !== []
                && ! self::proposalPending($session) ? PublishIntent::PUBLISH : null;
        } catch (Throwable $e) {
            Log::warning('ai.publish_chat.asks_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /** @return array<string, mixed>|null ChatService 那一套返回；不归这里管时 null */
    public function answer(AiGenSession $session, string $text, array $selection = [], ?int $userId = null): ?array
    {
        $ask = self::asks($session, $text);
        if ($ask === ApproverFix::CARD) {
            return $this->fixApprover($session, $text, $selection, $userId);
        }
        $facts = $ask === null ? null : PublishFacts::of($session);
        if ($ask === null || $facts === null) {
            return null;
        }

        $reply = PublishReply::answer($facts, $ask);
        if ($ask === PublishIntent::PUBLISH && self::proposalPending($session)) {
            $reply .= "\n上面还有一份方案等您拿主意：想把它一起带上，先执行方案再发布；不带的话，现在发布的是没改之前的样子。";
        }

        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
        $message = $this->sessions->recordMessage($session, $session->stage, 'system', $reply);
        self::mark($message, $facts['state']);
        Log::info('ai.publish_chat.answered', ['session_id' => $session->id, 'ask' => $ask, 'state' => $facts['state']]);

        return [
            'kind' => 'question',
            'status_hint' => 'publish_status',
            'intent' => ['kind' => 'publish_status', 'source' => 'rules', 'reason' => $ask],
            'reply' => $reply,
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function fixApprover(AiGenSession $session, string $text, array $selection, ?int $userId): array
    {
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
        $r = app(ApproverFix::class)->answer($session, $text, $userId);
        $session->refresh();
        $message = self::note($session, $r['reply'], ! $r['done']);
        $record = $r['done'] ? $session->latestBlueprint() : null;

        return [
            'kind' => $r['done'] ? 'edit' : 'question',
            'status_hint' => 'publish_status',
            'intent' => ['kind' => 'publish_status', 'source' => 'rules', 'reason' => ApproverFix::CARD],
            'reply' => (string) ($message?->content ?? $r['reply']),
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => $record?->id,
            'version' => $record?->version,
            'proposal' => null,
        ];
    }

    /** 补审批人的结果：接上现在能不能发布，按钮跟着出来。$asking = 还在等他说让谁批 */
    public static function note(AiGenSession $session, string $say, bool $asking = false): ?AiGenMessage
    {
        $facts = PublishFacts::forClient($session);
        $message = AiGenMessage::query()->create([
            'session_id' => $session->id, 'stage' => $session->stage->value, 'role' => 'system', 'kind' => 'say', 'is_conversation' => true,
            'content' => $asking || $facts === null ? $say : $say."\n".PublishReply::answer($facts, PublishIntent::STATUS),
        ]);
        $message->update(['payload_json' => $asking || $facts === null ? ['card' => ApproverFix::CARD] : ['card' => self::CARD, 'publish_state' => $facts['state']]]);

        return $message;
    }

    /** 发布 / 同步收尾后在对话里留一条结果：刷新、换人打开都看得到，接着问「怎么了」也接得上 */
    public static function announce(AiGenSession $session): void
    {
        try {
            $facts = PublishFacts::of($session->refresh());
            if ($facts === null) {
                return;
            }
            $message = AiGenMessage::query()->create([
                'session_id' => $session->id,
                'stage' => $session->stage->value,
                'role' => 'system',
                'kind' => 'say',
                'is_conversation' => true,
                'content' => PublishReply::answer($facts, PublishIntent::STATUS),
            ]);
            self::mark($message, $facts['state']);
        } catch (Throwable $e) {
            // 留言失败不能影响发布结果
            Log::warning('ai.publish_chat.announce_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /**
     * 模型写的回复里说错了发布状态、或说要替他发布：换成真话，存下的那条消息和方案说明一起改。
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public static function guard(AiGenSession $session, array $result): array
    {
        $reply = (string) ($result['reply'] ?? '');
        if (preg_match('/发布|上线|同步/u', $reply) !== 1 || ($result['intent']['kind'] ?? '') === 'publish_status') {
            return $result;
        }

        try {
            $fixed = PublishClaims::fix($reply, PublishFacts::of($session->refresh()));
            if (! $fixed['changed']) {
                return $result;
            }
            $result['reply'] = $fixed['text'];
            AiGenMessage::query()->where('session_id', $session->id)->where('role', 'system')
                ->orderByDesc('id')->limit(5)->get()
                ->first(static fn (AiGenMessage $m): bool => (string) $m->content === $reply)
                ?->update(['content' => $fixed['text']]);
            $proposal = $result['proposal'] ?? null;
            if ($proposal instanceof AiGenProposal && ($proposal->analysis_json['analysis'] ?? null) === $reply) {
                $proposal->update(['analysis_json' => ['analysis' => $fixed['text']] + $proposal->analysis_json]);
            }
            Log::info('ai.publish_chat.claim_fixed', ['session_id' => $session->id]);
        } catch (Throwable $e) {
            Log::warning('ai.publish_chat.guard_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        return $result;
    }

    private static function mark(AiGenMessage $message, string $state): void
    {
        $message->update(['payload_json' => ['card' => self::CARD, 'publish_state' => $state]]);
    }

    private static function lastSayIsCard(AiGenSession $session): bool
    {
        $last = AiGenMessage::query()->where('session_id', $session->id)->where('role', 'system')
            ->where('is_conversation', true)
            ->where(static fn ($q) => $q->whereNull('kind')->orWhere('kind', 'say'))
            ->orderByDesc('id')->first(['id', 'payload_json']);

        return (is_array($last?->payload_json) ? ($last->payload_json['card'] ?? '') : '') === self::CARD;
    }

    private static function proposalPending(AiGenSession $session): bool
    {
        return app(\App\Domain\Generation\Chat\ProposalService::class)->pending($session) !== null;
    }

    /** @return list<string> */
    private static function names(AiGenSession $session): array
    {
        $blueprint = Blueprint::fromArray($session->latestBlueprint()?->blueprint_json);
        $names = array_map(static fn (array $c): string => (string) ($c['name'] ?? ''), $blueprint->columns());
        foreach ($blueprint->formColumns() as $c) {
            foreach ($blueprint->fields((string) ($c['key'] ?? '')) as $f) {
                $names[] = (string) ($f['label'] ?? '');
            }
        }

        return array_values(array_filter($names));
    }
}
