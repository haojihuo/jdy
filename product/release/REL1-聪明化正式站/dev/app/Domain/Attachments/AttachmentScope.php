<?php

namespace App\Domain\Attachments;

use App\Domain\Generation\SessionPhase;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 附件按消息生效（2026-12-17 用户改契约，见 product/30 第 1 节第 4 条、product/17 A5）。
 *
 * 用户原话：「我只发了你本地对话的附件，结果其他对话，仍然可以读取」「不是，我说的是对话是每一条消息」。
 *
 * 规则：附件只给「发它的那条消息」以及「这条消息开启的那件事」用；事情办完，后面的新消息默认不再带它。
 *
 * 边界记在 ai_gen_sessions.attach_scope_json（每发一条消息由 StudioSender 在会话行锁里重算一次）：
 *   {ids: [附件 id], mode: generation|turn|none, message_id: 开启这件事的那条消息, via: message|reference|carry, at}
 *   via=carry 只出现在上线前就在生成中的老会话（没有「开启它的那条消息」）。
 *
 *  - mode=generation：系统还没生成完（相位不是 ready / published / archived）时带附件发的消息，开启的是一次生成。
 *    之后的反问、回答、补充说明、规划目录、生成字段……都还在这件事里，附件一直可用；生成结束后的第一条新消息把它收掉。
 *  - mode=turn：系统生成好以后带附件发的消息，开启的是一次修改（一个回合）。这一回合、以及它出的方案还没定下来之前
 *    （点选答案、补充意见），附件可用；方案定了 / 没有方案时，下一条新消息把它收掉。
 *  - 后面的消息明确提到才读：说出了文件名（含「再次引用」放进输入框的「参考附件「xx」」），或者说「刚才那个文件 /
 *    上面的附件 / 按那份表」。只读指的那一个；指不清（最近那条消息带了好几份）就在对话里问一句「是指哪个文件」。
 *    这样读到的附件只在这一条消息（这一个回合）里有效。
 *  - 不是工作台的老会话、以及上线前就有、从没算过边界（attach_scope_json 为 null）的会话：还在生成中的照旧用全部
 *    已发送附件（不打断正在进行的生成），已经生成完的一份也不带。
 *
 * 跨会话、跨企业的隔离不在这里：所有查询照旧带 company_id + session_id。
 */
final class AttachmentScope
{
    public const MODE_GENERATION = 'generation';

    public const MODE_TURN = 'turn';

    public const MODE_NONE = 'none';

    /** 回合 meta 里记「要先问清楚指的是哪个文件」的键；ChatService 看到它就只问这一句 */
    public const ASK_META = 'attachment_ask';

    /** 「刚才那个文件」「上面的附件」「按那份表」这一类指代 */
    private const GENERIC_REFERENCE = '/附件|(?:刚才|刚刚|之前|前面|上面|上次|先前|原来|那个|那份|那张|那几份|那些)的?\s*(?:excel|xlsx|xls|csv|word|docx|pdf|ppt|表格|表(?!单)|文件|文档|资料|图片|截图|照片|图)/iu';

    /**
     * 这个会话此刻可以交给 AI 读的附件编号；null = 不限（非工作台的老会话，照旧按整个会话）。
     *
     * @return list<int>|null
     */
    public static function ids(AiGenSession $session): ?array
    {
        if (! $session->isStudio()) {
            return null;
        }
        $scope = $session->attach_scope_json;
        if (! is_array($scope)) {
            // 上线前就有、还没发过新消息的会话：还在生成中的照旧（不打断这次生成），生成完的一份也不带
            return self::generating($session) ? null : [];
        }

        return array_values(array_unique(array_map('intval', (array) ($scope['ids'] ?? []))));
    }

    /** 给附件查询加上「此刻可读」的限制（已经带了 company_id + session_id 的查询） */
    public static function apply(Builder $query, AiGenSession $session): Builder
    {
        $ids = self::ids($session);

        return $ids === null ? $query : $query->whereIn('id', $ids === [] ? [0] : $ids);
    }

