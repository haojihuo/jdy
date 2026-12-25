<?php

namespace App\Domain\Generation\Chat;

use App\Domain\Actions\ActionChat;
use App\Domain\Actions\ActionService;
use App\Domain\Actions\Data\PublishedForms;
use App\Domain\Actions\PendingAction;
use App\Domain\Attachments\AttachmentScope;
use App\Domain\Composer\MentionWishes;
use App\Domain\Expert\PlatformFacts;
use App\Domain\Expert\SessionExpert;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\Modify\LastChange;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\Plan\EditMode;
use App\Domain\Generation\Modify\ModifyHonesty;
use App\Domain\Generation\Publishing\PublishChat;
use App\Domain\Generation\Publishing\PublishFacts;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Memory\MemoryPrompt;
use App\Infrastructure\Llm\ModelGateway;
use App\Infrastructure\Llm\ModelScope;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 对话框的唯一入口。
 *
 * 用户说一句话，这里决定它变成什么：直接改（走 ModifyService）、一份待确认的方案
 * （走 ProposalService）、一段回答、还是一句反问。桌面上已经摆着一份待定方案时，
 * 新说的话默认是在对方案提意见 —— 除非他明显在说别的事。
 */
class ChatService
{
    /**
     * 有待定方案时，整句话（去掉标点）都由这些成分组成、并且至少有一个表态的词，就等于点了「同意」。
     * 「行吧先这样」「可以就这么办吧」「按你说的来」「你直接弄啊」「都行」「你看着办」「随便」「听你的」都算；「行政部也要审批」「可以再加一张表」不算。
     */
    private const ACCEPT_BODY = '/^(?:那|那就|就|都|先|嗯+|哦|噢|好吧?|好的|行吧?|可以吧?|ok|同意|确定|确认|都行|都好|看着办|看着来|随便|听你的?|没问题|对的?|是的|没错|这样|这么办|这么着|按(?:你|你的|这个|方案|你说的|推荐的?)?|照(?:你|这个|方案|你说的)?|说的|来|办|做|弄|改|干|开始|执行|直接|赶紧|快|你|吧|了|啊|呀|啦|的|吗|嘛|呢|哈)+$/iu';

    private const ACCEPT_CORE = '/同意|可以|确定|确认|都行|都好|看着办|看着来|随便|听你的?|行|好|没问题|对|是的|没错|ok|这样|这么办|这么着|按|照|开始|执行|直接|弄|做|干/iu';

    /** 「不是说行了吗」「我都说了可以」：前面这半句是在催，后面才是话 */
    private const NAGGING = '/^(?:我)?(?:不是|都|早就?|刚才|已经)?(?:说|讲)(?:过|了)?(?:行|可以|好|同意|没问题)(?:了)?(?:吗|嘛|啊|呀)?/u';

    /** 「可以就这么办吧，另外……」：同意之后追加的另一件事，以这些词开头才算追加，「行，但是……」仍然是对方案的意见 */
    private const APPEND_LEAD = '/^(?:另外|还有|顺便|对了|然后|再|还要|也要|此外|以及|并且|同时)/u';

    private const REJECT_BODY = '/^(?:那|那就|还是|先)?(?:算了|不要了?|不用了?|先不(?:改|做|弄|要|撤)了?|不(?:改|做|弄|撤)了|别(?:改|做|弄|撤)了|取消|放弃|不要这个|这个不要)(?:吧|了|啦|啊|呀)*$/u';

    /** 有待确认的操作时，说这些话等于想让它执行 —— 只提醒去点卡片，不执行 */
    private const CONFIRM_PATTERN = '/^(我|请|那就|就|都|全部|好的?|嗯+|行|可以|没问题|没错|对的?|ok|同意|确认|确定|执行|开始|删除?|改|提交|这样|这么办|办|做|吧|了|的|啦|呀|啊)+$/iu';

    private const CONFIRM_CORE = '/好|行|可以|没问题|没错|对|ok|同意|确认|确定|执行|开始|就这样|就这么办/iu';

    public function __construct(
        private readonly IntentRouter $router,
        private readonly ModifyService $modify,
        private readonly ProposalService $proposals,
        private readonly BlueprintRepository $blueprints,
        private readonly SessionService $sessions,
        private readonly ModelGateway $client,
        private readonly ActionChat $actionChat,
        private readonly ActionService $actions,
        private readonly PublishedForms $published,
        private readonly SessionExpert $experts,
        private readonly PublishChat $publishChat,
    ) {}

    /**
     * @param  array<string, mixed>  $selection
     * @return array<string, mixed>  kind: edit | proposal | question | clarify | accepted | rejected | action（带 action_id，等人点确认）
     */
    public function chat(AiGenSession $session, string $text, array $selection, ?int $userId): array
    {
        if (! $session->isStudio()) {
            throw StageConflictException::studioOnly();
        }

        // E3：说的是发布这件事（「发布吧」「怎么发不了」「哪里没建成」）：程序照记录回答，不调模型、不扣点，也不发布
        if (($published = $this->publishChat->answer($session, $text, $selection, $userId)) !== null) {
            return $published;
        }

        return PublishChat::guard($session, $this->converse($session, $text, $selection, $userId));
    }

