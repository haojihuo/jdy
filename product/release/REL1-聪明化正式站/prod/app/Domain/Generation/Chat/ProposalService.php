<?php

namespace App\Domain\Generation\Chat;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Modify\ModifyOps;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\Prompt\ProposalPrompt;
use App\Domain\Generation\SessionService;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;

/**
 * 方案的一生：生成 → （回答问题 / 口头改进 → 新版本）→ 同意执行 或 放弃。
 *
 * 方案生成不抢会话锁：它不改蓝图，用户在等方案时画布照常能看。只有「同意」那一步
 * 走 ModifyService 的锁与落地，和直接修改完全同一条路。
 */
class ProposalService
{
    public function __construct(
        private readonly GenerationRunner $runner,
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
        private readonly ModifyService $modify,
    ) {}

    public function pending(AiGenSession $session): ?AiGenProposal
    {
        return AiGenProposal::query()
            ->where('session_id', $session->id)
            ->where('status', AiGenProposal::STATUS_PENDING)
            ->latest('id')
            ->first();
    }

    /**
     * 第一版方案。
     *
     * @param  array<string, mixed>  $selection
     *
     * @throws GenerationFailedException
     */
    public function propose(AiGenSession $session, string $instruction, array $selection, ?int $userId): AiGenProposal
    {
        $this->assertStudio($session);

        return $this->generate($session, $instruction, $selection, $userId, null, [], '');
    }

    /**
     * 用户点选了问题的答案：带着答案重出一版，老版本标 superseded。
     *
     * @param  array<string, string>  $answers  questionId => 选项文本
     */
    public function answer(AiGenProposal $proposal, array $answers, ?int $userId): AiGenProposal
    {
        $this->assertPending($proposal);

        $merged = ($proposal->answers_json ?? []) + [];

        foreach ($answers as $id => $value) {
            $merged[(string) $id] = (string) $value;
        }

        $proposal->update(['answers_json' => $merged]);

        $session = $proposal->session;
        $selection = $proposal->selection_json ?? [];

        // 把答案记成对话里的一句话，刷新后能看到自己选了什么
        $this->sessions->recordUserSay($session, $session->stage, $this->answersAsSay($proposal->fresh(), $answers), $selection);

        return $this->generate($session, $proposal->instruction, $selection, $userId, $proposal->fresh(), $merged, '');
    }

    /** 用户在对话里对方案提了意见：带着意见重出一版 */
    public function refine(AiGenProposal $proposal, string $feedback, ?int $userId): AiGenProposal
    {
        $this->assertPending($proposal);

        $session = $proposal->session;
        $selection = $proposal->selection_json ?? [];

        $this->sessions->recordUserSay($session, $session->stage, $feedback, $selection);

        return $this->generate($session, $proposal->instruction, $selection, $userId, $proposal, $proposal->answers_json ?? [], $feedback);
    }

    /**
     * 同意：把方案里的 ops 应用到「此刻」的最新蓝图上并落版本。
     *
     * 方案生成和同意之间蓝图可能变过（用户顺手改了别的），所以这里重新试应用一次，
     * 过不了就把原因返回而不是硬写。
     *
     * @return array{proposal: AiGenProposal, record: \App\Models\AiGenBlueprint|null, reply: string, ops: array, notes: array, resume_stage: string|null, rejected: array<int, array>}
     */
    public function accept(AiGenProposal $proposal, ?int $userId): array
    {
        $this->assertPending($proposal);

        $session = $proposal->session;
        $this->assertStudio($session);

        $phase = $session->phaseOrDerived();

        if (! $phase->acceptsModify()) {
            throw StageConflictException::modifyNotAllowed($phase->label());
        }

        $current = $this->blueprints->latest($session);
        [$catalog, $flowCatalog] = $this->modify->catalogs($session);
        $selection = $proposal->selection_json ?? [];
        $ops = $proposal->ops_json ?? [];
        $summary = (string) ($proposal->plan_json['summary'] ?? '');

        $interpreted = $this->modify->interpret($current, [
            'reply' => $summary !== '' ? '已按方案执行：'.$summary : '已按方案执行。',
            'needs_clarification' => false,
            'ops' => $ops,
        ], $catalog, $flowCatalog, $selection, $this->modify->toolsFor($session));

        if (! $interpreted['validation']->passed() || $interpreted['value'] === null) {
            return [
                'proposal' => $proposal,
                'record' => null,
                'reply' => '方案里有几处和当前系统对不上，没有执行。你可以让我重新出一版。',
                'ops' => $ops,
                'notes' => [],
                'resume_stage' => null,
                'rejected' => array_map(static fn (ValidationIssue $i): array => $i->toArray(), $interpreted['validation']->errors()),
            ];
        }

        $entryStage = $session->stage;
        $session = $this->sessions->beginGeneration($session, $entryStage);

        try {
            $result = $this->modify->commit($session, $current, $interpreted['value'], $selection, $entryStage, $userId);
        } catch (\Throwable $e) {
            $this->sessions->failGeneration($session, $e->getMessage());

            throw $e;
        }

        $proposal->update([
            'status' => AiGenProposal::STATUS_ACCEPTED,
            'applied_blueprint_id' => $result['record']?->id,
        ]);

        return [
            'proposal' => $proposal->fresh(),
            'record' => $result['record'],
            'reply' => $result['reply'],
            'ops' => $result['ops'],
            'notes' => $result['notes'],
            'resume_stage' => $result['resume_stage'],
            'rejected' => [],
        ];
    }

