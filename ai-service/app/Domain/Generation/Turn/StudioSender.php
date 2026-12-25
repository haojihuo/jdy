<?php

namespace App\Domain\Generation\Turn;

use App\Domain\Generation\Publishing\PublishChat;
use App\Domain\Attachments\AiSessionAttachment;
use App\Domain\Attachments\AttachmentScope;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Plan\EditMode;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ClarifyService;
use App\Infrastructure\Llm\ModelScope;
use App\Jobs\RunChatJob;
use App\Jobs\RunClarifyJob;
use App\Jobs\RunOutlineJob;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 工作台里「发送」这一下（契约 30 · 2.2）。前端只有这一个入口，这里决定开哪种回合：
 *
 *  - 会话还空白 → 这句话就是需求：写 intent_text，开「理解需求」；
 *  - 问题卡还摆着（或上次没理解成）→ 当补充说明重新理解；说「按推荐来」「按你说的来」「直接弄吧」（可以带几句要求）、
 *    或打字答全了卡上的题，就采用推荐答案（打了字的按他答的）、接着规划目录（ClarifyReply）；
 *  - 目录上次没规划出来 → 重新规划；
 *  - 已经有目录 → 对话（直接改 / 出方案 / 回答）。
 *
 * 「查重 → 看有没有回合在跑 → 落消息 → 绑附件 → 开回合」在会话行锁的同一个事务里，两个页签同时发也只会成一个；
 * 任务在提交之后再派。
 */
class StudioSender
{
    public const FIRST_WITH_ATTACHMENTS_ONLY = '按附件搭建系统';

    public const ATTACHMENTS_ONLY = '请看我发的附件';

    /** intent_text 是 TEXT 列（64 KB），2 万个汉字是 60 KB */
    private const INTENT_MAX_CHARS = 20000;

    private const ADOPT = '/^(?:都|就|全部|那就|先)*(?:按|用|采用|照|选)(?:你|您|系统|专家)?(?:的)?(?:推荐|建议|默认)(?:的)?(?:来|答案|选|选项|做|走)?(?:吧|就行|就好|就可以|即可)?$'
        .'|^(?:都行|都可以|都好|随便|随意|你定|你看着办|你看着来|你决定|听你的|没意见|直接生成|直接开始|开始生成|跳过)(?:吧|就行)?$/u';

    private const RETRY = '/^(?:请)?(?:再|重新|继续)?(?:试试|试一次|试一下|重试|再来一次|重来|继续|生成|规划|来一遍)(?:一下|一次|吧|目录)*$/u';

    public function __construct(private readonly BlueprintRepository $blueprints) {}

    /**
     * @param  array<string, mixed>  $selection
     * @param  list<int>  $attachmentIds
     * @param  array{model?: string, deep_think?: bool}  $prefs  这次带了的才更新
     * @return array{message: ?AiGenMessage, started: bool, replayed: bool, turn_id: ?string}
     *
     * @throws HttpResponseException 409 TURN_RUNNING / 422 附件不可用
     */
    public function send(
        AiGenSession $session,
        ?int $userId,
        string $text,
        array $selection = [],
        array $attachmentIds = [],
        array $prefs = [],
        ?string $clientId = null,
    ): array {
        $sent = DB::transaction(fn (): array => $this->open($session->id, $text, $selection, $attachmentIds, $prefs, $clientId));
        $session->refresh();

        if (! $sent['started']) {
            return array_diff_key($sent, ['plan' => 1, 'before' => 1]);
        }

        try {
            $this->dispatch($session, $userId, $sent['plan'], $sent['message']->content, $selection);
        } catch (Throwable $e) {
            Log::error('ai.studio.dispatch_failed', ['session_id' => $session->id, 'error' => $e->getMessage()]);
            $this->undo($session, $sent);

            throw $e;
        }

        return array_diff_key($sent, ['plan' => 1, 'before' => 1]);
    }

    /** 这个编号的消息是不是已经收过（PlanGate 据此不重复限流、不重复预占） */
    public static function received(int $companyId, int $sessionId, string $clientId): bool
    {
        return $clientId !== '' && AiGenMessage::query()
            ->where('session_id', $sessionId)
            ->where('client_id', $clientId)
            ->whereExists(static fn ($q) => $q->selectRaw('1')->from('ai_gen_sessions')
                ->whereColumn('ai_gen_sessions.id', 'ai_gen_messages.session_id')
                ->where('ai_gen_sessions.company_id', $companyId))
            ->exists();
    }

    // ---------- 事务里 ----------

