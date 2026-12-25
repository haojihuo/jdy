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
        // 复测 F12：执行时连着卡住、没落下的那几处，进「没做到的」（以前只在正文里另写一段，状态行和对账都不知道）
        foreach (array_filter((array) ($value['held'] ?? []), 'is_string') as $h) {
            $review['unmet'][] = '没做成：'.$h;
        }
        // 复测 F13（HK13 一般 7）：卡上「这几处没做成」的（试改时就拿掉了，同意时的操作里已经没有它），同意后照样说；
        // 卡上写「系统自动数」、实际是手填的数字项，要说它不会自动算
        foreach (self::heldAtCard($proposal, $after) as $h) {
            $review['unmet'][] = $h;
        }
        // 复测 F19（HK19 · S-A6）：改了审批的，按档重核——客户原话和方案卡上写的（「两千以内仍由店长一人审批」）逐档对：缺人、顺序反了、审两次、独占档多了人
        $flowForms = self::flowForms($ops);
        if (count($flowForms) === 1) {
            // 复测 F21（HK21 · S2）：以客户原话（含答卡）为主，卡上摘要 / 条目（模型写的）为辅；两者冲突取客户原话，卡上措辞不单独判 ✗
            $cardTexts = [$summary, ...array_map(static fn (array $i): string => trim((string) ($i['title'] ?? '').'：'.(string) ($i['detail'] ?? '')), $planItems)];
            $tiers = \App\Domain\Generation\Followthrough\TierPaths::check($after, $flowForms[0], [$said], $cardTexts);
            foreach ($tiers['problems'] as $line) {
                $review['unmet'][] = '审批分档和说好的对不上：'.$line.'。';
            }
            foreach ($tiers['unsure'] as $line) {
                $review['info'][] = $line.'。';
            }
            $review['unmet'] = array_values(array_unique($review['unmet']));
        }
        $report['reply'] = ModifyHonesty::withLines($report['reply'], $review['unmet'], $review['info']);
        $report['audit']['unmet'] = array_values(array_unique([...$report['audit']['unmet'], ...$review['unmet']]));
        // 复测 F10 · 通用防线：方案卡上答应的每一条（出卡时拆成结构化承诺存下了），拿最终蓝本逐条核对；
        // 对不上的判「没做到」，进回复和 audit.unmet，对账段、流水线检查完那句话都不再说「对上了」/ 打勾
        $report = self::withPromises($report, $proposal, $planItems, $ops, $current, $after);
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
                // 复测 F10：方案卡每一条的结构化承诺，同意后逐条核对
                'promises' => $disclosure['promises'] ?? [],
                // 复测 F11：卡上（模型分析里、程序列的）说了做不到的，同意后的最终回复「没做到的」里也要列
                'cannot' => array_values(array_unique([
                    ...\App\Domain\Generation\Modify\Verdict::cannotDo((string) $value['analysis']),
                    ...($disclosure['card_cannot'] ?? []),
                ])),
                'said' => $said,
                // 复测 F13（HK13 一般 7）：出卡试改时连着卡住、没落下的（「过期报损项数」的公式没设上），同意后的回复也要说
                'held' => array_values(array_filter((array) ($value['held'] ?? []), 'is_string')),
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

        // 复测 F7 · R1：{reply, ops} 被塞进 ops 里、ops 是字符串：先拆平
        $json = ModifyOps::normalizeEnvelope($json);
        $ops = is_array($json['ops'] ?? null) ? array_values(array_filter($json['ops'], 'is_array')) : [];

        if ($ops === []) {
            $validation->add(ValidationIssue::error('proposal.ops_empty', 'ops 不能为空。', 'ops', '按推荐答案把方案落成操作集；方案不能只停留在文字上。'));
        }

        if (! $validation->passed()) {
            return ['value' => null, 'validation' => $validation];
        }

        // 复测 F17（HK17 · G-A3）：客户只说了加字段，方案顺带改了生成规则 / 审批——超出客户要的范围的不放进方案，照实说一句
        [$ops, $items, $offScope] = self::withinAsked($current, $ops, $items, (string) ($json['__doc_said'] ?? ''));
        if ($offScope !== '') {
            $analysis = trim($analysis."\n\n".$offScope);
            // 复测 F19（HK19 · S-A4）：拿掉的那部分模型写在摘要里了（「施工单上补一项自动算的…」）——摘要按留下的条目重写，同意后不拿它当客户要的
            if ($items !== []) {
                $plan['summary'] = implode('；', array_values(array_filter(array_map(static fn (array $i): string => trim((string) ($i['title'] ?? '')), $items))));
            }
        }
        // 复测 F24（HK24 · G-1 / G-2）：改分档时改原分支的门槛（不叠新分支）；客户没点名的公式不动
        [$ops, $items, $tierNote] = self::tierEdits($current, $ops, $items, (string) ($json['__doc_said'] ?? ''));
        if ($tierNote !== '') {
            $analysis = trim($analysis."\n\n".$tierNote);
            if ($items !== []) {
                $plan['summary'] = implode('；', array_values(array_filter(array_map(static fn (array $i): string => trim((string) ($i['title'] ?? '')), $items))));
            }
        }
        // 复测 F18（HK18 · G-A2）：卡上剩下的全是客户没提的细项（被拿掉了）——没有客户要的改动，不出能同意的卡，照实说
        if ($ops === []) {
            return ['value' => ['nothing_doable' => true, 'analysis' => $analysis], 'validation' => $validation];
        }

        // 复测 F19（HK19 · S-A6）：新步骤的锚点是条件分支节点本身、客户说的是某一档（「超过两千的那一档」）——按原话标上档位，同意时放进那一档的分支
        $ops = self::tierHints($current, $ops, (string) ($json['__doc_said'] ?? ''));

        $shape = ModifyOps::validateShape(['reply' => $analysis, 'needs_clarification' => false, 'ops' => $ops]);

        if (! $shape->passed()) {
            return ['value' => null, 'validation' => $shape];
        }

        // 试应用：选区边界、字段类型、版式 code 都在这里过一遍，被驳回就回灌重出
        $sentCount = count($ops);
        $dry = $this->modify->interpret($current, ['reply' => $analysis, 'needs_clarification' => false, 'ops' => $ops, '__doc_said' => (string) ($json['__doc_said'] ?? '')], $catalog, $flowCatalog, $selection, $tools);
        $preview = $dry['value']['patched']['blueprint'] ?? null;

        if (! $dry['validation']->passed()) {
            return ['value' => null, 'validation' => $dry['validation']];
        }

        // W3：修正轮原样重复时，试应用会先落能落的、拿掉卡住的那几条（ModifyService::interpret 的 dropped_ops），
        // 方案里也不再带它们，卡上照实说哪几处没做成
        if (($dry['value']['dropped_ops'] ?? []) !== []) {
            $ops = array_values(array_diff_key($ops, array_flip($dry['value']['dropped_ops'])));
            // 复测 F18（HK18 · G-A2）：客户点名的审批改动（「先让店长看一眼」）落不了，剩下的审批操作一条都不碰他点名的人——
            // 不拿别的改动顶上（同意后改到了「老板审批」），整张卡不落地，照实说没做成的那几处
            $roles = [];
            foreach (\App\Domain\Generation\Followthrough\ApprovalWish::wishes((string) ($json['__doc_said'] ?? '')) as $w) {
                array_push($roles, ...(array) $w['roles']);
            }
            $flowLeft = array_filter($ops, static fn (array $o): bool => in_array((string) ($o['op'] ?? ''), ['set_pattern', 'update_node_approver', 'insert_node', 'remove_node', 'move_node', 'add_condition_branch', 'set_node_rollback', 'set_node_fields', 'rename_node'], true));
            if ($roles !== [] && $flowLeft !== [] && count($flowLeft) === count($ops) && array_filter($flowLeft, static fn (array $o): bool => self::touchesRole($current, $o, $roles)) === []) {
                $held = array_values(array_filter((array) ($dry['value']['held'] ?? []), 'is_string'));

                return ['value' => ['nothing_doable' => true, 'analysis' => trim('您要的审批改动这次没做成'.($held !== [] ? '：'."\n- ".implode("\n- ", $held) : '。')
                    ."\n剩下的改动不是您点名的「".implode('」「', array_unique($roles)).'」那一步，就没放进方案，系统没有改动。可以换个说法再说一次，比如「超过 8000 元的，先'.$roles[0].'审批，再'.(end($roles) ?: $roles[0]).'审批」。')], 'validation' => $validation];
            }
        }

        // R2：试应用按原话补上的 set_doc_rule（模型漏了）也进方案，同意时照样落
        $docOps = array_values(array_filter(array_slice(is_array($dry['value']['ops'] ?? null) ? $dry['value']['ops'] : [], $offScope !== '' ? $sentCount : count($rawOps)), static fn ($o): bool => is_array($o) && ($o['op'] ?? '') === 'set_doc_rule'));
        // 复测 F19（HK19 · S-A5）：程序按原话补的规则也只补这句话点名要生成的那张单（规则 317「客诉赔偿单 → 施工单」就是从「施工项目」里的「施工」认出来的）
        $docSaid = trim((string) ($json['__doc_said'] ?? ''));
        $docOps = array_values(array_filter($docOps, static fn (array $o): bool => $docSaid === '' || self::namesTarget($current, (string) ($o['to'] ?? ''), $docSaid)));
        if ($docOps !== []) {
            $ops = [...$ops, ...$docOps];
        }

        if (($dry['value']['held'] ?? []) !== []) {
            // 复测 F15（HK15 · 卡 #126）：同一张卡里新建的单据，填写项要等同意后才按方案生成——试改时它还没有填写项、报表搭不上。
            // 以前照抄「单据「超速记录」还没有填写项」，和卡上列着的十来项自相矛盾；改成说清楚是先后顺序的事
            $dry['value']['held'] = self::heldForNewForms((array) $dry['value']['held'], $rawOps);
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
                'held' => array_values(array_filter((array) ($dry['value']['held'] ?? []), 'is_string')),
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
        // 复测 F17（HK17）：要没要平台能力只看客户的话——方案摘要是模型写的说明，里面的「提醒」「自动生成」不是客户要的，不生成「做不到」
        $gaps = CapabilityGaps::unmet($said, $diff, $preview);
        $gapKinds = array_column($gaps, 'kind');

        // 复测 F11 · 原则①②：卡上「落不了地 / 不会生效」和同意后的「没做到」同一个判法（Verdict）：
        // 只有承诺核对在试改结果里确定找不到才说；同一批新建的单据出卡时还没建好，涉及它的认不准，同意后再核
        $promises = \App\Domain\Generation\Modify\PromiseCheck::extract($value['plan']['items'], is_array($value['ops'] ?? null) ? $value['ops'] : [], $current);
        $checked = \App\Domain\Generation\Modify\PromiseCheck::verify($promises, $current, $preview, ['stage' => 'card', 'said' => $said, 'new_forms' => \App\Domain\Generation\Modify\PromiseCheck::newForms(is_array($value['ops'] ?? null) ? $value['ops'] : [])]);
        $verdict = \App\Domain\Generation\Modify\Verdict::items($value['plan']['items'], $checked, $diff->isEmpty());
        $lines = [];
        foreach ($value['plan']['items'] as $item) {
            $text = trim($item['title'].' '.$item['detail']);

            if ($text !== '' && ! ExecutionReport::covered($text, $diff, $preview) && array_intersect(CapabilityGaps::requested($text), $gapKinds) === []) {
                $lines[] = '「'.$item['title'].'」这条同意后也不会生效（没有对应的改动）。';
            }
        }
        foreach ($checked as $c) {
            if ($c['status'] === 'unmet') {
                $lines[] = '「'.$c['item'].'」这条按现在的做法落不了地：'.$c['why'].'。';
            }
        }
        foreach (\App\Domain\Generation\Modify\Verdict::filter($lines, $verdict, $diff->isEmpty()) as $line) {
            $unmet[] = $line;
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

        // 复测 F21（HK21 · G-3）：卡上只能承诺程序确认带得上的项——客户点名要带、试改结果里没带上的，出卡时就照实说
        // （单列一段，不进「做不到」清单：同意后的回复里另有逐项说明，不再在对账里重复）
        $uncarried = self::uncarriedOnCard($preview, $said);
        if ($uncarried !== []) {
            $parts[] = implode("\n", $uncarried);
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
            'promises' => $promises,
            'card_cannot' => array_values(array_map('strval', array_column($gaps, 'text'))),
        ];
    }

    /**
     * 复测 F15（HK15 · 卡 #126）：试改时卡住的几处里，「X 还没有填写项，搭不了报表」而 X 是这张卡新建的单据——
     * 不是做不到，是先后顺序：新单据的填写项要等同意后才生成。照实换个说法，不和卡上列着的那些项打架。
     *
     * @param  list<mixed>  $held
     * @param  list<array<string, mixed>>  $rawOps
     * @return list<string>
     */
    /**
     * 复测 F17（HK17 · G-A3）：客户这句话没提生成规则 / 审批，方案却顺带改了：那几条操作和讲它们的条目拿掉，卡上照实说一句。
     * 客户的话为空（老方案、看不到原话）、或者拿掉后一条都不剩时不动。
     *
     * @param  list<array<string, mixed>>  $ops
     * @param  list<array<string, mixed>>  $items
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: string}
     */
    public static function withinAsked(Blueprint $current, array $ops, array $items, string $said): array
    {
        $said = trim($said);
        if ($said === '' || $ops === []) {
            return [$ops, $items, ''];
        }
        $askRule = \App\Domain\Generation\DocRules\RuleTrigger::says($said)
            || in_array(CapabilityGaps::AUTO_CREATE, CapabilityGaps::requested($said), true)
            || preg_match('/生成|带过去|带上|带到|带进|带出|跟过去|规则|草稿|自动出|自动开/u', $said) === 1;
        $askFlow = \App\Domain\Generation\Followthrough\ApprovalWish::wishes($said) !== []
            || preg_match('/审批|审核|流程|节点|批|签|会签|抄送|退回|驳回/u', $said) === 1;
        $flowOps = ['set_pattern', 'update_node_approver', 'insert_node', 'remove_node', 'move_node', 'add_condition_branch', 'convert_to_flow'];
        // 复测 F18（HK18 · G-A2）：审批里的细项客户没提就不顺带改——「可以退回重做」「这一步能填哪几项」「步骤改名」
        $fine = [
            'set_node_rollback' => ['/退回|驳回|打回|重做|退给|返回上一步/u', '退回重做'],
            'set_node_fields' => ['/填|看到|看不到|隐藏|只读|能改|可编辑|可见|权限/u', '审批时能填哪几项'],
            'rename_node' => ['/改名|改叫|叫做|名字|名称|改成叫/u', '步骤改名'],
        ];
        $drop = [];
        $fineDrop = [];
        // 复测 F19（HK19 · S-A4）：客户只说了改报表（「报表再加一列平均施工金额」），方案顺带在单据上加项 / 设公式——不放进来（除非这句点名要在单据上加项）
        $reportOnly = array_filter($ops, static fn (array $o): bool => in_array((string) ($o['op'] ?? ''), ['set_report', 'regenerate_data_flow'], true)) !== []
            && preg_match('/报表|统计|汇总|图表|看板|一列|列/u', $said) === 1
            && ! self::asksFormField($said);
        $fieldDropLabels = [];
        foreach ($ops as $i => $op) {
            $name = (string) ($op['op'] ?? '');
            if ($reportOnly && in_array($name, ['add_field', 'set_formula', 'add_fields'], true)) {
                $drop[$i] = '单据上的项';
                $fieldDropLabels[] = (string) ($op['field']['label'] ?? $op['label'] ?? '');
            } elseif ($askRule && $name === 'set_doc_rule' && ! self::namesTarget($current, (string) ($op['to'] ?? ''), $said)) {
                // 复测 F19（HK19 · S-A5）：一轮只落客户这一轮点名的规则——要生成的那张单这句话里没说到的，不建
                $drop[$i] = '「'.self::formLabel($current, (string) ($op['to'] ?? '')).'」的生成规则';
                $fineDrop[$i] = true;
            } elseif (! $askRule && in_array($name, ['set_doc_rule', 'remove_doc_rule'], true)) {
                $drop[$i] = '生成规则';
            } elseif (! $askFlow && in_array($name, $flowOps, true)) {
                $drop[$i] = '审批流程';
            } elseif (isset($fine[$name]) && preg_match($fine[$name][0], $said) !== 1) {
                $drop[$i] = $fine[$name][1];
                $fineDrop[$i] = true;
            }
        }
        if ($drop === []) {
            return [$ops, $items, ''];
        }
        // F17：整张卡都在客户没提的大类上时原样保留（由核对照实说）；F18：细项（退回重做…）客户没提，全拿掉也不留
        if (count($drop) === count($ops) && count($fineDrop) !== count($ops)) {
            return [$ops, $items, ''];
        }
        $kinds = array_values(array_unique($drop));
        $keptItems = array_values(array_filter($items, static function (array $it) use ($kinds, $fieldDropLabels): bool {
            $text = (string) ($it['title'] ?? '').(string) ($it['detail'] ?? '');
            $rule = in_array('生成规则', $kinds, true) && preg_match('/生成规则|生成时|生成一张|自动生成|带过去|带进|带到|带上|草稿/u', $text) === 1;
            $flow = in_array('审批流程', $kinds, true) && preg_match('/审批|审核|节点|分支/u', $text) === 1 && preg_match('/加一项|新增.{0,4}项|字段|填写项/u', $text) !== 1;
            // 复测 F18：细项那几条（「店长这一步可以退回重做」）
            $back = in_array('退回重做', $kinds, true) && preg_match('/退回|驳回|打回|重做/u', $text) === 1;
            $vis = in_array('审批时能填哪几项', $kinds, true) && preg_match('/能填|可填|只读|隐藏|可见|看不到/u', $text) === 1;
            $ren = in_array('步骤改名', $kinds, true) && preg_match('/改名|改叫|名字|名称/u', $text) === 1;
            // 复测 F19：只说改报表时，讲「单据上补一项」的那条（不是讲报表列的）
            $fieldItem = false;
            if (in_array('单据上的项', $kinds, true) && preg_match('/报表|统计|一列|列/u', $text) !== 1) {
                foreach ($fieldDropLabels as $l) {
                    $fieldItem = $fieldItem || ($l !== '' && str_contains($text, $l));
                }
            }

            return ! $rule && ! $flow && ! $back && ! $vis && ! $ren && ! $fieldItem;
        }));
        if ($keptItems === [] && count($drop) !== count($ops)) {
            return [$ops, $items, ''];
        }
        if (in_array('单据上的项', $kinds, true) && count($kinds) === 1) {
            $labels = array_values(array_unique(array_filter($fieldDropLabels)));
            $note = '您这次说的是改报表，方案里顺带在单据上加'.($labels !== [] ? '「'.implode('」「', $labels).'」' : '项').'的那部分没放进来，单据上的填写项一项没动；要在单据上加的话直接跟我说。';

            return [array_values(array_diff_key($ops, $drop)), $keptItems, $note];
        }
        $note = '您这次没提'.implode('、', $kinds).'，方案里顺带改'.implode('、', $kinds).'的那部分没放进来；要改的话直接跟我说。';

        return [array_values(array_diff_key($ops, $drop)), $keptItems, $note];
    }

    /**
     * 复测 F24（HK24 · G-1 / G-2）：
     *  - 模型「改分档线」给的是 add_condition_branch（新加一条），旧的那条还在——同一张单上已有按同一项分、同一个人审的分支时，
     *    改成 set_branch_condition 改那条分支的门槛；比较方向按客户原话（「不到五千」= lt，「五千及以上」= gte）；
     *  - set_formula 改的那一项客户这句话没点名（「是否需校长加签」），不放进方案，卡上照实说原来的公式没动。
     *
     * @param  list<array<string, mixed>>  $ops
     * @param  list<array<string, mixed>>  $items
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: string}
     */
    public static function tierEdits(Blueprint $current, array $ops, array $items, string $said): array
    {
        $said = trim($said);
        if ($said === '' || $ops === []) {
            return [$ops, $items, ''];
        }
        $wishes = array_values(array_filter(\App\Domain\Generation\Followthrough\ApprovalWish::wishes($said), static fn (array $w): bool => ($w['tier_unsure'] ?? false) !== true && $w['number'] !== null && $w['op'] !== null));
        $added = [];
        foreach ($ops as $op) {
            if (($op['op'] ?? '') === 'add_field' && is_array($op['field'] ?? null)) {
                $added[(string) ($op['formKey'] ?? '')][] = (string) ($op['field']['key'] ?? '');
                $added[(string) ($op['formKey'] ?? '')][] = (string) ($op['field']['label'] ?? '');
            }
        }
        $notes = [];
        $dropLabels = [];
        $used = [];
        $oldValues = [];
        $newItems = [];
        foreach ($ops as $i => $op) {
            $name = (string) ($op['op'] ?? '');
            $form = (string) ($op['formKey'] ?? '');
            if ($name === 'set_formula') {
                $field = null;
                foreach ($current->fields($form) as $f) {
                    if (is_array($f) && in_array((string) ($op['fieldId'] ?? ''), [(string) ($f['id'] ?? ''), (string) ($f['code'] ?? ''), (string) ($f['key'] ?? '')], true)) {
                        $field = $f;
                    }
                }
                if ($field === null || in_array((string) ($op['fieldId'] ?? ''), $added[$form] ?? [], true)) {
                    continue;
                }
                $label = (string) ($field['label'] ?? '');
                $bare = trim((string) preg_replace('/[（(][^）)]*[）)]/u', '', $label));
                $formula = \App\Domain\Generation\Modify\FormulaChain::formulaOf($field);
                if ($bare === '' || str_contains($said, $bare) || $formula === '') {
                    continue;
                }
                unset($ops[$i]);
                $dropLabels[] = $bare;
                $notes[] = '「'.$label.'」的公式您这次没点名，没有动（原来是 '.$formula.'）；要改的话直接跟我说怎么算。';

                continue;
            }
            if ($name !== 'add_condition_branch' || $wishes === []) {
                continue;
            }
            $steps = array_values(array_filter((array) ($op['steps'] ?? []), 'is_array'));
            if (count($steps) !== 1 || ! is_numeric($op['value'] ?? null)) {
                continue;
            }
            $code = (string) ($steps[0]['approver']['memberFieldCode'] ?? $steps[0]['approver']['memberFieldId'] ?? '');
            $who = '';
            $ids = [];
            foreach ($current->fields($form) as $f) {
                if (is_array($f) && $code !== '' && in_array($code, [(string) ($f['id'] ?? ''), (string) ($f['code'] ?? ''), (string) ($f['key'] ?? '')], true)) {
                    $who = (string) ($f['label'] ?? '');
                    $ids = array_values(array_filter([(string) ($f['id'] ?? ''), (string) ($f['code'] ?? ''), (string) ($f['key'] ?? '')]));
                }
            }
            if ($who === '') {
                continue;
            }
            // 客户原话里这个人的那一档：比较方向和金额按原话
            $wish = null;
            foreach ($wishes as $w) {
                foreach ((array) $w['roles'] as $r) {
                    if ((string) $r !== '' && (str_contains($who, (string) $r) || str_contains((string) $r, $who))) {
                        $wish = $w;
                    }
                }
            }
            if ($wish === null || abs((float) $wish['number'] - (float) $op['value']) >= 0.0001) {
                continue;
            }
            $hit = self::tierBranchOf($current, $form, (string) ($op['fieldId'] ?? ''), $ids, $used);
            if ($hit === null) {
                continue;
            }
            [$branch, $oldValue, $fieldLabel] = $hit;
            $used[$branch] = true;
            $value = \App\Domain\Generation\Followthrough\ApprovalWish::fmt((float) $wish['number']);
            $ops[$i] = ['op' => 'set_branch_condition', 'formKey' => $form, 'branchId' => $branch, 'operator' => (string) $wish['op'], 'value' => $value];
            $oldValues[] = $oldValue;
            $newItems[] = ['title' => '「'.\App\Domain\Generation\DocRules\DocRules::formName($current, $form).'」审批分档：'.$fieldLabel.\App\Domain\Generation\Followthrough\ApprovalWish::opWord((string) $wish['op']).$value.'的'.$who.'审批',
                'detail' => '改原来那条分支的比较和金额，审批人不变，不另加分支。'];
            if (isset($op['reply'])) {
                $ops[$i]['reply'] = (string) $op['reply'];
            }
        }
        if ($newItems !== []) {
            // 卡上的条目照改原分支的口径重写（模型原来的条目写着旧门槛「3000」，最终核对会拿它去找一档 3000）
            $items = array_values(array_filter($items, static function (array $it) use ($oldValues): bool {
                $text = (string) ($it['title'] ?? '').(string) ($it['detail'] ?? '');
                foreach (array_unique($oldValues) as $v) {
                    if ($v !== '' && str_contains($text, $v)) {
                        return false;
                    }
                }

                return true;
            }));
            $items = [...$newItems, ...$items];
            $notes[] = '分档线按您说的改在原来那几条分支上（不另加分支，免得同一张单走两次）。';
        }
        if ($notes === []) {
            return [array_values($ops), $items, ''];
        }
        $items = array_values(array_filter($items, static function (array $it) use ($dropLabels): bool {
            $text = (string) ($it['title'] ?? '').(string) ($it['detail'] ?? '');
            foreach ($dropLabels as $l) {
                if ($l !== '' && str_contains($text, $l)) {
                    return false;
                }
            }

            return true;
        }));

        return [array_values($ops), $items, implode("\n", $notes)];
    }

    /** @return array{0: string, 1: string, 2: string}|null 这张单上按 $fieldId 分、分支里由这个人员项审的那条分支（只按这一项判断的、有门槛的）：分支 id、原门槛、项名 */
    private static function tierBranchOf(Blueprint $current, string $form, string $fieldId, array $memberIds, array $used): ?array
    {
        $fieldIds = [$fieldId];
        foreach ($current->fields($form) as $f) {
            if (is_array($f) && in_array($fieldId, [(string) ($f['id'] ?? ''), (string) ($f['code'] ?? ''), (string) ($f['key'] ?? '')], true)) {
                $fieldIds = array_values(array_filter([(string) ($f['id'] ?? ''), (string) ($f['code'] ?? ''), (string) ($f['key'] ?? '')]));
            }
        }
        foreach ($current->approvalFlows() as $flow) {
            if ((string) ($flow['__columnKey'] ?? '') !== $form) {
                continue;
            }
            foreach ((array) ($flow['flow']['nodes'] ?? []) as $n) {
                foreach (is_array($n) ? (array) ($n['branches'] ?? []) : [] as $b) {
                    $rules = is_array($b) ? (array) ($b['condition']['rules'] ?? []) : [];
                    if (! empty($b['isDefault']) || count($rules) !== 1 || ! is_array($rules[0]) || ! in_array((string) ($rules[0]['fieldId'] ?? ''), $fieldIds, true)
                        || ! in_array((string) ($rules[0]['operator'] ?? ''), ['gt', 'gte', 'lt', 'lte'], true) || isset($used[(string) ($b['id'] ?? '')])) {
                        continue;
                    }
                    foreach (\App\Domain\Generation\Followthrough\ApprovalWish::approvalNodes((array) ($b['children'] ?? [])) as $a) {
                        if (in_array((string) ($a['approver']['memberFieldId'] ?? $a['approver']['memberFieldCode'] ?? ''), $memberIds, true)) {
                            return [(string) ($b['id'] ?? ''), (string) ($rules[0]['value'] ?? ''), (string) ($rules[0]['fieldLabel'] ?? '')];
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * 复测 F19（HK19 · S-A6）：insert_node 的锚点是条件节点、操作本身（步骤名 / 说明）看不出是哪一档时，按客户原话里唯一的那一档标上 tier。
     *
     * @param  list<array<string, mixed>>  $ops
     * @return list<array<string, mixed>>
     */
    public static function tierHints(Blueprint $current, array $ops, string $said): array
    {
        if (trim($said) === '') {
            return $ops;
        }
        $tiers = [];
        foreach (\App\Domain\Generation\Followthrough\ApprovalWish::wishes($said) as $w) {
            if (($w['tier_unsure'] ?? false) !== true && $w['number'] !== null && $w['op'] !== null) {
                $tiers[$w['op'].'|'.$w['number']] = ['op' => (string) $w['op'], 'number' => (float) $w['number']];
            }
        }
        // 「超过两千的那一档，先让店长看一眼，再给老板批」——门槛在没有审批动词的那半句里，按整句认一次
        if ($tiers === [] && ! \App\Domain\Generation\Followthrough\ApprovalWish::vague($said) && ($t = \App\Domain\Generation\Followthrough\ApprovalWish::tier($said)) !== null) {
            $tiers[] = ['op' => (string) $t['op'], 'number' => (float) $t['number']];
        }
        if (count($tiers) !== 1) {
            return $ops;
        }
        $tier = array_values($tiers)[0];
        foreach ($ops as $i => $op) {
            if (($op['op'] ?? '') !== 'insert_node' || isset($op['tier']) || \App\Domain\Generation\Modify\BlueprintPatcher::opTier($op) !== null) {
                continue;
            }
            $anchor = (string) ($op['afterNodeId'] ?? $op['beforeNodeId'] ?? '');
            foreach ($current->approvalFlows() as $f) {
                if ((string) ($f['__columnKey'] ?? '') !== (string) ($op['formKey'] ?? '')) {
                    continue;
                }
                foreach ((array) ($f['flow']['nodes'] ?? []) as $n) {
                    if (is_array($n) && (string) ($n['id'] ?? '') === $anchor && ($n['type'] ?? '') === 'condition') {
                        $ops[$i]['tier'] = $tier;
                    }
                }
            }
        }

        return $ops;
    }

    /**
     * 复测 F19（HK19 · S-A6）：这批操作动了哪几张单的审批（核分档用）。
     *
     * @param  list<array<string, mixed>>  $ops
     * @return list<string>
     */
    /**
     * 复测 F21（HK21 · G-3）：客户这句点名要带的项（「把收货门店和配送单号带过去」），试改结果的生成规则里没带上的，每条规则一句。
     *
     * @return list<string>
     */
    public static function uncarriedOnCard(Blueprint $preview, string $said): array
    {
        $out = [];
        try {
            foreach (\App\Domain\Generation\DocRules\DocRuleAnswers::wishes($preview, [$said]) as $w) {
                if ($w['from'] === null || $w['to'] === null || ($rule = \App\Domain\Generation\DocRules\DocRules::between($preview, $w['from'], $w['to'])) === null) {
                    continue;
                }
                $miss = \App\Domain\Generation\DocRules\DocRuleCarry::missing($preview, $rule, \App\Domain\Generation\DocRules\DocRuleCarry::named((string) ($w['sentence'] ?? $w['said'])));
                if ($miss === []) {
                    continue;
                }
                $dst = \App\Domain\Generation\DocRules\DocRules::formName($preview, $w['to']);
                $src = \App\Domain\Generation\DocRules\DocRules::formName($preview, $w['from']);
                $out[] = '带值：程序核对过，'.implode('；', array_map(static fn (array $m): string => '「'.$m['name'].'」'.(($m['typed'] ?? false) ? '两边填法不一样（比如一边是选择、一边是手填）'
                        : ($m['back'] ? '在'.$dst.'上是选回'.$src.'的项，生成时填不了'
                        : (($m['detail'] ?? false) ? '在'.$src.'的明细里，按整张单生成带不过去'
                        : (($m['options'] ?? false) ? '两边选项不一样'
                        : (($m['nosrc'] ?? false) ? $src.'上没有这一项' : '这次没对上'))))), $miss))
                    .'，这几项生成时带不过去（卡上说带过去的，以这里为准），生成后要手填。';
            }
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_unique($out));
    }

    public static function flowForms(array $ops): array
    {
        $out = [];
        foreach ($ops as $op) {
            if (in_array((string) ($op['op'] ?? ''), ['set_pattern', 'update_node_approver', 'insert_node', 'remove_node', 'move_node', 'add_condition_branch', 'set_branch_condition'], true) && (string) ($op['formKey'] ?? '') !== '') {
                $out[] = (string) $op['formKey'];
            }
        }

        return array_values(array_unique($out));
    }

    /** 复测 F19：这句话有没有点名要在单据上加项（「施工单上加一项」「加个字段」「单子上补一项」） */
    public static function asksFormField(string $said): bool
    {
        return preg_match('/(?:单|表单|单子|单据|记录)(?:上|里|中)[^，。；]{0,6}(?:加|添|补|增|新增|多)|(?:加|添|补|增加|新增|多加)[^，。；]{0,4}(?:一项|一个项|字段|填写项|一栏)|字段/u', $said) === 1;
    }

    /**
     * 复测 F19（HK19 · S-A5）：要生成的那张单，这句话里说到了没有：全名，或者「生成 / 开 / 出 / 补…（一张）+ 简称」。
     * 只是名字里的两个字在别处出现（「施工质量」「施工项目」里的「施工」≠「施工单」）不算。认不出单据（key 不在蓝本里）时不拦。
     */
    public static function namesTarget(Blueprint $bp, string $formKey, string $said): bool
    {
        $name = self::formLabel($bp, $formKey);
        if ($name === '' || $bp->findColumn($formKey) === null) {
            return true;
        }
        if (str_contains($said, $name)) {
            return true;
        }
        $short = (string) preg_replace('/(?:单据|单|表单|表|记录)$/u', '', $name);
        if (mb_strlen($short) < 2) {
            return false;
        }
        $q = preg_quote($short, '/');

        return preg_match('/'.$q.'(?:单|表|记录)/u', $said) === 1
            || preg_match('/(?:生成|新建|新开|创建|开|出|补|建|转|下推)(?:一张|一份|一个|一条|张|份|个|条)?'.$q.'/u', $said) === 1;
    }

    private static function formLabel(Blueprint $bp, string $formKey): string
    {
        $c = $bp->findColumn($formKey);

        return trim((string) ($c['name'] ?? $formKey));
    }

    /** 复测 F18：这条审批操作碰没碰到客户点名的人（新步骤名 / 审批人项、或者改的那一步的名字里有他） */
    private static function touchesRole(Blueprint $current, array $op, array $roles): bool
    {
        $text = (string) ($op['name'] ?? '').'|'.json_encode($op['approver'] ?? [], JSON_UNESCAPED_UNICODE);
        $id = (string) ($op['nodeId'] ?? '');
        if ($id !== '') {
            foreach ($current->approvalFlows() as $f) {
                foreach (\App\Domain\Generation\Followthrough\ApprovalWish::approvalNodes(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : []) as $n) {
                    if ((string) ($n['id'] ?? '') === $id && (string) ($f['__columnKey'] ?? '') === (string) ($op['formKey'] ?? '')) {
                        $text .= '|'.(string) ($n['name'] ?? '').'|'.(string) ($n['approver']['memberFieldLabel'] ?? '');
                    }
                }
            }
        }
        foreach ($roles as $r) {
            if ((string) $r !== '' && str_contains($text, (string) $r)) {
                return true;
            }
        }

        return false;
    }

    public static function heldForNewForms(array $held, array $rawOps): array
    {
        $newForms = [];
        foreach ($rawOps as $o) {
            if (is_array($o) && ($o['op'] ?? '') === 'add_form' && trim((string) ($o['name'] ?? '')) !== '') {
                $newForms[] = trim((string) $o['name']);
            }
        }

        return array_values(array_map(static function ($line) use ($newForms): string {
            $line = (string) $line;
            if (preg_match('/「([^」]+)」还没有填写项，搭不了报表/u', $line, $m) === 1 && in_array($m[1], $newForms, true)) {
                return '「'.$m[1].'」是这次新建的，填写项要等您同意后才生成，所以用它的报表这次先没加；同意后说一句「给'.$m[1].'加上统计报表」就能加。';
            }

            return $line;
        }, $held));
    }

    /**
     * 复测 F10：同意后按方案卡承诺逐条核对最终蓝本。承诺出卡时存在 analysis_json.promises；老方案没存的，现在按卡上的条目拆一次。
     * 已经被 ExecutionReport 判成「这次没有对应的改动」的同一条，换成这里说得更具体的那句，不重复。
     *
     * @param  array{reply: string, audit: array}  $report
     * @return array{reply: string, audit: array}
     */
    private static function withPromises(array $report, AiGenProposal $proposal, array $planItems, array $ops, Blueprint $current, Blueprint $after): array
    {
        try {
            $stored = $proposal->analysis_json['promises'] ?? null;
            // 复测 F11：卡是老代码拆的（培训中被拆成 field_add）也按现在的规则重拆，核对口径统一
            $promises = \App\Domain\Generation\Modify\PromiseCheck::extract($planItems, $ops, $current);
            if ($promises === [] && is_array($stored)) {
                $promises = $stored;
            }
            $checked = \App\Domain\Generation\Modify\PromiseCheck::verify($promises, $current, $after, ['stage' => 'final', 'said' => (string) $proposal->instruction]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ai.promise_check.failed', ['proposal_id' => $proposal->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return $report;
        }

        $nothing = (int) ($report['audit']['changes'] ?? 0) === 0;
        $verdict = \App\Domain\Generation\Modify\Verdict::items($planItems, $checked, $nothing);
        $report['audit']['promises'] = array_map(static fn (array $c): array => array_intersect_key($c, array_flip(['item', 'kind', 'target_name', 'subjects', 'values', 'negatives', 'status', 'why'])), $checked);
        $report['audit']['verdict'] = array_map(static fn (array $v): array => ['status' => $v['status'], 'why' => $v['why']], $verdict);
        $report['audit']['unsure'] = \App\Domain\Generation\Modify\Verdict::unsure($verdict, $checked);

        // 「没做到」的一句话：结论是 unmet 的条目，用承诺核对说得具体的那句
        $broken = [];
        foreach ($verdict as $item => $v) {
            if ($v['status'] === \App\Domain\Generation\Modify\Verdict::UNMET && $v['why'] !== []) {
                $broken[] = '方案里答应的「'.$item.'」没做到：'.implode('；', $v['why']).'。';
            }
        }

        // 回复里「没做到的」那几句，讲条目的只留结论是 unmet 的；卡上说了做不到、这里还没说的补上
        $old = array_values(array_filter((array) ($report['audit']['unmet'] ?? []), 'is_string'));
        // 复测 F24（HK24 · H24-S3）：出卡时记下的「这次还没配上自动生成」，同意后规则真建出来了就不再说
        $old = \App\Domain\Generation\Modify\Verdict::withoutSettledAutoCreate($old, $checked, $current, $after);
        $kept = \App\Domain\Generation\Modify\Verdict::filter([...$old, ...$broken], $verdict, $nothing);
        $cannot = \App\Domain\Generation\Modify\Verdict::withoutSettledAutoCreate(array_values(array_filter((array) ($proposal->analysis_json['cannot'] ?? []), 'is_string')), $checked, $current, $after);
        $cardCannot = \App\Domain\Generation\Modify\Verdict::missingCannot($cannot, $kept);
        $kept = [...$kept, ...$cardCannot];
        // 复测 F12（HK12 一般 5）：卡上已说了「推送到微信做不到」，又补一条「定时统计：新建一张要人手填的表…」的套话——同一件事说两遍，
        // 还让「没做到的」比卡上多一条。客户要的是推送时，那条套话去掉
        $said = (string) $proposal->instruction;
        if (\App\Domain\Generation\Modify\CapabilityGaps::wantsPush($said.'。'.implode('。', $cannot))
            && array_filter([...$cannot, ...$kept], static fn (string $l): bool => ! str_starts_with($l, '定时统计：') && preg_match('/推送|微信|发到|发给|定时/u', $l) === 1) !== []) {
            $kept = array_values(array_filter($kept, static fn (string $l): bool => ! str_starts_with($l, '定时统计：')));
        }
        $report['audit']['cannot'] = array_values(array_unique([
            ...array_values(array_filter((array) ($report['audit']['cannot'] ?? []), static fn ($l): bool => is_string($l) && in_array($l, $kept, true))),
            ...array_values(array_filter($kept, static fn (string $l): bool => str_contains($l, '平台做不到') || in_array($l, $cannot, true))),
        ]));
        // 复测 F12（HK12 一般）：卡上问「选项怎么对应」，采纳的答案是「A/B/C→X、D→Y」，生成规则却一律填常量——没照办要照实说
        foreach (self::unappliedMappings($proposal, $current, $after) as $line) {
            $kept[] = $line;
        }
        // 复测 F23（HK23 · G-6）：卡标题 / 摘要里答应的（「并配一张到期未还清单」），条目里没有、最终蓝本里也没有的，照实说
        foreach (self::summaryOnly($proposal, $planItems, $after) as $line) {
            $kept[] = $line;
        }
        // E4：@ 了人却没设成审批人 / 抄送人的，照实说
        array_push($kept, ...\App\Domain\Composer\MentionWishes::unmet((int) $proposal->session_id, (string) $proposal->instruction, $after));
        $report['reply'] = self::rewriteUnmet((string) $report['reply'], $kept);
        $report['audit']['unmet'] = array_values(array_unique($kept));
        $report['audit']['promises_unmet'] = array_values(array_filter($kept, static fn (string $l): bool => str_starts_with($l, '方案里答应的「') || (str_starts_with($l, '方案里的「') && $nothing)));

        return $report;
    }

    /**
     * 复测 F23（HK23 · G-6）：方案卡标题 / 摘要里答应「配一张 X 清单 / 报表 / 预警…」，条目里没写、最终蓝本里也没有叫 X 的报表 / 看板 / 表单。
     *
     * @return list<string>
     */
    public static function summaryOnly(AiGenProposal $proposal, array $planItems, Blueprint $after): array
    {
        $summary = trim((string) (($proposal->plan_json ?? [])['summary'] ?? ''));
        if ($summary === '' || preg_match_all('/(?:配|加|建|做|出|补)(?:上)?(?:一张|一个|一份|一条|张|个)([\x{4e00}-\x{9fa5}]{2,12}?(?:清单|报表|预警表|预警|看板|统计表|台账))/u', $summary, $m) === 0) {
            return [];
        }
        $items = implode('|', array_map(static fn ($i): string => is_array($i) ? (string) ($i['title'] ?? '').(string) ($i['detail'] ?? '') : '', $planItems));
        $names = [];
        foreach ($after->dataFlows() as $f) {
            if (is_array($f)) {
                $names[] = (string) ($f['name'] ?? $f['title'] ?? '');
            }
        }
        foreach ($after->columns() as $c) {
            $names[] = (string) ($c['name'] ?? '');
        }
        $all = implode('|', $names);
        $out = [];
        foreach (array_unique($m[1]) as $what) {
            $stem = (string) preg_replace('/(?:清单|报表|预警表|预警|看板|统计表|台账)$/u', '', $what);
            if (str_contains($items, $what) || (mb_strlen($stem) >= 2 && str_contains($items, $stem)) || str_contains($all, $what) || (mb_strlen($stem) >= 2 && str_contains($all, $stem))) {
                continue;
            }
            $out[] = '方案卡上写的「配一张'.$what.'」这次没做（方案的改动里没有这一步）。要的话跟我说「加一张'.$what.'」，我来加。';
        }

        return $out;
    }

    /**
     * 卡上问题采纳的答案（没答的按推荐）里有「…→…」的选项对应，这次新加 / 改过的生成规则里，对应的那一项却是固定值。
     *
     * @return list<string>
     */
    /**
     * 出卡时就没落下的几处（analysis_json.held）：同意后最终蓝本里还是没做到的，照实说。
     * 「「X」的公式没设上」：X 现在有公式了就不说；X 是加出来的手填数字项，补一句「要手填，不会自动算」。
     *
     * @return list<string>
     */
    public static function heldAtCard(AiGenProposal $proposal, Blueprint $after): array
    {
        $out = [];
        foreach (array_filter((array) ($proposal->analysis_json['held'] ?? []), 'is_string') as $h) {
            $h = trim($h);
            if ($h === '') {
                continue;
            }
            if (preg_match('/「([^」]{1,30})」的公式/u', $h, $m) === 1) {
                $field = null;
                foreach ($after->formColumns() as $col) {
                    foreach ($after->fields((string) ($col['key'] ?? '')) as $f) {
                        if ((string) ($f['label'] ?? '') === $m[1]) {
                            $field = $f;
                        }
                    }
                }
                if ($field !== null && (($field['specialSettings']['defaultMode'] ?? '') === 'formula' && trim((string) ($field['specialSettings']['defaultFormulaText'] ?? '')) !== '')) {
                    continue;
                }
                if ($field !== null) {
                    $out[] = '「'.$m[1].'」加上了，但公式没设上，现在要手填、不会自动算（方案卡上已说明没做成）；可以再说一次「'.$m[1].'改成自动算」。';

                    continue;
                }
            }
            $out[] = '没做成：'.\App\Support\Text::rtrim($h, '。').'（方案卡上已说明）。';
        }

        return $out;
    }

    public static function unappliedMappings(AiGenProposal $proposal, Blueprint $current, Blueprint $after): array
    {
        $answers = is_array($proposal->answers_json) ? $proposal->answers_json : [];
        $old = array_map(static fn ($r): string => (string) json_encode($r), \App\Domain\Generation\DocRules\DocRules::all($current));
        $rules = array_values(array_filter(\App\Domain\Generation\DocRules\DocRules::all($after), static fn ($r): bool => is_array($r) && ! in_array((string) json_encode($r), $old, true)));
        if ($rules === []) {
            return [];
        }
        $out = [];
        foreach (is_array($proposal->questions_json) ? $proposal->questions_json : [] as $q) {
            if (! is_array($q)) {
                continue;
            }
            $answer = (string) ($answers[(string) ($q['id'] ?? '')] ?? $q['recommended'] ?? '');
            if (preg_match('/→|->|＞/u', $answer) !== 1) {
                continue;
            }
            $hay = (string) ($q['text'] ?? '').' '.$answer;
            foreach ($rules as $rule) {
                $fields = \App\Domain\Generation\DocRules\DocRuleFields::byId($after->fields((string) ($rule['target'] ?? '')));
                foreach ((array) ($rule['mappings'] ?? []) as $m) {
                    $label = (string) ($fields[(string) ($m['target'] ?? '')]['label'] ?? '');
                    if (($m['source']['kind'] ?? '') === 'const' && mb_strlen($label) >= 2 && str_contains($hay, $label)) {
                        $out[] = '您选的「'.mb_substr(preg_replace('/（推荐）$/u', '', $answer), 0, 60).'」没照办：平台的生成规则不能按选项逐个对应，「'.$label.'」现在一律填「'.(string) ($m['source']['value'] ?? '').'」；要分开，可以生成后由处理人改，或者把两边的选项改成一样。';
                    }
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** 把回复里「没做到的：」下面那几行「- …」换成这份清单（没有就连标题一起去掉）；没有这一段就按老办法补在撤回提示前 */
    public static function rewriteUnmet(string $reply, array $lines): string
    {
        $rows = explode("\n", $reply);
        $at = array_search('没做到的：', $rows, true);
        if ($at === false) {
            return $lines === [] ? $reply : \App\Domain\Generation\Modify\ModifyHonesty::withLines($reply, $lines);
        }
        $end = $at + 1;
        while ($end < count($rows) && str_starts_with($rows[$end], '- ')) {
            $end++;
        }
        $new = array_map(static fn (string $l): string => '- '.$l, $lines);
        if ($lines === []) {
            $start = $at > 0 && trim($rows[$at - 1]) === '' ? $at - 1 : $at;
            array_splice($rows, $start, $end - $start);
        } else {
            array_splice($rows, $at + 1, $end - $at - 1, $new);
        }

        return implode("\n", $rows);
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