    public function reject(AiGenProposal $proposal): AiGenProposal
    {
        $this->assertPending($proposal);

        $proposal->update(['status' => AiGenProposal::STATUS_REJECTED]);
        $this->sessions->recordMessage($proposal->session, $proposal->session->stage, 'system', '好的，这版方案先放下。想改什么随时说。');

        return $proposal->fresh();
    }

    // ---------- 内部 ----------

    /**
     * @param  array<string, mixed>  $selection
     * @param  array<string, string>  $answers
     */
    private function generate(
        AiGenSession $session,
        string $instruction,
        array $selection,
        ?int $userId,
        ?AiGenProposal $previous,
        array $answers,
        string $refinement,
    ): AiGenProposal {
        $current = $this->blueprints->latest($session);
        [$catalog, $flowCatalog] = $this->modify->catalogs($session);

        $tools = $this->modify->toolsFor($session);
        $context = $this->modify->context($session, $current, $instruction, $selection, $catalog, $flowCatalog, $tools);
        $context['previous_proposal_text'] = $previous ? $this->proposalText($previous) : '';
        $context['answers_text'] = $this->answersText($previous, $answers);
        $context['refinement'] = $refinement;

        $prompt = new ProposalPrompt;

        $outcome = $this->runner->run(
            $session,
            $session->stage,
            $prompt->system($context),
            $prompt->user($context),
            fn (array $json): array => $this->interpret($current, $json, $catalog, $flowCatalog, $selection, $answers, $tools),
            $prompt->options($context),
        );

        $value = $outcome['value'];

        if ($previous !== null) {
            $previous->update(['status' => AiGenProposal::STATUS_SUPERSEDED]);
        }

        $proposal = AiGenProposal::query()->create([
            'session_id' => $session->id,
            'version' => $previous ? $previous->version + 1 : 1,
            'status' => AiGenProposal::STATUS_PENDING,
            'instruction' => $instruction,
            'selection_json' => $selection === [] ? null : $selection,
            'analysis_json' => ['analysis' => $value['analysis'], 'assumptions' => $value['assumptions']],
            'plan_json' => $value['plan'],
            'ops_json' => $value['ops'],
            'questions_json' => $value['questions'],
            'answers_json' => $answers === [] ? null : $answers,
            'created_by' => $userId,
        ]);

        $message = $this->sessions->recordMessage($session, $session->stage, 'system', $value['analysis']);
        $message->update(['proposal_id' => $proposal->id, 'selection_json' => $selection === [] ? null : $selection]);

        return $proposal;
    }

    /**
     * 校验方案形状，并把 ops 在当前蓝图上试应用一遍 —— 出不了手的方案不如不出。
     *
     * @param  array<string, string>  $answers
     * @return array{value: array|null, validation: ValidationResult}
     */
    private function interpret(Blueprint $current, array $json, $catalog, $flowCatalog, array $selection, array $answers, array $tools = []): array
    {
        $validation = new ValidationResult;

        $analysis = trim((string) ($json['analysis'] ?? ''));

        if ($analysis === '') {
            $validation->add(ValidationIssue::error('proposal.analysis_missing', 'analysis 不能为空。', 'analysis', '用两三句话写清你对用户这句话的理解。'));
        }

        $plan = is_array($json['plan'] ?? null) ? $json['plan'] : [];
        $items = is_array($plan['items'] ?? null) ? array_values(array_filter($plan['items'], 'is_array')) : [];

        if ($items === []) {
            $validation->add(ValidationIssue::error('proposal.plan_empty', 'plan.items 不能为空。', 'plan.items', '至少列出一处具体改动。'));
        }

        $questions = $this->normalizeQuestions($json['questions'] ?? [], $answers, $validation);

        $ops = is_array($json['ops'] ?? null) ? array_values(array_filter($json['ops'], 'is_array')) : [];

        if ($ops === []) {
            $validation->add(ValidationIssue::error('proposal.ops_empty', 'ops 不能为空。', 'ops', '按推荐答案把方案落成操作集；方案不能只停留在文字上。'));
        }

        if (! $validation->passed()) {
            return ['value' => null, 'validation' => $validation];
        }

        $shape = ModifyOps::validateShape(['reply' => $analysis, 'needs_clarification' => false, 'ops' => $ops]);

        if (! $shape->passed()) {
            return ['value' => null, 'validation' => $shape];
        }

        // 试应用：选区边界、字段类型、版式 code 都在这里过一遍，被驳回就回灌重出
        $dry = $this->modify->interpret($current, ['reply' => $analysis, 'needs_clarification' => false, 'ops' => $ops], $catalog, $flowCatalog, $selection, $tools);

        if (! $dry['validation']->passed()) {
            return ['value' => null, 'validation' => $dry['validation']];
        }

        $assumptions = array_values(array_filter(array_map(
            static fn ($a): string => trim((string) (is_array($a) ? ($a['text'] ?? '') : $a)),
            is_array($json['assumptions'] ?? null) ? $json['assumptions'] : [],
        )));

        return [
            'value' => [
                'analysis' => $analysis,
                'assumptions' => $assumptions,
                'questions' => $questions,
                'plan' => [
                    'summary' => trim((string) ($plan['summary'] ?? '')),
                    'items' => array_map(static fn (array $i): array => [
                        'title' => trim((string) ($i['title'] ?? '')),
                        'detail' => trim((string) ($i['detail'] ?? '')),
                    ], $items),
                ],
                'ops' => $ops,
            ],
            'validation' => $validation,
        ];
    }