    /** @return array<string, mixed> */
    private function open(int $sessionId, string $text, array $selection, array $attachmentIds, array $prefs, ?string $clientId): array
    {
        $session = AiGenSession::query()->whereKey($sessionId)->lockForUpdate()->firstOrFail();

        if ($clientId !== null) {
            $existing = AiGenMessage::query()->where('session_id', $session->id)->where('client_id', $clientId)->first();

            if ($existing !== null) {
                return ['message' => $existing, 'started' => false, 'replayed' => true, 'turn_id' => $existing->turn_id];
            }
        }

        TurnStream::healStale($session);
        $session->refresh();

        if (TurnStream::isRunning($session)) {
            // 老前端不带编号：维持原来的 202 started=false，让它去订阅正在跑的回合
            if ($clientId === null && $attachmentIds === []) {
                return ['message' => null, 'started' => false, 'replayed' => false, 'turn_id' => null];
            }

            self::refuse('TURN_RUNNING', 'AI 还在处理上一条消息，等它完成后再发。', 409);
        }

        $this->lockAttachments($session, $attachmentIds);

        $blank = $session->isBlank();

        if ($text === '') {
            $text = $blank ? self::FIRST_WITH_ATTACHMENTS_ONLY : self::ATTACHMENTS_ONLY;
        }

        $plan = $this->plan($session, $text, $blank, $attachmentIds !== []);
        $changes = $plan['changes'];

        if ($prefs !== []) {
            $old = is_array($session->prefs_json) ? $session->prefs_json : [];
            $changes['prefs_json'] = [
                'model' => (string) ($prefs['model'] ?? $old['model'] ?? ModelScope::AUTO),
                'deep_think' => (bool) ($prefs['deep_think'] ?? $old['deep_think'] ?? false),
            ];
        }

        $before = $session->only(array_keys($changes));

        if ($changes !== []) {
            $session->update($changes);
        }

        $turn = TurnStream::begin($session, $plan['kind'], ['label' => $plan['label']]);
        $message = AiGenMessage::query()->create([
            'session_id' => $session->id,
            'client_id' => $clientId,
            'turn_id' => $turn->id,
            'stage' => $session->stage->value,
            'role' => 'user',
            'is_conversation' => true,
            'content' => $text,
            'selection_json' => $selection === [] ? null : $selection,
        ]);

        if ($attachmentIds !== []) {
            AiSessionAttachment::query()
                ->where('company_id', $session->company_id)
                ->where('session_id', $session->id)
                ->whereIn('id', $attachmentIds)
                ->whereNull('message_id')
                ->update(['message_id' => $message->id]);
        }

        // 附件按消息生效（AttachmentScope）：这条消息带的、或话里点名的才给 AI；上一件事办完了就收掉
        $scope = AttachmentScope::onMessage($session, $message, $text, $attachmentIds, $blank);
        $before['attach_scope_json'] = $session->attach_scope_json;

        // 业务服务复用这条消息、任务等这条消息的附件，都靠回合上记着的 id
        $json = $session->turn_json;
        $json['meta'] = ($json['meta'] ?? []) + ['user_message_id' => $message->id] + $plan['meta']
            + ($scope['ask'] !== null ? [AttachmentScope::ASK_META => $scope['ask']] : [])
            // 计划模式（契约 43 · 2.1）：这一回合在哪种模式下出的回复；SessionService::recordMessage 据此给 AI 消息打标
            + (($mode = EditMode::tag($session)) !== null ? ['edit_mode' => $mode] : []);
        $session->forceFill(['turn_json' => $json, 'attach_scope_json' => $scope['scope']])->save();

        return ['message' => $message, 'started' => true, 'replayed' => false, 'turn_id' => $turn->id, 'plan' => $plan, 'before' => $before];
    }

    /** 附件必须是本企业、本会话、还没随别的消息发出去的；不说明具体哪条不满足，免得被拿来试别人的附件编号 */
    private function lockAttachments(AiGenSession $session, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $found = AiSessionAttachment::query()
            ->where('company_id', $session->company_id)
            ->where('session_id', $session->id)
            ->whereIn('id', $ids)
            ->whereNull('message_id')
            ->lockForUpdate()
            ->pluck('id');

        if ($found->count() !== count($ids)) {
            self::refuse('ATTACHMENT_NOT_AVAILABLE', '有附件已经发送过或已被删除，请移除后重新上传再发。', 422);
        }
    }