    /**
     * 发出一条消息时重算边界。在 StudioSender 的事务里、会话行锁下调用，附件已经绑到 $message 上。
     *
     * @param  list<int>  $attachmentIds  这条消息自己带的附件
     * @return array{scope: array<string, mixed>, ask: ?string}  ask 非空 = 指代不清，这一回合只问一句
     */
    public static function onMessage(AiGenSession $session, AiGenMessage $message, string $text, array $attachmentIds, bool $blankBefore): array
    {
        $old = is_array($session->attach_scope_json) ? $session->attach_scope_json : null;
        $generating = $blankBefore || self::generating($session);
        // 自己带了附件时，「按附件做」说的就是这几份；只有点了别的文件名才把那份也算上
        $ref = self::reference($session, $text, $message->id, $attachmentIds !== []);

        if ($attachmentIds !== []) {
            $ids = [...array_map('intval', $attachmentIds), ...$ref['ids']];
            $mode = $generating ? self::MODE_GENERATION : self::MODE_TURN;
            // 生成还没结束时又补了附件：之前开启这次生成的附件也还算这件事里的
            if ($mode === self::MODE_GENERATION && ($old['mode'] ?? null) === self::MODE_GENERATION) {
                $ids = [...array_map('intval', (array) ($old['ids'] ?? [])), ...$ids];
            } elseif ($mode === self::MODE_GENERATION && $old === null && ! $blankBefore) {
                $ids = [...self::sentIds($session), ...$ids];
            }

            return ['scope' => self::make($ids, $mode, $message->id, 'message'), 'ask' => null];
        }

        // 这条没带附件：还在上一件事里就沿用
        $carry = self::carries($session, $old, $generating);
        if ($carry !== null) {
            $carry['ids'] = array_values(array_unique([...$carry['ids'], ...$ref['ids']]));

            return ['scope' => $carry, 'ask' => null];
        }

        if ($ref['ask'] !== null) {
            return ['scope' => self::make([], self::MODE_NONE, $message->id, 'reference'), 'ask' => $ref['ask']];
        }
        if ($ref['ids'] !== []) {
            return ['scope' => self::make($ref['ids'], self::MODE_TURN, $message->id, 'reference'), 'ask' => null];
        }

        return ['scope' => self::make([], self::MODE_NONE, $message->id, 'message'), 'ask' => null];
    }