    /** @param array<string, string> $answers */
    private function normalizeQuestions(mixed $raw, array $answers, ValidationResult $validation): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];

        foreach (array_values($raw) as $i => $q) {
            if (! is_array($q)) {
                continue;
            }

            $text = trim((string) ($q['text'] ?? ''));

            if ($text === '') {
                continue;
            }

            $id = trim((string) ($q['id'] ?? '')) ?: 'q'.($i + 1);

            // 用户答过的不许再问；模型爱重复问，这里直接丢掉
            if (array_key_exists($id, $answers)) {
                continue;
            }

            $options = array_values(array_filter(array_map(
                static fn ($o): string => trim((string) (is_array($o) ? ($o['text'] ?? $o['label'] ?? '') : $o)),
                is_array($q['options'] ?? null) ? $q['options'] : [],
            )));

            if (count($options) < 2) {
                $validation->add(ValidationIssue::error('proposal.question_options', "问题「{$text}」至少要给 2 个选项。", "questions.{$i}.options", '每个问题给 2~4 个可点选的选项。'));
            }

            $recommended = trim((string) ($q['recommended'] ?? ''));

            if ($recommended === '' || ! in_array($recommended, $options, true)) {
                $recommended = $options[0] ?? '';
            }

            $out[] = ['id' => $id, 'text' => $text, 'options' => $options, 'recommended' => $recommended];

            if (count($out) >= 3) {
                break;
            }
        }

        return $out;
    }

    private function proposalText(AiGenProposal $proposal): string
    {
        $lines = ['分析：'.($proposal->analysis_json['analysis'] ?? '')];

        foreach ($proposal->plan_json['items'] ?? [] as $item) {
            $lines[] = '- '.($item['title'] ?? '').'：'.($item['detail'] ?? '');
        }

        foreach ($proposal->questions_json ?? [] as $q) {
            $lines[] = '问：'.($q['text'] ?? '').'（选项：'.implode(' / ', $q['options'] ?? []).'）';
        }

        return implode("\n", $lines);
    }

    /** @param array<string, string> $answers */
    private function answersText(?AiGenProposal $previous, array $answers): string
    {
        if ($answers === [] || $previous === null) {
            return '';
        }

        $byId = [];

        foreach ($previous->questions_json ?? [] as $q) {
            $byId[(string) ($q['id'] ?? '')] = (string) ($q['text'] ?? '');
        }

        $lines = [];

        foreach ($answers as $id => $value) {
            $lines[] = '- '.($byId[$id] ?? $id).' → '.$value;
        }

        return implode("\n", $lines);
    }

    /** @param array<string, string> $answers */
    private function answersAsSay(AiGenProposal $proposal, array $answers): string
    {
        $byId = [];

        foreach ($proposal->questions_json ?? [] as $q) {
            $byId[(string) ($q['id'] ?? '')] = (string) ($q['text'] ?? '');
        }

        $parts = [];

        foreach ($answers as $id => $value) {
            $parts[] = ($byId[$id] ?? '').'：'.$value;
        }

        return implode('；', $parts);
    }

    private function assertStudio(AiGenSession $session): void
    {
        if (! $session->isStudio()) {
            throw StageConflictException::studioOnly();
        }
    }

    private function assertPending(AiGenProposal $proposal): void
    {
        if (! $proposal->isPending()) {
            throw new StageConflictException('这份方案已经'.match ($proposal->status) {
                AiGenProposal::STATUS_ACCEPTED => '执行过了',
                AiGenProposal::STATUS_SUPERSEDED => '被新版本替代',
                default => '放弃了',
            }.'，请看最新的那份。', 409);
        }
    }
}
