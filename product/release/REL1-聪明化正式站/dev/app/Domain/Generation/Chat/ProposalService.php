<?php

namespace App\Domain\Generation\Chat;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Modify\CapabilityGaps;
use App\Domain\Generation\Modify\ChangeDiff;
use App\Domain\Generation\Modify\ChangeGuard;
use App\Domain\Generation\Modify\ExecutionReport;
use App\Domain\Generation\Modify\ModifyHonesty;
use App\Domain\Generation\Modify\FieldLocator;
use App\Domain\Generation\Modify\LastChange;
use App\Domain\Generation\Modify\ModifyOps;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\Modify\RequirementLocks;
use App\Domain\Generation\Plan\EditMode;
use App\Domain\Generation\Plan\PlanService;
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
        private readonly PlanService $plans,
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
    public function accept(AiGenProposal $proposal, ?int $userId, ?string $previewHash = null): array
    {
        // 被新一版取代的方案点「就这样做」：计划模式下按契约 43 · 5.1 回 accept_failed + plan.expired（HTTP 200）
        // 和一句白话，不再抛 409（试用 L4）。没有计划（开关关着、确认卡）时照旧 409
        if ($proposal->status === AiGenProposal::STATUS_SUPERSEDED && ($blocked = $this->plans->blockAccept($proposal, $previewHash)) !== null) {
            return $blocked;
        }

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

        // 回复不再念方案摘要：落地后按实际改动重写（ExecutionReport）
        $interpreted = $this->modify->interpret($current, [
            'reply' => '',
            'needs_clarification' => false,
            'ops' => $ops,
        ], $catalog, $flowCatalog, $selection, $this->modify->toolsFor($session));

        if (! $interpreted['validation']->passed() || $interpreted['value'] === null) {
            $reasons = array_slice(array_map(static fn (ValidationIssue $i): string => $i->message, $interpreted['validation']->errors()), 0, 3);
            $reply = '方案里有几处和当前系统对不上，这次一处都没有改，系统还是原来的样子。'
                .($reasons === [] ? '' : "\n- ".implode("\n- ", $reasons))
                ."\n你可以让我重新出一版。";
            $this->sessions->recordMessage($session, $session->stage, 'system', $reply);

            return [
                'proposal' => $proposal,
                'record' => null,
                'reply' => $reply,
                'ops' => $ops,
                'notes' => [],
                'resume_stage' => null,
                'rejected' => array_map(static fn (ValidationIssue $i): array => $i->toArray(), $interpreted['validation']->errors()),
            ];
        }

        $value = $interpreted['value'];
        $after = $value['patched']['blueprint'];
        $diff = ChangeDiff::between($current, $after, $catalog)->fallbackTo($value['patched']['notes'], $value['patched']['applied']);

        // 契约 43 · 5.1 / D3-3：计划过期、还有会失效项没处理、原型和现在对不上 → 不落版本，回一句话。
        // 按钮和口头「可以」都走这里；返回和失败分支同形，另带 focus_form / preview_hash
        if (($blocked = $this->plans->blockAccept($proposal, $previewHash)) !== null) {
            return $blocked;
        }
        $locks = RequirementLocks::load($session);
        // 出卡时判断「点没点名」用的那段原话（含后来的意见、答过的题）；老方案没存就按原话 + 答案
        $said = $this->saidText($proposal);
        $guard = ChangeGuard::inspect($current, $after, $diff, $locks, $said, $catalog, $selection);
        $acknowledged = is_array($proposal->analysis_json['confirmed_losses'] ?? null) ? $proposal->analysis_json['confirmed_losses'] : [];
        $fingerprint = ChangeGuard::changeFingerprint($diff, $locks, $current, $after, $catalog);
        // 同意的就是这张卡：卡上记的改动指纹和此刻要落的一样，卡上列过的、没列的（用户点了名的）都已经确认过
        $sameChange = ($proposal->analysis_json['change_fp'] ?? null) === $fingerprint;
        $unconfirmed = $sameChange ? [] : ChangeGuard::unacknowledged($guard['losses'], $acknowledged);

        // 有没跟用户说过的丢失（方案出完之后系统又变过，或者老方案没列）：先不执行，列出来再问一次
        if ($unconfirmed !== []) {
            $text = ChangeGuard::confirmText($guard['losses'], $diff, $after);
            // 这一次列给他看的就是现在这次改动：记下指纹，他回「可以」/ 点同意就按这张卡执行，不会再对不上
            $proposal->update(['analysis_json' => array_replace($proposal->analysis_json ?? [], [
                'confirmed_losses' => ChangeGuard::fingerprints($guard['losses']),
                'change_fp' => $fingerprint,
                'said' => $said,
            ])]);
            $message = $this->sessions->recordMessage($session, $session->stage, 'system', $text);
            $message->update(['proposal_id' => $proposal->id]);

            return [
                'proposal' => $proposal->fresh(),
                'record' => null,
                'reply' => $text,
                'ops' => $ops,
                'notes' => [],
                'resume_stage' => null,
                'rejected' => [['code' => 'modify.needs_confirm', 'message' => '这样改会丢掉一些东西，需要先确认。', 'severity' => 'error']],
            ];
        }

        $planItems = is_array($proposal->plan_json['items'] ?? null) ? $proposal->plan_json['items'] : [];
        $report = ExecutionReport::build($current, $after, $diff, $said."\n".$summary, $planItems, [], $guard['overridden'], '', (string) ($value['program_notes'] ?? ''));
        // 复测 D4 · N2 / N3 / N7：配色做不到、顺带加的必填项、公式项改名名不副实、公式项改成只能看——执行后也照实说，并进对账。
        // 用客户自己的话（$said），不拼方案摘要：摘要里模型写的「必填」不算客户说过
        $review = ModifyHonesty::review($current, $after, $diff, $said, $selection, is_array($value['patched']['notes'] ?? null) ? $value['patched']['notes'] : []);
        $report['reply'] = ModifyHonesty::withLines($report['reply'], $review['unmet'], $review['info']);
        $report['audit']['unmet'] = array_values(array_unique([...$report['audit']['unmet'], ...$review['unmet']]));
        // 契约 43 · 6 / D3-4：「和原型对账」插在撤回提示之前（前后留空行），结果写进 audit.plan
        $report = $this->plans->reconcile($proposal, $current, $after, $diff, $report);
        $value['reply'] = $report['reply'];

        $entryStage = $session->stage;
        $session = $this->sessions->beginGeneration($session, $entryStage);

        try {
            $result = $this->modify->commit($session, $current, $value, $selection, $entryStage, $userId,
                $this->modify->changePayload($locks, $diff, $after, $said, $report['audit']));
        } catch (\Throwable $e) {
            $this->sessions->failGeneration($session, $e->getMessage());

            throw $e;
        }

        $proposal->update([
            'status' => AiGenProposal::STATUS_ACCEPTED,
            'applied_blueprint_id' => $result['record']?->id,
        ]);
        // D3-4：计划标 confirmed（幂等）
        $this->plans->confirm($proposal, $result['record'], $userId);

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
        // D3-5：计划标 abandoned（幂等）
        $this->plans->abandon($proposal);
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
        $locks = RequirementLocks::load($session);

        $tools = $this->modify->toolsFor($session);
        $context = $this->modify->context($session, $current, $instruction, $selection, $catalog, $flowCatalog, $tools);
        $context['previous_proposal_text'] = $previous ? $this->proposalText($previous) : '';
        $context['answers_text'] = $this->answersText($previous, $answers);
        $context['refinement'] = $refinement;
        // 契约 43 · 9.2 / D3-2：单据之间谁用了谁。键名用 plan_reference_text，不能用 reference_text
        // （那是 ModifyService::context() 已有的附件 / 硬要求段，会被覆盖）
        $context['plan_reference_text'] = $this->plans->referenceText($current);

        $prompt = new ProposalPrompt;

        $outcome = $this->runner->run(
            $session,
            $session->stage,
            $prompt->system($context),
            $prompt->user($context),
            // R2：原话（这次 + 补充意见）给试应用的兜底用：要了「X 完了自动生成 Y」模型却没给 set_doc_rule 时程序补一条
            // 复测 M4：客户说过不要审批，模型却新建要审批的确认单凑自动出单 → 改回草稿生成规则（NoApprovalWish）
            fn (array $json): array => $this->interpret($current, \App\Domain\Generation\Modify\NoApprovalWish::hold(
                $current,
                (string) $session->intent_text."\n".(string) ($previous?->analysis_json['said'] ?? ''),
                trim($instruction."\n".$refinement),
                $answers,
                $json,
            ) + ['__doc_said' => trim($instruction."\n".$refinement)], $catalog, $flowCatalog, $selection, $answers, $tools),
            $prompt->options($context),
        );

        $value = $outcome['value'];

        // 模型如实说「这件事一处都改不了」（nothing_doable + analysis 写清原因）：当普通回答记一条，不出方案卡、
        // 不当失败。上一版方案（如果有）原样留在桌上（会话 35：plan 和 ops 都空一律驳回，三轮后只剩「AI 试了几次都没做对」）
        if (($value['nothing_doable'] ?? false) === true) {
            $reply = self::nothingDoableReply(
                FieldLocator::scrubReply((string) $value['analysis'], $current, trim($instruction.' '.$refinement)),
                trim($instruction."\n".$refinement),
                $current,
            );
            $this->sessions->recordMessage($session, $session->stage, 'system', $reply);

            throw new NothingDoable($reply);
        }

        // 方案卡上就说清楚：同意之后会丢掉什么、哪几条落不了地。不等同意完再让用户发现。
        // 判断「点没点名」用的是用户到这一版为止说过的全部原话（第一句 + 之前的意见 + 这次的意见 + 答过的题），
        // 存在方案上，同意时用同一段，免得出卡和同意时比对的话不一样（狠测 P4）
        $said = $this->collectSaid($instruction, $previous, $answers, $refinement);
        // 他看着上一张卡说「其他删」「删吧」：上一张卡列过的丢失，这次不用再问一遍
        $carried = $previous !== null && ChangeGuard::asksToDelete($refinement) && is_array($previous->analysis_json['confirmed_losses'] ?? null)
            ? $previous->analysis_json['confirmed_losses']
            : [];
        $disclosure = $this->disclose($current, $value, $locks, $said, $catalog, $carried, $selection);
        // 方案卡也不许向客户要编号：技术编号换成业务名，「告诉我编号」换成按名字点选（D1 护栏，方案流补上）
        $analysis = FieldLocator::scrubReply($value['analysis'], $current, trim($instruction.' '.$refinement));
        // 狠测 M5：客户没提定时 / 推送，不说「每月自动推送做不到」
        $analysis = CapabilityGaps::withoutUnaskedPush($analysis, $said);
        $value['analysis'] = trim(($previous === null ? LastChange::acknowledge($session, $instruction)."\n" : '').self::withoutDisclosure($analysis).$disclosure['text']);

        if ($previous !== null) {
            $previous->update(['status' => AiGenProposal::STATUS_SUPERSEDED]);
        }

        $proposal = AiGenProposal::query()->create([
            'session_id' => $session->id,
            'version' => $previous ? $previous->version + 1 : 1,
            'status' => AiGenProposal::STATUS_PENDING,
            'instruction' => $instruction,
            'selection_json' => $selection === [] ? null : $selection,
            'analysis_json' => [
                'analysis' => $value['analysis'],
                'assumptions' => $value['assumptions'],
                'confirmed_losses' => $disclosure['fingerprints'],
                // 卡片自己的稳定标识：同意时按「这张卡 + 这次改动」认，不再拿原话重新算
                'change_fp' => $disclosure['change_fp'],
                'said' => $said,
                // 他对着丢失卡说了「其他删」，这一版要丢的都已经确认过：ChatService 直接执行，不再出一张卡等他说「行」
                'ready' => $previous !== null && $carried !== [] && $disclosure['pending'] === [] && $value['questions'] === [],
            ],
            'plan_json' => $value['plan'],
            'ops_json' => $value['ops'],
            'questions_json' => $value['questions'],
            'answers_json' => $answers === [] ? null : $answers,
            'created_by' => $userId,
        ]);

        // 契约 43 · D3-2：方案落库就存计划（失败只记日志，不影响方案本身；读原型时 ensure() 会补建）
        $plan = $this->plans->capture($session, $proposal, $current, ($value['preview'] ?? null) instanceof Blueprint ? $value['preview'] : null, $previous);

        // 复测 N3：先看方案时客户对着原型看「丢失清单」，回复里「同意后会丢掉这些」照清单说，两处不许一个 1 项一个 3 项
        if ($plan !== null && EditMode::effective($session) === EditMode::PLAN && is_array($plan->preview_json['losses'] ?? null)) {
            $aligned = self::withLosses($value['analysis'], array_values(array_filter($plan->preview_json['losses'], 'is_string')));
            if ($aligned !== $value['analysis']) {
                $value['analysis'] = $aligned;
                $proposal->update(['analysis_json' => ['analysis' => $aligned] + $proposal->analysis_json]);
            }
        }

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
        $rawOps = is_array($json['ops'] ?? null) ? array_values(array_filter($json['ops'], 'is_array')) : [];

        // 约定的出口：这句话里没有一处能落成操作（只要配色、图表样式、定时推送……），模型如实说做不到。
        // 只认显式的 nothing_doable=true 且 analysis 写了原因、ops 为空；其余空输出照旧驳回
        if (($json['nothing_doable'] ?? false) === true && $analysis !== '' && $rawOps === []) {
            return ['value' => ['nothing_doable' => true, 'analysis' => $analysis], 'validation' => $validation];
        }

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
        $dry = $this->modify->interpret($current, ['reply' => $analysis, 'needs_clarification' => false, 'ops' => $ops, '__doc_said' => (string) ($json['__doc_said'] ?? '')], $catalog, $flowCatalog, $selection, $tools);
        $preview = $dry['value']['patched']['blueprint'] ?? null;

        if (! $dry['validation']->passed()) {
            return ['value' => null, 'validation' => $dry['validation']];
        }

        // W3：修正轮原样重复时，试应用会先落能落的、拿掉卡住的那几条（ModifyService::interpret 的 dropped_ops），
        // 方案里也不再带它们，卡上照实说哪几处没做成
        if (($dry['value']['dropped_ops'] ?? []) !== []) {
            $ops = array_values(array_diff_key($ops, array_flip($dry['value']['dropped_ops'])));
        }

        // R2：试应用按原话补上的 set_doc_rule（模型漏了）也进方案，同意时照样落
        $docOps = array_values(array_filter(array_slice(is_array($dry['value']['ops'] ?? null) ? $dry['value']['ops'] : [], count($rawOps)), static fn ($o): bool => is_array($o) && ($o['op'] ?? '') === 'set_doc_rule'));
        if ($docOps !== []) {
            $ops = [...$ops, ...$docOps];
        }

        if (($dry['value']['held'] ?? []) !== []) {
            $analysis = trim($analysis."\n\n这几处没做成（连着两次都卡在这里，先停下没再多花点数）：\n- ".implode("\n- ", $dry['value']['held']));
        }

        if (($dry['value']['needs_clarification'] ?? false) === true && ($dry['value']['held'] ?? []) !== []) {
            return ['value' => ['nothing_doable' => true, 'analysis' => (string) $dry['value']['reply']], 'validation' => $validation];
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
                'preview' => $preview,
                // 同意时重算改动指纹要用同一套兜底（ChangeDiff::fallbackTo），出卡时也带上
                'preview_notes' => $dry['value']['patched']['notes'] ?? [],
                'preview_applied' => (int) ($dry['value']['patched']['applied'] ?? 0),
            ],
            'validation' => $validation,
        ];
    }

    /**
     * 方案卡上要多说的两件事：同意后会丢掉什么（破坏性改动、推翻前面定下来的），
     * 以及方案里写了但操作里没有、或者平台做不到的那几条。
     *
     * @return array{text: string, fingerprints: list<string>}
     */
    private function disclose(Blueprint $current, array $value, RequirementLocks $locks, string $said, $catalog, array $carried = [], array $selection = []): array
    {
        $preview = $value['preview'] ?? null;

        if (! $preview instanceof Blueprint) {
            return ['text' => '', 'fingerprints' => [], 'pending' => [], 'change_fp' => null];
        }

        $diff = ChangeDiff::between($current, $preview, $catalog)->fallbackTo($value['preview_notes'] ?? [], (int) ($value['preview_applied'] ?? 0));
        $guard = ChangeGuard::inspect($current, $preview, $diff, $locks, $said, $catalog, $selection);
        // 上一张卡已经列过、他也说了删的，不再列；没有要丢的就不出丢失清单（不许出现空标题）
        $pending = ChangeGuard::unacknowledged($guard['losses'], $carried);
        $parts = [];

        if ($pending !== []) {
            $parts[] = "注意，同意后会丢掉这些：\n".implode("\n", array_map(static fn (string $l, int $i): string => ($i + 1).'. '.$l, $pending, array_keys($pending)));
        }

        $unmet = [];
        $planText = implode("\n", array_map(static fn (array $i): string => $i['title'].'：'.$i['detail'], $value['plan']['items']));
        $gaps = CapabilityGaps::unmet($said."\n".$value['plan']['summary'], $diff, $preview);
        $gapKinds = array_column($gaps, 'kind');

        foreach ($value['plan']['items'] as $item) {
            $text = trim($item['title'].' '.$item['detail']);

            if ($text !== '' && ! ExecutionReport::covered($text, $diff, $preview) && array_intersect(CapabilityGaps::requested($text), $gapKinds) === []) {
                $unmet[] = '「'.$item['title'].'」这条同意后也不会生效（没有对应的改动）。';
            }
        }

        foreach (ExecutionReport::orderMismatches($said."\n".$planText, $diff, $preview) as $line) {
            $unmet[] = $line;
        }

        foreach ($gaps as $gap) {
            $unmet[] = $gap['text'];
        }

        // W1：方案里已经动了看板（换主题、换图……）就不再补「怎么改看板」那段
        $boardsTouched = array_filter($diff->items, static fn (array $i): bool => str_starts_with((string) $i['kind'], 'dashboard_')) !== [];

        if (self::asksForStyling($said) && ! $boardsTouched) {
            $unmet[] = self::STYLING_NOTE;
        }

        if ($unmet !== []) {
            $parts[] = "先说清楚，下面这些做不到或者这版方案里没有：\n- ".implode("\n- ", $unmet);
        }

        // 狠测 K3：「就三样」—— 同组还剩没点到的品类表，问一句要不要一起去掉
        $only = \App\Domain\Generation\Modify\OnlyThese::line(\App\Domain\Generation\Modify\OnlyThese::leftovers($said, $preview));
        if ($only !== '') {
            $parts[] = $only;
        }

        return [
            'text' => $parts === [] ? '' : "\n\n".implode("\n\n", $parts),
            'fingerprints' => ChangeGuard::fingerprints($guard['losses']),
            'pending' => $pending,
            'change_fp' => ChangeGuard::changeFingerprint($diff, $locks, $current, $preview, $catalog),
        ];
    }

    /** 对着丢失卡说了「其他删」，这一版已经不用再确认：对话入口直接执行 */
    public static function readyToRun(AiGenProposal $proposal): bool
    {
        return $proposal->isPending() && ($proposal->analysis_json['ready'] ?? false) === true;
    }

    /**
     * 用户自己说过的话：原话 + 答过的题。判断「点名要改」只认用户的话，不认模型写的方案。
     * 出卡时存下的那段优先（含之后每一轮的意见），同意时和出卡时比对的是同一段话。
     */
    private function saidText(AiGenProposal $proposal): string
    {
        $stored = $proposal->analysis_json['said'] ?? null;

        if (is_string($stored) && trim($stored) !== '') {
            return $stored;
        }

        return trim((string) $proposal->instruction."\n".implode("\n", array_map('strval', array_values($proposal->answers_json ?? []))));
    }

    /** @param array<string, string> $answers */
    private function collectSaid(string $instruction, ?AiGenProposal $previous, array $answers, string $refinement): string
    {
        $before = $previous !== null ? $this->saidText($previous) : $instruction;

        return trim(implode("\n", array_unique(array_filter([
            $before,
            ...array_map('strval', array_values($answers)),
            trim($refinement),
        ], static fn (string $s): bool => trim($s) !== ''))));
    }

    /**
     * 话里要配色、图表样式，但这一轮看板一处没动时补的话（W1 之后看板能在对话里改了，不再说「改不了」）：
     * 告诉他怎么说就能改，平台没有的图照实说；保留「问数」两个字，下游据此判断这段说过没有。
     */
    public const STYLING_NOTE = '看板的图表类型、配色主题、摆放先后和大小，都能在对话里直接改：说清哪块看板、哪张图、改成什么样就行'
        .'（比如「把隐患趋势换成面积图、放到最上面」「驾驶舱换成深色大屏主题」「加一张按部门的排行」）。'
        .'平台没有的图（地图、雷达、漏斗、甘特）做不了，可以换成最接近的（占比用环形图、完成率用进度图）；临时看一眼某种图，也可以用「AI 问数」直接出图。';

    /** 话里要的是颜色、图表样式这类看板外观 */
    public static function asksForStyling(string $said): bool
    {
        return preg_match('/(颜色|配色|色彩|色调|五颜六色|多彩|花哨|好看点|图表(的)?(样式|类型|形式)|饼图|柱状图|折线图|环形图|雷达图|换成.{0,4}图|字体|背景色)/u', $said) === 1;
    }

    /**
     * 「做不了」时回给客户的话：模型写的原因为主；话里问的是平台能力（提醒、短信、扫码……）时，
     * 模型没说清或说成已配好，用 CapabilityAnswer 核实过的说法；要配色、图表样式的补一句替代办法。
     */
    public static function nothingDoableReply(string $analysis, string $said, ?Blueprint $blueprint): string
    {
        $analysis = trim(self::withoutDisclosure($analysis));
        $verified = CapabilityAnswer::reply($said, $blueprint);

        if ($verified !== '' && (CapabilityAnswer::claimsDone($analysis) || mb_strlen($analysis) < 40)) {
            $analysis = CapabilityAnswer::claimsDone($analysis) ? $verified : trim($analysis."\n\n".$verified);
        }

        if (self::asksForStyling($said) && ! str_contains($analysis, '问数')) {
            $analysis = trim($analysis."\n\n".self::STYLING_NOTE);
        }

        return preg_match('/没有(任何)?改动|没(有)?动|没改/u', $analysis) === 1 ? $analysis : trim('这次系统里没有任何改动。'."\n".$analysis);
    }

    /**
     * 把「注意，同意后会丢掉这些」那一段换成原型的丢失清单（清单空就去掉这一段），别的段落原样。
     *
     * @param  list<string>  $losses
     */
    public static function withLosses(string $analysis, array $losses): string
    {
        $heading = '注意，同意后会丢掉这些';
        $at = mb_strpos($analysis, $heading);
        // 原来那段里清单没有的（推翻前面定下来的要求之类）留着：按「」里的名字认，清单里提到过的就不重复
        if ($at !== false) {
            $end0 = mb_strpos($analysis, "\n\n", $at);
            $old = mb_substr($analysis, $at, $end0 === false ? null : $end0 - $at);
            foreach (preg_split('/\n/u', $old) ?: [] as $line) {
                if (preg_match('/^\d+\.\s*(.+)$/u', trim($line), $m) !== 1) {
                    continue;
                }
                preg_match_all('/「([^」]+)」/u', $m[1], $names);
                $known = false;
                foreach ($names[1] as $name) {
                    foreach ($losses as $l) {
                        $known = $known || str_contains($l, '「'.$name.'」');
                    }
                }
                if (! $known) {
                    $losses[] = $m[1];
                }
            }
        }
        $block = $losses === [] ? '' : $heading."：\n".implode("\n", array_map(static fn (string $l, int $i): string => ($i + 1).'. '.$l, $losses, array_keys($losses)));
        if ($at === false) {
            if ($block === '') {
                return $analysis;
            }
            // 放在「做不到的」那段前面，和原来的顺序一样
            $gap = mb_strpos($analysis, '先说清楚，下面这些做不到或者这版方案里没有');

            return $gap === false
                ? rtrim($analysis)."\n\n".$block
                : rtrim(mb_substr($analysis, 0, $gap))."\n\n".$block."\n\n".mb_substr($analysis, $gap);
        }
        $end = mb_strpos($analysis, "\n\n", $at);
        $head = rtrim(mb_substr($analysis, 0, $at));
        $tail = $end === false ? '' : ltrim(mb_substr($analysis, $end));

        return trim(implode("\n\n", array_filter([$head, $block, $tail], static fn (string $x): bool => $x !== '')));
    }

    /**
     * 「同意后会丢掉什么」「做不到的」是程序按真实改动写在卡上的，模型照着上一版抄过来的那几段不算数
     * （实测里模型抄了个标题，下面却是空的）。
     */
    public static function withoutDisclosure(string $analysis): string
    {
        foreach (['注意，同意后会丢掉这些', '先说清楚，下面这些做不到或者这版方案里没有'] as $heading) {
            $at = mb_strpos($analysis, $heading);

            if ($at !== false) {
                $analysis = mb_substr($analysis, 0, $at);
            }
        }

        return trim($analysis);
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

            // 一次最多问 2 个：问多了小白答不过来
            if (count($out) >= 2) {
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
            // 复测 N11：放弃的方案后面不一定有新的一份，不能叫人「看最新的」
            throw new StageConflictException(match ($proposal->status) {
                AiGenProposal::STATUS_ACCEPTED => '这份方案已经执行过了，系统没有再改。',
                AiGenProposal::STATUS_SUPERSEDED => '这份方案已经被新版本替代，请看最新的那份。',
                AiGenProposal::STATUS_REJECTED => '这份方案已经不要了，系统没有改。想改什么直接说。',
                default => '这份方案已经处理过了，系统没有再改。',
            }, 409);
        }
    }
}