    /** @return array<string, mixed> */
    private function converse(AiGenSession $session, string $text, array $selection, ?int $userId): array
    {
        // 复测 F11：先查会话 token 上限再调模型（后台任务那条路在 RunChatJob 里已经查过，这里同步接口那条路也查）
        $budget = $this->sessions->turnBudget($session);
        if ($budget['status'] === 'exhausted') {
            throw new StageConflictException($budget['message'], 429);
        }

        // 话里说「刚才那个文件」，可最近那条消息带了好几份：先问清是哪一份，这一回合不改任何东西（AttachmentScope）
        $ask = TurnContext::current()?->meta(AttachmentScope::ASK_META);
        if (is_string($ask) && $ask !== '') {
            return $this->askWhichAttachment($session, $text, $selection, $ask);
        }

        // F3：目录排好、还没生成时说「把X加上 / 去掉X / X改名为Y」（一行或几十行）只改目录：不调模型、不出方案。
        // 这一步的其它话也不开深度思考 —— 只是在排目录，用不着推理档（会话 63 一次 27 行花了 91 点）
        if (OutlineEdit::stageFits($session, $outlineBp = $this->blueprints->latest($session))) {
            // 桌上摆着方案时，这句话可能是在改方案，照旧交给方案那条路
            // F4（HK4 N1）：带上当前目录，口语变体（「X也加上吧」「X不要了」「去掉A、B、C」）名字对得上也走规则
            $ops = $this->proposals->pending($session) === null ? OutlineEdit::parse($text, $outlineBp) : null;
            if ($ops !== null) {
                return app(OutlineEdit::class)->apply($session, $text, $selection, $userId, $ops);
            }

            try {
                return $this->tellNoted($session, $text, $outlineBp, fn (): array => ModelScope::withoutDeepThink(fn (): array => $this->route($session, $text, $selection, $userId)));
            } finally {
                $this->keepAwaitingOutline($session);
            }
        }

        return $this->route($session, $text, $selection, $userId);
    }