    /**
     * 话里指到了哪份附件。说了文件名的按文件名；只说「刚才那个文件」的取最近一条带附件的消息，只有一份就是它，几份就问。
     *
     * @return array{ids: list<int>, ask: ?string}
     */
    public static function reference(AiGenSession $session, string $text, ?int $currentMessageId = null, bool $namedOnly = false): array
    {
        $text = trim($text);
        if ($text === '') {
            return ['ids' => [], 'ask' => null];
        }
        try {
            $sent = AiSessionAttachment::query()
                ->where('company_id', $session->company_id)->where('session_id', $session->id)
                ->whereNotNull('message_id')
                ->when($currentMessageId !== null, static fn ($q) => $q->where('message_id', '!=', $currentMessageId))
                ->orderByDesc('id')
                ->get(['id', 'filename', 'message_id', 'status']);
        } catch (Throwable $e) {
            Log::warning('ai.attachments.scope_reference_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return ['ids' => [], 'ask' => null];
        }
        if ($sent->isEmpty()) {
            return ['ids' => [], 'ask' => null];
        }

        // 1. 点名：全名或去掉扩展名的名字出现在话里；同名的取最新上传的那份
        $hay = mb_strtolower($text);
        $named = [];
        foreach ($sent as $a) {
            $name = mb_strtolower((string) $a->filename);
            $stem = mb_strtolower((string) pathinfo((string) $a->filename, PATHINFO_FILENAME));
            $hit = ($name !== '' && str_contains($hay, $name)) || (mb_strlen($stem) >= 2 && str_contains($hay, $stem));
            if ($hit && ! isset($named[$name])) {
                $named[$name] = (int) $a->id;
            }
        }
        if ($named !== []) {
            return ['ids' => array_values($named), 'ask' => null];
        }

        // 2. 泛指：取最近一条带附件的消息
        if ($namedOnly || preg_match(self::GENERIC_REFERENCE, $text) !== 1) {
            return ['ids' => [], 'ask' => null];
        }
        $latest = $sent->where('message_id', $sent->first()->message_id)->where('status', '!=', AiSessionAttachment::STATUS_FAILED)->values();
        if ($latest->isEmpty()) {
            return ['ids' => [], 'ask' => null];
        }
        if ($latest->count() === 1) {
            return ['ids' => [(int) $latest->first()->id], 'ask' => null];
        }
        $names = $latest->take(5)->map(static fn ($a): string => '「'.$a->filename.'」')->all();
        $list = count($names) > 1 ? implode('、', array_slice($names, 0, -1)).' 还是 '.end($names) : $names[0];

        return ['ids' => [], 'ask' => '您说的是哪个文件？是指 '.$list.' 吗？请把文件名说一下，或者在右下角悬浮球「附件」里点「再次引用」，我就只按那一份来做。'];
    }

    /** 系统还没生成完：相位不是 ready / published / archived */
    public static function generating(AiGenSession $session): bool
    {
        $phase = $session->phaseOrDerived();

        return ! in_array($phase, [SessionPhase::Ready, SessionPhase::Published, SessionPhase::Archived], true);
    }

    /**
     * 上一件事还没办完时，原样沿用它的附件；办完了回 null。
     *
     * @param  array<string, mixed>|null  $old
     * @return array<string, mixed>|null
     */
    private static function carries(AiGenSession $session, ?array $old, bool $generating): ?array
    {
        if ($old === null) {
            // 上线前就有的会话：还在生成中的，这次生成照旧用全部已发送的附件
            return $generating ? self::make(self::sentIds($session), self::MODE_GENERATION, null, 'carry') : null;
        }
        $ids = array_map('intval', (array) ($old['ids'] ?? []));
        if ($ids === []) {
            return null;
        }
        $mode = (string) ($old['mode'] ?? '');
        // via 照抄：它记的是这件事是怎么开始的（带附件的消息 / 点名引用），沿用不改变它
        $via = (string) ($old['via'] ?? 'message');
        if ($mode === self::MODE_GENERATION && $generating) {
            return self::make($ids, $mode, $old['message_id'] ?? null, $via);
        }
        // 修改：它出的方案还摆在桌上（用户在补充意见），这次修改就还没完
        if ($mode === self::MODE_TURN && $via === 'message' && self::proposalOpenSince($session, $old['message_id'] ?? null)) {
            return self::make($ids, $mode, $old['message_id'] ?? null, $via);
        }

        return null;
    }

    private static function proposalOpenSince(AiGenSession $session, mixed $messageId): bool
    {
        if (! is_numeric($messageId)) {
            return false;
        }
        $since = AiGenMessage::query()->where('session_id', $session->id)->whereKey((int) $messageId)->value('created_at');

        return $since !== null && AiGenProposal::query()->where('session_id', $session->id)
            ->where('status', AiGenProposal::STATUS_PENDING)->where('created_at', '>=', $since)->exists();
    }

    /** @return list<int> */
    private static function sentIds(AiGenSession $session): array
    {
        return AiSessionAttachment::query()->where('company_id', $session->company_id)->where('session_id', $session->id)
            ->whereNotNull('message_id')->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    /** @param  list<int>  $ids */
    private static function make(array $ids, string $mode, mixed $messageId, string $via): array
    {
        return [
            'ids' => array_values(array_unique(array_map('intval', $ids))),
            'mode' => $mode,
            'message_id' => is_numeric($messageId) ? (int) $messageId : null,
            'via' => $via,
            'at' => now()->toIso8601String(),
        ];
    }
}
