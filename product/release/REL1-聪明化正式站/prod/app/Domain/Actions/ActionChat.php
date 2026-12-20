<?php

namespace App\Domain\Actions;

use App\Domain\Actions\Data\DemoGate;
use App\Domain\Actions\Data\PublishedForms;
use App\Domain\Actions\Data\RecordPlanner;
use App\Domain\Actions\Planning\MemoryPlanner;
use App\Domain\Actions\Planning\RulePlanner;
use App\Models\AiGenSession;

/**
 * 对话里「管规则、管数据、管记忆」的入口：听懂 → 核对 → 落一张待确认的卡。
 *
 * 这里永远不执行。返回 action 时由前端画确认卡，人点了「确认执行」才走 ActionService::confirm。
 */
class ActionChat
{
    public const CONFIRM_BY_CLICK = '请点卡片上的「确认执行」，我不会只凭一句话就动手。不想做的话点「取消」就行。';

    public function __construct(
        private readonly ActionService $actions,
        private readonly RulePlanner $rules,
        private readonly MemoryPlanner $memories,
        private readonly RecordPlanner $records,
        private readonly PublishedForms $forms,
        private readonly DemoGate $demo,
    ) {}

    /** @return array{kind: string, reply: string, action: ?PendingAction, private_to?: int} kind: action | clarify | question */
    public function handle(string $topic, AiGenSession $session, string $text, ?int $userId, string $history): array
    {
        try {
            if ((int) $userId <= 0) {
                throw new ActionRefused('没有认出是谁在操作，请重新登录后再试。');
            }
            $draft = match ($topic) {
                'rule' => $this->rules->plan($session, (int) $userId, $text, $history),
                'memory' => $this->memories->plan($session, (int) $userId, $text, $history),
                default => $this->data($session, (int) $userId, $text, $history),
            };
            if (is_string($draft)) {
                // 只有查业务数据会返回文字。规则、记忆不涉及数据权限
                return ['kind' => 'question', 'reply' => $draft, 'action' => null] + ($topic === 'data' ? ['private_to' => (int) $userId] : []);
            }
            $action = $this->actions->propose($session, (int) $userId, $draft);

            return [
                'kind' => 'action',
                'reply' => $draft->title.'。请核对下面的内容再点「确认执行」，'.ActionService::TTL_MINUTES.' 分钟内有效。',
                'action' => $action,
            ];
        } catch (ActionRefused $e) {
            return ['kind' => $e->clarify ? 'clarify' : 'question', 'reply' => $e->getMessage(), 'action' => null];
        }
    }

    private function data(AiGenSession $session, int $userId, string $text, string $history): ActionDraft|string
    {
        // 先看清楚能不能做，再花模型的钱
        $this->records->assertNotDelegated();
        if (! $this->forms->published($session)) {
            throw new ActionRefused('这套系统还没有发布，里面还没有业务数据。请先发布，再让我新增、修改数据或生成演示数据。如果你是想改表单里的字段或选项，请说明是哪张表单的哪个字段。');
        }
        $spec = $this->records->understand($session, $text, $history);

        return match ($spec['op'] ?? '') {
            'demo_seed' => $this->seed($session),
            'demo_clear' => $this->clear($session),
            default => $this->records->plan($session, $userId, $spec, $text),
        };
    }

    private function seed(AiGenSession $session): ActionDraft
    {
        $live = $this->demo->check($session)['live'];
        if ($live > 0) {
            throw new ActionRefused("这套系统里已经有 {$live} 条演示数据了。想换一批的话，先跟我说「清除演示数据」，清完再生成。");
        }

        return new ActionDraft(
            PendingAction::DEMO_SEED, '生成一批演示数据', '往这套系统的各张表单里填一批演示用的数据，方便试用和给人看效果。', [],
            notes: ['会用到 AI 算力，一般要几分钟。', '演示数据和真实数据放在同一个系统里；不想要时可以一键清除，只会删演示数据。', '演示数据也会出现在报表和看板里。'],
        );
    }

    private function clear(AiGenSession $session): ActionDraft
    {
        $live = $this->demo->check($session)['live'];
        if ($live <= 0) {
            throw new ActionRefused('这套系统里没有演示数据，不用清除。人工录入的数据不算演示数据，要删的话请说明是哪些记录。');
        }

        return new ActionDraft(
            PendingAction::DEMO_CLEAR, "清除 {$live} 条演示数据", '删除之前由系统生成的演示数据，人工录入的真实数据不会动。', [],
            total: $live, notes: ['只删系统记录在册的演示数据；内容对不上的会留下并告诉你。'], risk: ActionDraft::RISK_DANGER,
        );
    }
}