    /**
     * @return array{kind: string, label: string, job: string, meta: array<string, mixed>, changes: array<string, mixed>}
     */
    private function plan(AiGenSession $session, string $text, bool $blank, bool $hasAttachments): array
    {
        $step = static fn (string $kind, string $label, string $job, array $changes = [], array $meta = []): array => compact('kind', 'label', 'job', 'changes', 'meta');

        if ($blank) {
            return $step('clarify', '理解需求', 'clarify', ['intent_text' => $text]
                + ($session->name_locked ? [] : ['title' => mb_substr(preg_replace('/\s+/u', ' ', $text) ?? $text, 0, 60)]), ['first' => true]);
        }

        // E3：需求 / 目录阶段说「发布吧」「怎么发不了」是在问发布，不是补充需求，别并进需求里再跑一遍
        if (! $hasAttachments && PublishChat::asks($session, $text) !== null) {
            return $step('chat', '正在查看发布状态', 'chat');
        }

        // 会话被生成流程之外的动作占着（导入等）时 stage 早过了目录，下面两段只管目录之前
        if (in_array($session->stage, [Stage::Intent, Stage::Clarify], true)) {
            $short = trim(preg_replace('/[\s\p{P}]+/u', '', $text) ?? $text);
            $hasCard = $this->blueprints->latestRecord($session, Stage::Clarify) !== null;

            if ($hasCard && ! $hasAttachments && preg_match(self::ADOPT, $short) === 1) {
                return $step('review', '复核需求', 'review', [], ['adopt' => true]);
            }

            // 卡片摆着时打字说「按你说的来」「直接弄吧」「就这样」「你定」，或者话里点头加几句要求
            // （「别的都按你说的来，返修…别另开」）：按卡片的推荐往下走，要求并进需求、由范围约束兜住；
            // 打的字正好答了卡上的题，按他答的选。不再当补充重出一张卡（狠测 P5，每次 2 次调用）
            if ($hasCard && ! $hasAttachments && $session->stage === Stage::Clarify) {
                $card = $this->blueprints->latest($session);
                $reply = ClarifyReply::read($text, $card->questions(), $card->answers());
                $answersAll = $card->questions() !== [] && array_diff(
                    array_map(static fn (array $q): string => (string) ($q['key'] ?? ''), $card->questions()),
                    array_keys($reply['answers']),
                    array_keys(array_filter($card->answers(), static fn ($v): bool => $v !== [] && $v !== null && $v !== '')),
                ) === [];

                if ($reply['adopt'] || ($reply['answers'] !== [] && $answersAll)) {
                    $changes = $reply['rest'] !== '' ? $this->appendIntent($session, $text, $short) : [];

                    return $step('review', '复核需求', 'review', $changes, ['adopt' => true, 'typed_answers' => $reply['answers']]);
                }
            }

            $changes = $this->appendIntent($session, $text, $short);

            // 专家追问有轮数上限：到了就不再出新问题，把补充记进需求、按推荐答案往下走
            if ($hasCard && $session->hasExpert() && (int) $session->clarify_round >= ClarifyService::MAX_CLARIFY_ROUNDS) {
                return $step('review', '复核需求', 'review', $changes, ['adopt' => true]);
            }

            return $step('clarify', '理解需求', 'clarify', $changes, ['supplement' => $changes !== []]);
        }

        if ($session->stage === Stage::Outline && $this->blueprints->latest($session)->columns() === []) {
            $short = trim(preg_replace('/[\s\p{P}]+/u', '', $text) ?? $text);

            return $step('outline', '规划目录', 'outline', $this->appendIntent($session, $text, $short));
        }

        return $step('chat', '正在理解您的要求', 'chat');
    }

    /**
     * 目录出来之前补充的话要并进需求里：规划目录、生成字段读的都是 intent_text，只喂给这一次澄清的话后面就忘了。
     *
     * @return array<string, mixed>
     */
    private function appendIntent(AiGenSession $session, string $text, string $short): array
    {
        $intent = (string) $session->intent_text;

        if ($text === self::ATTACHMENTS_ONLY || preg_match(self::RETRY, $short) === 1 || str_contains($intent, $text)) {
            return [];
        }

        $room = self::INTENT_MAX_CHARS - mb_strlen($intent) - 10;

        return $room <= 0 ? [] : ['intent_text' => $intent."\n\n补充说明：".mb_substr($text, 0, $room)];
    }

    // ---------- 提交之后 ----------

    private function dispatch(AiGenSession $session, ?int $userId, array $plan, string $text, array $selection): void
    {
        match ($plan['job']) {
            'clarify' => RunClarifyJob::dispatch($session->id, $userId, RunClarifyJob::ACTION_GENERATE, ($plan['meta']['supplement'] ?? false) ? $text : null),
            'review' => RunClarifyJob::dispatch($session->id, $userId, RunClarifyJob::ACTION_REVIEW),
            'outline' => RunOutlineJob::dispatch($session->id, $userId),
            default => RunChatJob::dispatch($session->id, $userId, RunChatJob::ACTION_CHAT, $text, $selection),
        };
    }

    /** 任务没派出去（队列写不进）：收掉回合、放开附件、撤掉这条消息，让用户用同一个编号能重发 */
    private function undo(AiGenSession $session, array $sent): void
    {
        try {
            $session->refresh();
            TurnStream::resume($session)?->fail('没能开始处理，请重新发送');
            AiSessionAttachment::query()->where('session_id', $session->id)->where('message_id', $sent['message']->id)->update(['message_id' => null]);
            $sent['message']->delete();

            if ($sent['before'] !== []) {
                $session->update($sent['before']);
            }
        } catch (Throwable $e) {
            Log::error('ai.studio.undo_failed', ['session_id' => $session->id, 'error' => $e->getMessage()]);
        }
    }

    private static function refuse(string $code, string $message, int $status): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message], $status));
    }
}
