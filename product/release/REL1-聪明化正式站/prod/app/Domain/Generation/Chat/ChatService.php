<?php

namespace App\Domain\Generation\Chat;

use App\Domain\Actions\ActionChat;
use App\Domain\Actions\ActionService;
use App\Domain\Actions\Data\PublishedForms;
use App\Domain\Actions\PendingAction;
use App\Domain\Expert\SessionExpert;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\SessionService;
use App\Domain\Memory\MemoryPrompt;
use App\Infrastructure\Llm\ModelGateway;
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
    /** 「同意」类口头表达：有待定方案时说这些就等于点了按钮 */
    private const ACCEPT_WORDS = ['同意', '可以', '就这样', '就这么办', '开始吧', '执行吧', '没问题', '好的开始', 'ok', 'OK', '行'];

    /** 有待确认的操作时，说这些话等于想让它执行 —— 只提醒去点卡片，不执行 */
    private const CONFIRM_PATTERN = '/^(我|请|那就|就|都|全部|好的?|嗯+|行|可以|没问题|没错|对的?|ok|同意|确认|确定|执行|开始|删除?|改|提交|这样|这么办|办|做|吧|了|的|啦|呀|啊)+$/iu';

    private const CONFIRM_CORE = '/好|行|可以|没问题|没错|对|ok|同意|确认|确定|执行|开始|就这样|就这么办/iu';

    private const REJECT_WORDS = ['算了', '不要了', '先不改', '取消', '放弃', '不用了'];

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

        $intent = $this->router->route($session, $context);

        Log::info('ai.chat.routed', ['session_id' => $session->id, 'intent' => $intent->toArray()]);

        if ($intent->isAction()) {
            return $this->action($session, $text, $selection, $userId, $intent, (string) ($context['history_text'] ?? ''));
        }

        if (in_array($intent->kind, [Intent::QUICK_EDIT, Intent::PROPOSAL], true)) {
            // 说到了新领域（「再把安全生产加进来」）时先把对应专家请进来；没提到就不多调模型，失败也不影响修改
            $this->experts->expandFor($session, $text);
        }

        return match ($intent->kind) {
            Intent::QUICK_EDIT => $this->quickEdit($session, $text, $selection, $userId, $intent),
            Intent::PROPOSAL => $this->propose($session, $text, $selection, $userId, $intent),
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

        return [
            'kind' => $result['needs_clarification'] ? 'clarify' : 'edit',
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

        $proposal = $this->proposals->propose($session, $text, $selection, $userId);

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

    private function clarify(AiGenSession $session, string $text, array $selection, Intent $intent): array
    {
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
        $reply = $intent->reply !== '' ? $intent->reply : '这句话我还不确定要改哪里，能说得具体一点吗？';
        $this->sessions->recordMessage($session, $session->stage, 'system', $reply);

        return [
            'kind' => 'clarify',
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

    /**
     * 回答关于这套系统的问题。不改任何东西，所以不走 runner 的校验回灌，一次往返就够。
     */
    private function answerQuestion(AiGenSession $session, string $text, array $selection, array $context, Intent $intent): array
    {
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);

        $reply = '';

        if ($this->client->isConfigured()) {
            try {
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

        if ($reply === '') {
            $reply = '这个问题我暂时答不上来。你可以点开右边对应的表单或审批流看一下，或者直接告诉我想怎么改。';
        }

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
     * 口头的「同意」「算了」直接当按钮；其余一律当成对方案的意见去改进。
     * 不在这里重新跑意图分类：用户看着方案说话，十有八九说的就是方案。
     */
    private function chatWithPendingProposal(AiGenSession $session, AiGenProposal $pending, string $text, array $selection, ?int $userId): array
    {
        $trimmed = trim($text);
        $short = mb_strlen($trimmed) <= 8;

        if ($short && $this->matchesAny($trimmed, self::ACCEPT_WORDS)) {
            $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
            $result = $this->proposals->accept($pending, $userId);

            return $this->acceptedPayload($result);
        }

        if ($short && $this->matchesAny($trimmed, self::REJECT_WORDS)) {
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

        $proposal = $this->proposals->refine($pending, $text, $userId);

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
        ];
    }

    private function answerSystemPrompt(array $context): string
    {
        $persona = trim((string) ($context['persona'] ?? ''));
        $intro = $persona !== '' ? $persona : '你是一位企业信息化实施顾问。';

        return $intro."\n\n用户正在和你一起搭建一套管理系统，他问了一个问题。根据给你的系统目录和选中对象的定义如实回答，"
            ."不知道就说不知道；不要建议他做没问的改动；用对老板说话的口吻，不出现 key、id 这类技术词。\n"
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

        if (trim((string) ($context['history_text'] ?? '')) !== '') {
            $text .= "\n\n最近几轮对话：\n".$context['history_text'];
        }

        return $text."\n\n用户的问题：\n\"\"\"\n".($context['instruction'] ?? '')."\n\"\"\"";
    }

    /** @param array<int, string> $words */
    private function matchesAny(string $text, array $words): bool
    {
        $normalized = rtrim($text, '。！!，,～~ ');

        foreach ($words as $word) {
            // 后面只能跟语气词：「行政部也要审批」「可以再加一张表」「取消必填」都不是在回应方案
            if (str_starts_with($normalized, $word)
                && preg_match('/^(?:吧|了|的|啦|呀|啊|哦|嗯|好|就|按|照|这样|这个|方案|来|做|办|改|执行|开始|[\s\p{P}])*$/u', mb_substr($normalized, mb_strlen($word))) === 1) {
                return true;
            }
        }

        return false;
    }
}