    /**
     * 目录还没生成时点名审批人：AI 手上没有审批流可改，会回「这次没有改动」，其实 @ 的人已经记下、生成时照着设。
     * 客户信了就会再说一遍、再扣一次。这里按实际记下的回话；没记下的也照实说。只改说法，不动点数、不动记录。
     *
     * @param  callable(): array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function tellNoted(AiGenSession $session, string $text, Blueprint $outline, callable $run): array
    {
        $since = (int) AiGenMessage::query()->where('session_id', $session->id)->max('id');

        try {
            $result = $run();
        } catch (GenerationFailedException $e) {
            $told = $this->notedReply($session, $text, $outline);
            if ($told === null || ! $told['any']) {
                throw $e;
            }
            // 还说了别的事：那件确实没做成，照旧走失败，请他再说一次
            $this->sessions->recordMessage($session->refresh(), $session->stage, 'system', $told['text'].($told['only'] ? '' : "\n您说的别的事这次没有做成。"));
            if (! $told['only']) {
                throw $e;
            }
            if ($session->status === SessionStatus::Failed) {
                $session->update(['status' => SessionStatus::Active->value, 'last_error' => null]);
            }

            return $this->notedPayload([], $told['text']);
        }

        $told = $this->notedReply($session, $text, $outline);
        if ($told === null) {
            return $result;
        }
        $changed = ($result['blueprint_id'] ?? null) !== null || ($result['proposal'] ?? null) !== null;
        $rest = $changed || ! $told['only'] ? self::withoutApproverLines((string) ($result['reply'] ?? ''), $told['forms']) : '';
        $reply = $told['text'].($rest === '' ? '' : "\n\n".$rest);

        AiGenMessage::query()->where('session_id', $session->id)->where('id', '>', $since)->where('role', 'system')
            ->where('is_conversation', true)->orderByDesc('id')->first()?->update(['content' => $reply]);

        return $rest !== '' || $changed ? ['reply' => $reply] + $result : $this->notedPayload($result, $reply);
    }

    /** @return array{text: string, any: bool, forms: list<string>, only: bool}|null 这句话没点审批人时 null */
    private function notedReply(AiGenSession $session, string $text, Blueprint $outline): ?array
    {
        try {
            // 这一轮可能刚把单子改了名，按改完的目录说
            $now = $this->blueprints->latest($session);
            $n = MentionWishes::noted((int) $session->id, $text, $now->formColumns() === [] ? $outline : $now);
        } catch (Throwable $e) {
            // 查不到到底记没记下，就不说「记下了」
            Log::warning('ai.chat.noted_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
        if ($n['noted'] === [] && $n['missed'] === []) {
            return null;
        }
        $lines = [];
        if ($n['noted'] !== []) {
            $lines[] = '记下了，生成时'.implode('；', $n['noted']).'。'.($n['missed'] === [] && $n['only'] ? '不用再说一遍。' : '');
        }
        if ($n['tier']) {
            $lines[] = '金额这一档要等单子的填写项生成出来才能对上，对不上的话，发布前会告诉您。';
        }

        return ['text' => implode("\n", [...$lines, ...$n['missed']]), 'any' => $n['noted'] !== [], 'forms' => $n['forms'], 'only' => $n['only']];
    }

    /** 原来那段回话里，说这几张单「还没有审批流」「还没有设上」的行去掉，别和「记下了」打架 */
    private static function withoutApproverLines(string $reply, array $forms): string
    {
        $left = array_filter(preg_split('/\R/u', $reply) ?: [], static fn (string $line): bool => preg_match('/还没有审批流|审批还没有设上|抄送给.+还没有设上/u', $line) !== 1
            || array_filter($forms, static fn (string $f): bool => str_contains($line, '「'.$f.'」')) === []);
        $text = trim(implode("\n", $left));
        if ($text === trim($reply)) {
            return $text;
        }

        // 卡住的只有审批人这一条时，「卡在同一处」那几句说的就是它，整段换掉；别的事照实说没改
        return preg_match('/^这次系统里没有改动/u', $text) === 1 && preg_match('/^\s*[-·•]/mu', $text) !== 1 ? '您说的别的事这次还没有改，请单独再说一次。' : $text;
    }

    /** @param array<string, mixed> $result */
    private function notedPayload(array $result, string $reply): array
    {
        return [
            'kind' => 'question', 'status_hint' => 'explained',
            'intent' => ($result['intent'] ?? []) ?: ['kind' => Intent::QUESTION, 'source' => 'rules', 'reason' => '审批人已记下'],
            'reply' => $reply, 'ops' => [], 'notes' => [], 'needs_clarification' => false, 'resume_stage' => null,
            'blueprint_id' => null, 'version' => null, 'proposal' => null,
        ];
    }

    /**
     * F4（HK4 N2）：目录阶段走模型改完目录（或只是答了话），会话状态被模型那条路写成 active；
     * 走规则（OutlineEdit）时不动状态、保持「等确认目录」。统一成规则那样：目录还在、还没生成、也没失败，就回到等确认。
     * 前端「确认目录」卡看的是 stage=outline + phase=clarified，不看这个标志，这里只是让接口如实。
     */
    public function keepAwaitingOutline(AiGenSession $session): void
    {
        try {
            $this->settleAwaitingOutline($session);
        } catch (Throwable $e) {
            Log::warning('ai.chat.keep_awaiting_outline_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    private function settleAwaitingOutline(AiGenSession $session): void
    {
        $session->refresh();

        if ($session->status !== SessionStatus::Active
            || $session->stage !== Stage::Outline
            || $session->phaseOrDerived() !== SessionPhase::Clarified) {
            return;
        }

        $latest = $this->blueprints->latest($session);
        if (OutlineEdit::stageFits($session, $latest)) {
            $session->update(['status' => SessionStatus::AwaitingConfirmation->value]);
        }
    }

    /**
     * @param  array<string, mixed>  $selection
     * @return array<string, mixed>
     */
    private function route(AiGenSession $session, string $text, array $selection, ?int $userId): array
    {
        $pending = $this->proposals->pending($session);

        // 待确认操作只认卡片上的按钮：口头说「确认」永远不执行（契约 30 · 2.5）
        $spoken = $this->replyToPendingAction($session, $pending, $text, $selection, $userId);
        if ($spoken !== null) {
            return $spoken;
        }

        if ($pending !== null) {
            // 桌上摆着方案时，说的也可能是另一件事：加条规则、记一句话、改条数据
            $aside = $this->asideFromProposal($session, $text, $selection, $userId);
            if ($aside !== null) {
                return $aside;
            }

            return $this->chatWithPendingProposal($session, $pending, $text, $selection, $userId);
        }

        $current = $this->blueprints->latest($session);
        [$catalog, $flowCatalog] = $this->modify->catalogs($session);
        $context = $this->modify->context($session, $current, $text, $selection, $catalog, $flowCatalog);
        $context['selection'] = $selection;
        $context += $this->dataHints($session, $current);
        $context['publish_line'] = PublishFacts::forClient($session)['headline'] ?? '';

        $intent = $this->router->route($session, $context);

        // 契约 43 · 5.1 / D3-1：「先看方案」模式下「直接改」也先出方案卡（原型能看），其它意图不变。
        // EditMode::effective() 在不适用阶段（首次搭建、流水线中、有工作稿）返回 direct，不影响首次搭建
        if ($intent->kind === Intent::QUICK_EDIT && EditMode::effective($session) === EditMode::PLAN) {
            $intent = new Intent(Intent::PROPOSAL, $intent->confidence, $intent->reason.'（先看方案模式：先出方案）', $intent->reply, 'plan_mode');
        }
        // 复测 F12（HK12 轻微）：开关是「直接改」，但这句话里明说「先给我看方案」——这一句先出方案卡（不改开关，下一句照旧直接改）
        if ($intent->kind === Intent::QUICK_EDIT && EditMode::applicable($session) && self::asksPlanFirst($text)) {
            $intent = new Intent(Intent::PROPOSAL, $intent->confidence, $intent->reason.'（客户说先看方案）', $intent->reply, 'said_plan_first');
        }

        Log::info('ai.chat.routed', ['session_id' => $session->id, 'intent' => $intent->toArray()]);

        if ($intent->isAction()) {
            return $this->action($session, $text, $selection, $userId, $intent, (string) ($context['history_text'] ?? ''));
        }

        if (in_array($intent->kind, [Intent::QUICK_EDIT, Intent::PROPOSAL], true)) {
            // 说到了新领域（「再把安全生产加进来」）时先把对应专家请进来；没提到就不多调模型，失败也不影响修改
            $this->experts->expandFor($session, $text);
        }

        return match ($intent->kind) {
            Intent::ACK => $this->acknowledge($session, $text, $selection, $intent),
            Intent::UNDO => $this->undo($session, $text, $selection, $userId, $intent),
            Intent::QUICK_EDIT => $this->orExplainCapability($session, $text, $intent, fn (): array => $this->quickEdit($session, $text, $selection, $userId, $intent)),
            Intent::PROPOSAL => $this->orExplainCapability($session, $text, $intent, fn (): array => $this->propose($session, $text, $selection, $userId, $intent)),
            Intent::QUESTION => $this->answerQuestion($session, $text, $selection, $context, $intent),
            default => $this->clarify($session, $text, $selection, $intent),
        };
    }

    // ---------- 规则 / 数据 / 记忆：只出确认卡 ----------

    private function action(AiGenSession $session, string $text, array $selection, ?int $userId, Intent $intent, string $history): array
    {
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);

        return $this->actionPayload($session, $intent->toArray(), $this->actionChat->handle($intent->kind, $session, $text, $userId, $history));
    }

    /**
     * 桌上有待确认的操作，用户又说了「确认」「算了」这类话。
     *
     * 「确认」只提醒去点卡片；「算了」直接取消（取消不动任何数据）。方案比操作更晚出现时，这句话是在回应方案，不归这里。
     */
    private function replyToPendingAction(AiGenSession $session, ?AiGenProposal $proposal, string $text, array $selection, ?int $userId): ?array
    {
        $action = $this->actions->latestPending($session, (int) $userId);
        if ($action === null || ($proposal !== null && $proposal->updated_at !== null && $proposal->updated_at->gt($action->created_at))) {
            return null;
        }
        $said = preg_replace('/[\s\p{P}\p{S}]+/u', '', $text) ?? '';
        $confirm = preg_match(self::CONFIRM_PATTERN, $said) === 1 && preg_match(self::CONFIRM_CORE, $said) === 1;
        $reject = in_array(preg_replace('/(吧|了|啦)$/u', '', $said), ['算', '算了', '不要', '不要了', '取消', '放弃', '不用', '不用了', '先不做', '别执行', '不执行', '不确认'], true);
        if (! $confirm && ! $reject) {
            return null;
        }
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
        if ($reject) {
            $this->actions->reject($session, $action, (int) $userId);
        }

        return $this->actionPayload($session, ['kind' => $reject ? 'reject_action' : 'confirm_action', 'source' => 'rules'], [
            'kind' => $reject ? 'rejected' : 'action',
            'reply' => $reject ? '好的，已经取消「'.$action->title.'」，什么都没有改。' : ActionChat::CONFIRM_BY_CLICK,
            'action' => $reject ? null : $action,
        ]);
    }

    /** 有待定方案时说的这句话，如果明摆着是管规则 / 数据 / 记忆，就按那件事办，方案留着不动 */
    private function asideFromProposal(AiGenSession $session, string $text, array $selection, ?int $userId): ?array
    {
        $current = $this->blueprints->latest($session);
        $hint = $this->router->actionHint(trim($text), $this->dataHints($session, $current));
        if ($hint === null) {
            return null;
        }
        [$catalog, $flowCatalog] = $this->modify->catalogs($session);
        $context = $this->modify->context($session, $current, $text, $selection, $catalog, $flowCatalog);
        if ($hint->confidence < 0.9) {
            $hint = $this->router->route($session, ['selection' => $selection] + $context + $this->dataHints($session, $current));
            if (! $hint->isAction()) {
                return null;
            }
        }

        return $this->action($session, $text, $selection, $userId, $hint, (string) ($context['history_text'] ?? ''));
    }

    /** @return array{published: bool, known_names: list<string>} 分辨「改结构」还是「改数据」要用到的线索 */
    private function dataHints(AiGenSession $session, Blueprint $blueprint): array
    {
        $names = [];
        foreach ($blueprint->columns() as $column) {
            $names[] = (string) ($column['name'] ?? '');
        }
        foreach ($blueprint->formColumns() as $column) {
            foreach ($blueprint->fields((string) ($column['key'] ?? '')) as $field) {
                $names[] = (string) ($field['label'] ?? '');
            }
        }

        return ['published' => $this->published->published($session), 'known_names' => array_values(array_unique(array_filter($names)))];
    }

    /** @param array{kind: string, reply: string, action: ?PendingAction} $result */
    private function actionPayload(AiGenSession $session, array $intent, array $result): array
    {
        $message = $this->sessions->recordMessage($session, $session->stage, 'system', $result['reply']);
        $action = $result['action'];
        // 查出来的业务数据是按提问人的数据权限查的；会话全企业可见，所以这句话只给他本人看
        if (($result['private_to'] ?? null) !== null) {
            $message->update(['payload_json' => [AiGenMessage::PRIVATE_TO => (int) $result['private_to']]]);
        }
        if ($action !== null) {
            // 刷新后前端靠它知道卡片摆在哪句话下面
            $message->update(['payload_json' => ['card' => 'action', 'action_id' => (int) $action->id]]);
            if ($action->message_id === null) {
                $action->update(['message_id' => $message->id]);
            }
        }

        return [
            'kind' => $result['kind'],
            'intent' => $intent,
            'reply' => $result['reply'],
            'ops' => [],
            'notes' => [],
            'needs_clarification' => $result['kind'] === 'clarify',
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => null,
            'action_id' => $action !== null ? (int) $action->id : null,
        ];
    }

    // ---------- 各分支 ----------

    private function quickEdit(AiGenSession $session, string $text, array $selection, ?int $userId, Intent $intent): array
    {
        $result = $this->modify->modify($session, $text, $selection, $userId);
        // 这样改会丢东西（ChangeGuard）：ModifyService 已把改法存成待确认方案，当场摆出来；回「可以」执行，回「不要」放弃
        $pending = $result['proposal'] ?? null;

        if ($pending !== null) {
            return [
                'kind' => 'proposal',
                'intent' => $intent->toArray(),
                'reply' => $result['reply'],
                'ops' => [],
                'notes' => $result['notes'],
                'needs_clarification' => false,
                'resume_stage' => null,
                'blueprint_id' => null,
                'version' => null,
                'proposal' => $pending,
                'confirm_losses' => $result['confirm_losses'] ?? [],
            ];
        }

        return [
            'kind' => $result['needs_clarification'] ? 'clarify' : 'edit',
            'status_hint' => $result['needs_clarification'] ? self::clarifyHint((string) $result['reply'], $intent) : '',
            'intent' => $intent->toArray(),
            'reply' => $result['reply'],
            'ops' => $result['ops'],
            'notes' => $result['notes'],
            'needs_clarification' => $result['needs_clarification'],
            'resume_stage' => $result['resume_stage'],
            'blueprint_id' => $result['record']?->id,
            'version' => $result['record']?->version,
            'proposal' => null,
        ];
    }

    private function propose(AiGenSession $session, string $text, array $selection, ?int $userId, Intent $intent): array
    {
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
        $status = $session->status;

        try {
            $proposal = $this->proposals->propose($session, $text, $selection, $userId);
        } catch (NothingDoable $e) {
            // 一处都改不了（只要配色、图表样式……）：ProposalService 已把照实的回答记下，这一轮就是一次回答
            return $this->nothingDoable($session, $status, $e, $intent->kind);
        }

        return [
            'kind' => 'proposal',
            'intent' => $intent->toArray(),
            'reply' => (string) ($proposal->analysis_json['analysis'] ?? ''),
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => $proposal,
        ];
    }

    /** 指代不清时只问一句「是指哪个文件」，不调模型、不改系统 */
    private function askWhichAttachment(AiGenSession $session, string $text, array $selection, string $question): array
    {
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
        $this->sessions->recordMessage($session, $session->stage, 'system', $question);

        return [
            'kind' => 'clarify',
            'intent' => ['kind' => 'clarify', 'reason' => 'attachment_reference_unclear'],
            'reply' => $question,
            'ops' => [],
            'notes' => [],
            'needs_clarification' => true,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => null,
        ];
    }

    /** 「撤回」「改回去」：回到最近一次 AI 改动之前那一版（ModifyService::undoLastChange），不调模型 */
    private function undo(AiGenSession $session, string $text, array $selection, ?int $userId, Intent $intent): array
    {
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
        $result = $this->modify->undoLastChange($session, $userId, $text);
        $record = null;

        if ($result['reverted']) {
            // 撤回那一步自己会在对话里记一句「已撤回……」，这里不再重复记
            $record = $this->blueprints->latestRecord($session->refresh());
        } else {
            $this->sessions->recordMessage($session, $session->stage, 'system', $result['reply']);
        }

        return [
            // 已发布系统撤回会丢东西时先问一句（needs_confirm）：他回「可以 / 确定撤回」再撤，回「不要」就不撤
            'kind' => $result['reverted'] ? 'edit' : 'question',
            // 复测 D4 · N6：「撤错了，恢复回去」走恢复，状态行说「已恢复」
            'status_hint' => ($result['redone'] ?? false) ? 'redone' : ($result['reverted'] ? 'undone' : (($result['needs_confirm'] ?? false) ? 'undo_confirm' : 'nothing_to_undo')),
            'intent' => $intent->toArray() + ['reverted' => $result['reverted'], 'needs_confirm' => (bool) ($result['needs_confirm'] ?? false)],
            'reply' => $result['reply'],
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => $record?->id,
            'version' => $record?->version,
            'proposal' => null,
        ];
    }

    /** 他在抱怨刚才的改动（「改错了」「怎么变成…了」）时，先认是上一步改的、告诉他能撤回 */
    private function ownUp(AiGenSession $session, string $text, string $reply, bool $offerUndo): string
    {
        $ack = LastChange::acknowledge($session, $text);

        if ($ack === '') {
            return $reply;
        }
        // 只说了「不对」「改错了」、没说要什么：别再泛泛地猜，直接问要不要撤回（他回「可以」就走撤回）
        if ($offerUndo) {
            return $ack.'要我现在直接撤回吗？';
        }

        return $ack.' '.$reply;
    }

    /**
     * 没改东西的回合，状态行该怎么写：说的是做不到 → cannot；认是上一步改的 → own_up；
     * 回复里没在问他 → explained；真在问（先猜再确认）才保持「还需要您说得更具体一点」。
     */
    public static function clarifyHint(string $reply, ?Intent $intent = null): string
    {
        $reply = trim($reply);

        if (str_starts_with($reply, '这是我上一步改的')) {
            return 'own_up';
        }
        $asks = preg_match('/[？?]/u', $reply) === 1;

        if (preg_match('/做不了|做不到|改不了|配不了|还不能|不支持|没法(做|配|改)/u', $reply) === 1
            || ($intent !== null && str_contains($intent->reason, '改不了') && ! $asks)) {
            return 'cannot';
        }
        if (! $asks) {
            return 'explained';
        }

        return '';
    }

    /** 「行吧先这样」：桌上没有要确认的东西，回一句就好，不改任何东西、不调模型 */
    private function acknowledge(AiGenSession $session, string $text, array $selection, Intent $intent): array
    {
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
        $this->sessions->recordMessage($session, $session->stage, 'system', $intent->reply);

        return [
            'kind' => 'question',
            'intent' => $intent->toArray(),
            'reply' => $intent->reply,
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => null,
        ];
    }

    private function clarify(AiGenSession $session, string $text, array $selection, Intent $intent): array
    {
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
        $reply = $intent->reply !== '' ? $intent->reply : '你是觉得哪里用着不顺？比如填起来太麻烦、审批太慢，还是看数据不方便？说一句，我先按最常见的做法改一版给你看。';
        $guess = $reply;
        $reply = $this->ownUp($session, $text, $reply, true);
        $this->sessions->recordMessage($session, $session->stage, 'system', $reply);

        return [
            'kind' => 'clarify',
            'status_hint' => $reply !== $guess ? 'own_up' : self::clarifyHint($reply, $intent),
            'intent' => $intent->toArray(),
            'reply' => $reply,
            'ops' => [],
            'notes' => [],
            'needs_clarification' => true,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => null,
        ];
    }

    /** 出方案时模型照实说「一处都改不了」：会话放回原状态，本轮当一次回答收尾 */
    private function nothingDoable(AiGenSession $session, SessionStatus $status, NothingDoable $e, string $intentKind): array
    {
        Log::info('ai.chat.nothing_doable', ['session_id' => $session->id, 'intent' => $intentKind, 'reply' => mb_substr($e->reply, 0, 300)]);

        $session->refresh();
        if ($session->status !== $status) {
            $session->update(['status' => $status->value, 'last_error' => null]);
        }

        return $e->payload($intentKind);
    }

    /**
     * 改动 / 出方案那一步失败了（模型几轮都交不出能用的操作），而这句话要的是平台能力（扫码、短信、提醒……）：
     * 不让客户只看到「AI 试了几次都没做对」，照实说系统没变、这几样能做到哪一步、在哪设（狠测 P10）。
     * 话里没有平台能力的，照旧把失败抛给回合。
     *
     * @param  callable(): array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function orExplainCapability(AiGenSession $session, string $text, Intent $intent, callable $run): array
    {
        $status = $session->status;

        try {
            return $run();
        } catch (GenerationFailedException $e) {
            $reply = CapabilityAnswer::reply($text, $this->blueprints->latest($session), true);

            if ($reply === '') {
                throw $e;
            }

            Log::info('ai.chat.capability_fallback', ['session_id' => $session->id, 'intent' => $intent->kind, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            // 修改那一步失败时把会话标成了失败；这一轮已经好好答了，放回原来的状态
            $session->refresh();
            if ($session->status === SessionStatus::Failed && $status !== SessionStatus::Failed) {
                $session->update(['status' => $status->value, 'last_error' => null]);
            }

            $this->sessions->recordMessage($session, $session->stage, 'system', $reply);

            return [
                'kind' => 'question',
                'status_hint' => 'not_done',
                'intent' => ['kind' => Intent::QUESTION, 'source' => 'rules', 'reason' => IntentRouter::CAPABILITY_QUESTION.'（改动没做成，改为照实回答）'],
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
    }

    /**
     * 回答关于这套系统的问题。不改任何东西，所以不走 runner 的校验回灌，一次往返就够。
     */
    private function answerQuestion(AiGenSession $session, string $text, array $selection, array $context, Intent $intent): array
    {
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);

        $reply = '';
        $blueprint = $this->blueprints->latest($session);
        // 问平台能不能做（扫码、短信、提醒、定时统计、按角色看数据、自动派单）：核实过的说法先备好，
        // 给模型当依据；模型挂了、答空、或者说「已经帮您配好」时直接用它，绝不让这一轮没有回答（狠测 P10）
        $verified = CapabilityAnswer::reply($text, $blueprint);

        // W2：问的是实际数据（「这个月哪个部门隐患最多」）：规则答，引到「AI 问数」，列出已有的相关报表，不调模型
        if ($intent->reason === IntentRouter::DATA_QUESTION || DataQuestion::detect($text)) {
            $reply = DataQuestion::reply($text, $blueprint instanceof Blueprint ? $blueprint : null, (int) ($session->published_blueprint_id ?? 0) > 0);
        } elseif ($this->client->isConfigured()) {
            try {
                // 问到这套系统现在什么样（「师傅那一步能填吗」「有没有用料明细」）：把相关单子的填写项和审批每一步给它，别凭印象答
                $context['forms_detail'] = CapabilityAnswer::systemFacts($blueprint, $text);
                $context['verified_answer'] = $verified;
                $context['publish_facts'] = PublishFacts::forPrompt($session);
                $memory = MemoryPrompt::block($session);
                $result = $this->client->chatJson([
                    ['role' => 'system', 'content' => $this->answerSystemPrompt($context).($memory !== '' ? "\n\n".$memory : '')],
                    ['role' => 'user', 'content' => $this->answerUserPrompt($context)],
                ], ['temperature' => 0.3, 'max_tokens' => 1024, 'model' => $this->client->defaultModel()]);

                $this->sessions->addUsage($session, $result->usage, $result->model);
                $reply = trim((string) ($result->json()['reply'] ?? ''));
            } catch (Throwable $e) {
                Log::warning('ai.chat.answer_failed', ['session_id' => $session->id, 'error' => $e->getMessage()]);
            }
        }

        if ($verified !== '' && ($reply === '' || CapabilityAnswer::claimsDone($reply))) {
            $reply = $verified;
        }

        // 复测 D4 · N3：「师傅接单时自己填上就行」——那一步填不了、总费用是自动算的。按系统现在的样子更正（反问不管）
        if ($reply !== '' && $blueprint instanceof Blueprint && preg_match('/[？?]/u', $reply) !== 1) {
            $corrections = ModifyHonesty::fillCorrections($reply, $blueprint);
            if ($corrections !== []) {
                $reply = "按系统现在的样子照实说：\n- ".implode("\n- ", $corrections)."\n这次系统里没有改动。";
            }
        }

        if ($reply === '') {
            $reply = '这个问题我这次没答上来，系统里什么都没动。您可以换个说法再问一次；要是想改哪里，直接说想要的样子，我先按最常见的做法改一版给您看。';
        }
        $reply = $this->ownUp($session, $text, $reply, false);

        $this->sessions->recordMessage($session, $session->stage, 'system', $reply);

        return [
            'kind' => 'question',
            'intent' => $intent->toArray(),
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

    /**
     * 桌上有待定方案时的对话。
     *
     * 口头的「同意」「行吧先这样」「你直接弄啊」直接当按钮，「同意，另外……」先落方案再办追加的事；
     * 「算了」「不要了」当放弃；其余一律当成对方案的意见去改进。
     * 不在这里重新跑意图分类：用户看着方案说话，十有八九说的就是方案。
     */
    private function chatWithPendingProposal(AiGenSession $session, AiGenProposal $pending, string $text, array $selection, ?int $userId): array
    {
        // 桌上是一张「会丢掉这些」的卡时，「删吧」「可以 可以 删吧」也是同意（狠测 P4）
        $answer = self::answerToProposal($text, self::isLossCard($pending));

        if ($answer['verdict'] === 'accept') {
            $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
            $accepted = $this->acceptedPayload($this->proposals->accept($pending, $userId));

            if ($answer['rest'] === '') {
                return $accepted;
            }

            return $this->thenFollowUp($session, $accepted, $answer['rest'], $selection, $userId);
        }

        if ($answer['verdict'] === 'reject') {
            $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
            $proposal = $this->proposals->reject($pending);

            return [
                'kind' => 'rejected',
                'intent' => ['kind' => 'reject_proposal', 'source' => 'rules'],
                'reply' => '好的，这版方案先放下。想改什么随时说。',
                'ops' => [],
                'notes' => [],
                'needs_clarification' => false,
                'resume_stage' => null,
                'blueprint_id' => null,
                'version' => null,
                'proposal' => $proposal,
            ];
        }

        // 看着方案问平台能不能做（「这个能发短信提醒吗？」）：是提问，照实回答，方案原样留在桌上，不当成对方案的意见
        if (CapabilityAnswer::isQuestion($text, $this->blueprints->latest($session))) {
            [$catalog, $flowCatalog] = $this->modify->catalogs($session);
            $context = $this->modify->context($session, $this->blueprints->latest($session), $text, $selection, $catalog, $flowCatalog);
            $context['selection'] = $selection;
            $intent = new Intent(Intent::QUESTION, 0.92, IntentRouter::CAPABILITY_QUESTION.'（桌上有待定方案，方案不动）', '', 'rules');
            Log::info('ai.chat.routed', ['session_id' => $session->id, 'intent' => $intent->toArray(), 'pending_proposal' => $pending->id]);

            return $this->answerQuestion($session, $text, $selection, $context, $intent);
        }

        $status = $session->status;

        try {
            $proposal = $this->proposals->refine($pending, $text, $userId);
        } catch (NothingDoable $e) {
            return $this->nothingDoable($session, $status, $e, 'refine_proposal');
        }

        // 对着丢失卡说「状态那个留着，其他删」：新一版要丢的上一张卡都列过、他也说了删，直接执行，不再出卡等他说「行」
        if (ProposalService::readyToRun($proposal)) {
            try {
                $accepted = $this->acceptedPayload($this->proposals->accept($proposal, $userId));
                $accepted['intent'] = ['kind' => 'refine_then_accept', 'source' => 'rules'];

                return $accepted;
            } catch (StageConflictException $e) {
                Log::info('ai.chat.refine_accept_skipped', ['session_id' => $session->id, 'error' => $e->getMessage()]);
            }
        }

        return [
            'kind' => 'proposal',
            'intent' => ['kind' => 'refine_proposal', 'source' => 'rules'],
            'reply' => (string) ($proposal->analysis_json['analysis'] ?? ''),
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => $proposal,
        ];
    }

    /** @param array<string, mixed> $result ProposalService::accept 的返回 */
    public function acceptedPayload(array $result): array
    {
        $failed = $result['rejected'] !== [];

        return [
            'kind' => $failed ? 'accept_failed' : 'accepted',
            'intent' => ['kind' => 'accept_proposal', 'source' => 'rules'],
            'reply' => $result['reply'],
            'ops' => $result['ops'],
            'notes' => $result['notes'],
            'needs_clarification' => false,
            'resume_stage' => $result['resume_stage'],
            'blueprint_id' => $result['record']?->id,
            'version' => $result['record']?->version,
            'proposal' => $result['proposal'],
            'rejected' => $result['rejected'],
            // 契约 43 · 5.1：plan.invalid_pending 跳哪张单据、plan.stale 的新原型哈希，放回应顶层（plan-handoff/B.md 第 2 条）
            'focus_form' => $result['focus_form'] ?? null,
            'preview_hash' => $result['preview_hash'] ?? null,
        ];
    }

    private function answerSystemPrompt(array $context): string
    {
        $persona = trim((string) ($context['persona'] ?? ''));
        $intro = $persona !== '' ? $persona : '你是一位企业信息化实施顾问。';

        return $intro."\n\n用户正在和你一起搭建一套管理系统，他问了一个问题。根据给你的系统目录、选中对象的定义和平台能力说明如实回答，"
            ."平台能不能做以能力说明为准，不知道就说不知道；不要建议他做没问的改动；用对老板说话的口吻，不出现 key、id 这类技术词。\n"
            .'只输出 JSON：{"reply":"你的回答"}';
    }

    private function answerUserPrompt(array $context): string
    {
        $text = '当前系统：'.($context['app_name'] ?? '')."\n\n栏目树：\n".($context['columns_text'] ?? '');

        if (trim((string) ($context['selection_text'] ?? '')) !== '') {
            $text .= "\n\n用户此刻选中的对象：\n".$context['selection_text'];
        }

        if (trim((string) ($context['selection_detail'] ?? '')) !== '') {
            $text .= "\n\n选中对象的定义：\n".$context['selection_detail'];
        }

        if (trim((string) ($context['forms_detail'] ?? '')) !== '') {
            $text .= "\n\n相关单子现在的样子（以这里为准，回答「有没有 / 能不能填」前先对照）：\n".$context['forms_detail'];
        }

        if (trim((string) ($context['verified_answer'] ?? '')) !== '') {
            $text .= "\n\n【他问的这几样平台能力，核实过的说法（以此为准：能做 / 做不到照这里说，入口名照抄，不要编别的入口，也不要说已经替他配好）】\n".$context['verified_answer'];
        }

        if (trim((string) ($context['publish_facts'] ?? '')) !== '') {
            $text .= "\n\n【发布的真实状态（说到发布时以此为准）】\n".$context['publish_facts'];
        }

        if (trim((string) ($context['history_text'] ?? '')) !== '') {
            $text .= "\n\n最近几轮对话：\n".$context['history_text'];
        }

        // 平台能做什么以教程资料库为准（C 组 PlatformFacts）：「能不能到期提醒」这类问题照资料库答，不凭印象
        $text .= "\n\n".PlatformFacts::block((string) ($context['instruction'] ?? ''));

        return $text."\n\n用户的问题：\n\"\"\"\n".($context['instruction'] ?? '')."\n\"\"\"";
    }

    /**
     * 桌上有方案时这句话是不是在表态。
     *
     * 整句都是同意的话 → accept；「同意 + 另外/还有……」→ accept，rest 是追加的那件事；
     * 「算了」「不要了」→ reject；其余 → null（当成对方案的意见）。
     *
     * @return array{verdict: 'accept'|'reject'|null, rest: string}
     */
    public static function answerToProposal(string $text, bool $lossCard = false): array
    {
        $text = trim($text);
        $compact = preg_replace('/[\s\p{P}\p{S}]+/u', '', $text) ?? '';

        if ($compact === '') {
            return ['verdict' => null, 'rest' => ''];
        }
        if (preg_match(self::REJECT_BODY, $compact) === 1) {
            return ['verdict' => 'reject', 'rest' => ''];
        }
        if (self::agrees($text) || ($lossCard && self::agreesToDelete($compact))) {
            return ['verdict' => 'accept', 'rest' => ''];
        }

        // 「可以就这么办吧，另外整改完了要有人去复查」：前面几段都是同意，后面以「另外 / 还有」开头的是另一件事
        $segments = array_values(array_filter(array_map('trim', preg_split('/[，,。；;！!\n]+/u', $text) ?: []), static fn (string $p): bool => $p !== ''));
        $agreed = 0;
        while ($agreed < count($segments) && self::agrees($segments[$agreed])) {
            $agreed++;
        }
        $rest = implode('，', array_slice($segments, $agreed));

        if ($agreed > 0 && $rest !== '' && preg_match(self::APPEND_LEAD, $rest) === 1) {
            return ['verdict' => 'accept', 'rest' => trim((string) preg_replace('/^(?:另外|还有|顺便|对了|此外|以及|并且|同时)[，,、\s]*/u', '', $rest))];
        }

        return ['verdict' => null, 'rest' => ''];
    }

    /** 桌上这张卡是不是在问「会丢掉这些，确定吗」 */
    private static function isLossCard(AiGenProposal $proposal): bool
    {
        $analysis = is_array($proposal->analysis_json) ? $proposal->analysis_json : [];

        return ($analysis['kind'] ?? null) === 'confirm_destructive'
            || (is_array($analysis['confirmed_losses'] ?? null) && $analysis['confirmed_losses'] !== []);
    }

    /**
     * 对着丢失卡说「删吧」「可以可以删吧」「都删了吧」「删掉删掉」：删的动作词去掉后，剩下的全是点头或语气词。
     * 「其他删」「把备注也删了」「状态留着其他删」剩下的有内容，不算，交给改进方案。
     */
    private static function agreesToDelete(string $compact): bool
    {
        $rest = preg_replace('/(?:删除?|去掉|弄掉|拿掉|砍掉|划掉)(?:掉|了|吧|啊|呀|啦)*/u', '', $compact) ?? $compact;

        if ($rest === $compact) {
            return false;
        }

        $rest = preg_replace('/^(?:那就?|就|都|全都?|全部|统统|直接|赶紧|快)+/u', '', $rest) ?? $rest;

        return $rest === '' || self::agrees($rest);
    }

    /** 这一段话整段都是在点头（「行吧先这样」「不是说行了吗你直接弄啊」） */
    private static function agrees(string $segment): bool
    {
        $said = preg_replace('/[\s\p{P}\p{S}]+/u', '', $segment) ?? '';
        $rest = preg_replace(self::NAGGING, '', $said, 1) ?? $said;

        if ($rest === '') {
            return $said !== '';
        }

        return preg_match(self::ACCEPT_BODY, $rest) === 1 && preg_match(self::ACCEPT_CORE, $rest) === 1;
    }

    /**
     * 先把方案落了，再办追加的那件事。追加的话按一句新话走意图分流（这时桌上已经没有方案了）。
     * 方案没落成时不接着办，免得在一个没对上的蓝图上继续改；在回复里告诉他那件事还没办。
     *
     * @param  array<string, mixed>  $accepted
     * @param  array<string, mixed>  $selection
     */
    private function thenFollowUp(AiGenSession $session, array $accepted, string $rest, array $selection, ?int $userId): array
    {
        if ($accepted['kind'] !== 'accepted') {
            $accepted['reply'] = trim($accepted['reply']."\n\n你后面说的「".mb_substr($rest, 0, 40)."」我还没动，等这一步处理好再说一次。");

            return $accepted;
        }

        try {
            $follow = $this->chat($session->refresh(), $rest, $selection, $userId);
        } catch (Throwable $e) {
            Log::warning('ai.chat.follow_up_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            $accepted['reply'] = trim($accepted['reply']."\n\n你后面说的「".mb_substr($rest, 0, 40)."」这次没办成，再说一次我接着改。");

            return $accepted;
        }

        return [
            'kind' => $follow['kind'],
            'status_hint' => $follow['status_hint'] ?? '',
            'intent' => ['kind' => 'accept_then_follow_up', 'source' => 'rules', 'follow_up' => $follow['intent'] ?? null],
            'reply' => trim($accepted['reply']."\n\n".($follow['reply'] ?? '')),
            'ops' => [...($accepted['ops'] ?? []), ...($follow['ops'] ?? [])],
            'notes' => [...($accepted['notes'] ?? []), ...($follow['notes'] ?? [])],
            'needs_clarification' => (bool) ($follow['needs_clarification'] ?? false),
            'resume_stage' => $follow['resume_stage'] ?? $accepted['resume_stage'],
            // 方案已经落了新版本：追加的那件事没再出版本时，前端也要按方案落的那版刷新
            'blueprint_id' => $follow['blueprint_id'] ?? $accepted['blueprint_id'],
            'version' => $follow['version'] ?? $accepted['version'],
            'proposal' => $follow['proposal'] ?? null,
            'action_id' => $follow['action_id'] ?? null,
            'rejected' => $accepted['rejected'] ?? [],
            'accepted' => $accepted,
        ];
    }

    /** 这句话里明说要先看方案、先别动（「先给我看方案」「先出个方案」「先别改，给我看看怎么改」） */
    public static function asksPlanFirst(string $text): bool
    {
        return preg_match('/先(?:给我|让我)?(?:看|出|列|拿)(?:一?下|个|一个|看)?(?:方案|改法|怎么改)|先别(?:直接)?改[^。；;]{0,8}(?:方案|看看)|出个方案(?:给我)?看看?/u', $text) === 1;
    }
}
