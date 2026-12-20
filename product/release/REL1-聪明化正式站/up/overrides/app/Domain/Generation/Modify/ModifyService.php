<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Contract\ChoiceLiterals;
use App\Billing\UsageContext;
use App\Domain\Context\SessionContext;
use App\Domain\Context\UntrustedData;
use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\GenericMode;
use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\GenericDataFlows;
use App\Domain\Generation\Artifacts\RankingDataFlows;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Prompt\ModifyPrompt;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Domain\Generation\StudioCaps;
use App\Domain\Memory\MemoryPrompt;
use App\Domain\Requirements\ModifyRequirements;
use App\Domain\Requirements\RequirementEnforcer;
use App\Domain\Requirements\RequirementService;
use App\Models\AiGenBlueprint;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use App\Models\AiPattern;
use App\Tools\Binding\ToolCatalog;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 「选中几个字段，说一句话，AI 改」这条路。
 *
 * 它不是流水线里的一格，而是一条旁路：不改变阶段的线性顺序，只把蓝图改一版，
 * 然后把阶段指针拨回受影响的那一格，让流水线自己往下跑完（关联 → 产物 → 预检）。
 * 这样「改一个字段」和「第一次生成」走的是同一套下游逻辑，不会出现两份行为。
 *
 * 阶段指针拨到哪一格由改动性质决定：
 *  - 新增了表单 → 拨回 fields，因为新表单的字段得让模型生成一次；
 *  - 其余（改字段、改审批、改打印、改目录）→ 拨回 relations，
 *    产物会走确定性重展开，不会再花一次 token 重新选型。
 */
class ModifyService
{
    /** 带进提示词的历史对话条数。再多就只是在烧 token */
    private const HISTORY_LIMIT = 6;

    public function __construct(
        private readonly GenerationRunner $runner,
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
        private readonly PatternCatalog $patterns,
        private readonly DataFlowCatalog $dataFlows,
        private readonly ToolCatalog $toolCatalog = new ToolCatalog,
        private readonly ?RequirementService $requirementService = null,
    ) {}

    /** 这一轮在改哪个会话、这一轮的硬要求。catalogs() 换会话时重置，interpret() 用 */
    private ?AiGenSession $bound = null;

    private ?ModifyRequirements $requirements = null;

    /** 落库了、但不算对话内容的消息种类（TurnStream 写的进度和思考） */
    private const NOT_HISTORY = ['status', 'thinking'];

    /** 最近几轮对话的原文：模型回复里向客户要编号时，拿它和原话一起找候选 */
    private string $recent = '';

    /** 这一轮修改里，模型有几次只是在设平台没有的属性 */
    private int $unsupportedRounds = 0;

    /** W3：上一轮被驳回的那份操作集的指纹。修正轮吐出一模一样的东西，再修也是同样的错，不再花钱 */
    private ?string $failedSignature = null;

    /**
     * 这个人此刻能挂的 AI 小工具（平台开关、搭建权限、套餐都过，且工具已发布、企业共享）。
     * 不能用时返回空：提示词里完全不提，模型硬写 bind_ai_tool 也会被补丁器驳回。模型看的菜单和校验用的是同一份。
     *
     * @param  int|null  $userId  谁在操作；不传按当前请求 / 任务的操作人，再没有才算会话创建人
     * @return array<int, array<string, mixed>>
     */
    public function toolsFor(AiGenSession $session, ?int $userId = null): array
    {
        $companyId = (int) $session->company_id;
        $userId ??= app(UsageContext::class)->userId() ?? (int) $session->user_id;

        try {
            if (! app(StudioCaps::class)->aiTools($companyId, $userId)['available']) {
                return [];
            }
        } catch (Throwable $e) {
            // 权限 / 套餐查不到时按不能用处理
            Log::warning('ai.modify.tools_check_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return [];
        }

        return $this->toolCatalog->forCompany((int) $session->company_id);
    }

    /**
     * @param  array<string, mixed>  $selection  前端选区：{ kind, formKey?, ids[] }
     * @return array{
     *     record: AiGenBlueprint|null,
     *     reply: string,
     *     ops: array<int, array>,
     *     notes: array<int, array>,
     *     needs_clarification: bool,
     *     resume_stage: string|null
     * }
     *
     * @throws GenerationFailedException
     * @throws StageConflictException
     */
    public function modify(
        AiGenSession $session,
        string $instruction,
        array $selection = [],
        ?int $userId = null,
    ): array {
        if (! $session->isStudio()) {
            throw StageConflictException::studioOnly();
        }

        $phase = $session->phaseOrDerived();

        if (! $phase->acceptsModify()) {
            throw StageConflictException::modifyNotAllowed($phase->label());
        }

        $current = $this->blueprints->latest($session);

        // W3：老蓝图里拿选项英文 key 比较的公式（「[体检结论] = "recheck"」永远不成立）趁这次修改顺手纠正，
        // 改在「改之前」的底稿上，不算进这次的改动清单；随这次保存、同步一起落到平台
        $repaired = ChoiceLiterals::repairForms($current->forms());
        if ($repaired['fixed'] !== []) {
            Log::info('ai.formula.choice_literals_fixed', ['session_id' => $session->id, 'count' => count($repaired['fixed'])]);
            $current = $current->with('forms', $repaired['forms']);
        }

        [$catalog, $flowCatalog] = $this->catalogs($session);

        $tools = $this->toolsFor($session, $userId);
        $prompt = new ModifyPrompt;
        $context = $this->context($session, $current, $instruction, $selection, $catalog, $flowCatalog, $tools);

        // 阶段指针原地不动地抢锁：修改可以在任何相位发生，把 stage 改掉会让
        // 用户刷新页面后看到一个莫名其妙倒退了的进度条
        $entryStage = $session->stage;
        $session = $this->sessions->beginGeneration($session, $entryStage);

        // 先把他说的话记下来，再去跑模型。生成失败时这句话也得留在对话里 ——
        // 否则用户看到的是「我说的话没了，只剩一条报错」
        $this->sessions->recordUserSay($session, $entryStage, $instruction, $selection);

        try {
            $outcome = $this->runner->run(
                $session,
                $entryStage,
                $prompt->system($context),
                $prompt->user($context),
                fn (array $json): array => $this->interpret($current, $json + ['__instruction' => $instruction], $catalog, $flowCatalog, $selection, $tools),
                // 硬要求没做到时会打回一次，多给一轮，免得挤掉「操作不合法」的修正机会
                $prompt->options($context) + ($this->requirements?->set['items'] === [] ? [] : ['max_repair_rounds' => (int) config('deepseek.max_repair_rounds') + 1]),
            );
        } catch (GenerationFailedException $e) {
            $this->sessions->failGeneration($session, $e->getMessage());

            throw $e;
        }

        $value = $outcome['value'];
        $ack = LastChange::acknowledge($session, $instruction);

        if ($value['needs_clarification'] || $value['patched']['applied'] === 0) {
            // 什么都没改、要的又是对话里做不到的平台能力：不许留「已设置好」这类话，照实说做不到和在哪配
            $gaps = CapabilityGaps::unmet($instruction, ChangeDiff::between($current, $current, $catalog), $current);

            if ($gaps !== []) {
                $lead = preg_match('/(已(经)?(加|设|配|开|改|做|添|建|帮)|设置好|配好|加好|弄好|搞定|没问题了)/u', (string) $value['reply']) === 1 ? '' : trim((string) $value['reply']);
                $value['reply'] = trim(($lead !== '' ? $lead."\n" : '').'这次系统里没有改动。'."\n".implode("\n", array_column($gaps, 'text')));
            }

            // 复测 D4 · N3：「那就先手填吧」→「师傅接单时自己填上就行」，其实那一步填不了、总费用是自动算的。按系统现在的样子更正
            // 反问（带问号）不动，那是在跟他确认，不是在说现状
            $corrections = preg_match('/[？?]/u', (string) $value['reply']) === 1 ? [] : ModifyHonesty::fillCorrections((string) $value['reply'], $current);
            if ($corrections !== []) {
                $value['reply'] = "按系统现在的样子照实说：\n- ".implode("\n- ", $corrections)."\n这次系统里没有改动。";
            }

            // 复测 D4 · N2：要配色、图表样式而这一轮什么都没改：告诉他怎么说就能改看板（W1 之后能改了），平台没有的图照实说
            if (\App\Domain\Generation\Chat\ProposalService::asksForStyling($instruction) && ! str_contains((string) $value['reply'], '问数')) {
                $value['reply'] = trim($value['reply']."\n\n".\App\Domain\Generation\Chat\ProposalService::STYLING_NOTE);
            }

            if ($ack !== '') {
                $value['reply'] = $ack."\n".$value['reply'];
            }

            return $this->commit($session, $current, $value, $selection, $entryStage, $userId);
        }

        $after = $value['patched']['blueprint'];
        $diff = ChangeDiff::between($current, $after, $catalog)->fallbackTo($value['patched']['notes'], $value['patched']['applied']);
        $locks = RequirementLocks::load($session);
        $guard = ChangeGuard::inspect($current, $after, $diff, $locks, $instruction, $catalog, $selection);

        // F5（HK5 H7）：目录阶段（目录排好、字段还没生成）删的只是目录里的名字，没有字段、数据可丢 ——
        // 和规则改目录一致：直接生效、能撤回，不出确认卡；回复里说一句怎么撤回
        $outlineOnly = \App\Domain\Generation\Chat\OutlineEdit::stageFits($session, $current);

        // 会丢东西：先不落地，列清楚丢什么，等他说「可以」
        if ($guard['losses'] !== [] && ! $outlineOnly) {
            return $this->parkForConfirmation($session, $entryStage, $instruction, $selection, $value['ops'], $guard['losses'], $diff, $after, $userId, $ack);
        }

        // 复测 D4 · N2 / N3 / N7：做不到的（配色）、没提就改的（顺带加必填项）、名不副实的（公式项改名）都要说出来，进对账结果
        $notes = is_array($value['patched']['notes'] ?? null) ? $value['patched']['notes'] : [];
        $review = ModifyHonesty::review($current, $after, $diff, $instruction, $selection, $notes);
        $lead = (string) ($value['model_reply'] ?? '');
        $lead = $review['unmet'] === [] && ModifyHonesty::leadMatches($lead, $diff, $notes) ? $lead : '';

        $report = ExecutionReport::build($current, $after, $diff, $instruction, [], [], $guard['overridden'], $lead, (string) ($value['program_notes'] ?? ''));
        $report['reply'] = ModifyHonesty::withLines($report['reply'], $review['unmet'], $review['info']);
        $report['audit']['unmet'] = array_values(array_unique([...$report['audit']['unmet'], ...$review['unmet']]));
        $value['reply'] = ($ack !== '' ? $ack."\n" : '').$report['reply'];
        if ($outlineOnly && count($after->formColumns()) < count($current->formColumns())) {
            $value['reply'] = rtrim($value['reply'])."\n去错了可以说「撤回」，目录会回到刚才的样子。";
        }

        return $this->commit($session, $current, $value, $selection, $entryStage, $userId,
            $this->changePayload($locks, $diff, $after, $instruction, $report['audit']));
    }

    /**
     * 改完之后存在那条消息上的：最新的需求锁、对账结果、改了什么（「改错了」时用来认账）。
     *
     * @param  array{unmet: list<string>, changes: int}  $audit
     * @return array<string, mixed>
     */
    public function changePayload(RequirementLocks $locks, ChangeDiff $diff, Blueprint $after, string $said, array $audit): array
    {
        return $locks->merge($diff, $said)->toPayload() + [
            ExecutionReport::PAYLOAD_KEY => $audit,
            // F4（HK4 L6）：原来只存前 20 条，回复里却说一共 25 处；改动清单整份存（上限 200 防超大）
            LastChange::PAYLOAD_KEY => array_slice([...$diff->lines(), ...$diff->chainLines($after)], 0, 200),
        ];
    }

    /**
     * 破坏性改动先停在桌上：做成一张待确认的方案，回复里列出会丢掉什么。
     * 用户回「可以」（或点同意）就走方案的同意路径执行；那时已确认过的丢失不再重复问。
     *
     * @param  list<array>  $ops
     * @param  list<string>  $losses
     * @return array<string, mixed>
     */
    public function parkForConfirmation(
        AiGenSession $session,
        Stage $entryStage,
        string $instruction,
        array $selection,
        array $ops,
        array $losses,
        ChangeDiff $diff,
        Blueprint $after,
        ?int $userId,
        string $lead = '',
    ): array {
        $text = ($lead !== '' ? $lead."\n\n" : '').ChangeGuard::confirmText($losses, $diff, $after);
        $phase = $session->phaseOrDerived();

        $proposal = AiGenProposal::query()->create([
            'session_id' => $session->id,
            'version' => 1,
            'status' => AiGenProposal::STATUS_PENDING,
            'instruction' => $instruction,
            'selection_json' => $selection === [] ? null : $selection,
            'analysis_json' => ['analysis' => $text, 'assumptions' => [], 'confirmed_losses' => ChangeGuard::fingerprints($losses), 'kind' => 'confirm_destructive'],
            'plan_json' => [
                'summary' => '确认后执行（会丢掉 '.count($losses).' 处）',
                'items' => array_map(static fn (string $l): array => ['title' => $l, 'detail' => ''], array_slice($diff->lines(), 0, 12)),
            ],
            'ops_json' => array_values(array_map(static fn ($op) => is_array($op) ? self::publicOp($op) : $op, $ops)),
            'questions_json' => [],
            'created_by' => $userId,
        ]);

        $session->update([
            'stage' => $entryStage->value,
            'status' => SessionStatus::Active->value,
            'phase' => $phase->value,
            'last_error' => null,
        ]);

        $message = $this->sessions->recordMessage($session, $entryStage, 'system', $text);
        $message->update(['proposal_id' => $proposal->id, 'selection_json' => $selection === [] ? null : $selection]);

        return [
            'record' => null,
            'reply' => $text,
            'ops' => [],
            'notes' => [],
            'needs_clarification' => true,
            'resume_stage' => null,
            'proposal' => $proposal,
            'confirm_losses' => $losses,
        ];
    }

    /**
     * 撤回最近一次 AI 改动：回到它之前的那一版。给对话里「撤回」「改回去」用（路由由对话入口接）。
     *
     * @return array{reverted: bool, reply: string}
     */
    /**
     * 撤回最近一次 AI 改动。
     *
     * 已发布的系统和普通修改走同一条路：撤回只是存一版新蓝图，相位保持「已发布」，
     * 用户点「同步到系统」时按「最新版 vs 已发布版」的差异同步进租户库，不在这里另起一趟同步。
     * 撤回会让已发布系统少掉单据、填写项、审批步骤（里面可能已经有人录了数据）时，先确认一次：
     * 第一次说「撤回」只列出会丢的，再说一次「撤回」（或「确定撤回」）才真撤。
     *
     * @return array{reverted: bool, reply: string, needs_confirm?: bool, version?: int}
     */
    public function undoLastChange(AiGenSession $session, ?int $userId = null, ?string $text = null): array
    {
        // 复测 D4 · N6：「撤错了，恢复回去」是要把刚才的撤回再恢复。对话入口只传会话不传原话时，取他刚说的那句
        $text ??= (string) \App\Models\AiGenMessage::query()->where('session_id', $session->id)->where('role', 'user')
            ->where('is_conversation', true)->orderByDesc('id')->value('content');

        if (LastChange::wantsRedo($session, $text)) {
            return $this->redoLastUndo($session, $userId);
        }

        $message = LastChange::latest($session);
        $record = $message === null ? null : AiGenBlueprint::query()->whereKey($message->blueprint_id)->first();
        $previous = $record === null ? null : AiGenBlueprint::query()
            ->where('session_id', $session->id)
            ->where('version', '<', $record->version)
            ->orderByDesc('version')
            ->first();

        if ($previous === null) {
            return ['reverted' => false, 'reply' => '最近没有可以撤回的改动。'];
        }

        $published = $session->phaseOrDerived()->isPublished();

        if ($published) {
            $latest = $this->blueprints->latestRecord($session);
            $now = Blueprint::fromArray(($latest ?? $record)->blueprint_json);
            $back = Blueprint::fromArray($previous->blueprint_json);
            $losses = array_values(array_filter(array_map(
                static fn (array $i): string => (string) $i['loss'],
                ChangeDiff::between($now, $back)->losses(),
            )));
            $asked = (int) (($message->payload_json['undo_confirm'] ?? 0));

            if ($losses !== [] && $asked !== (int) $previous->id) {
                // 记在那条改动消息上（回复由对话入口照常记一条），再说一次「撤回」时认出来已经问过
                $message->update(['payload_json' => array_replace($message->payload_json, ['undo_confirm' => (int) $previous->id])]);

                return ['reverted' => false, 'needs_confirm' => true, 'reply' => "撤回这一步会让正在用的系统少掉下面这些，里面已经录的数据也会跟着看不到：\n"
                    .implode("\n", array_map(static fn (string $l, int $i): string => ($i + 1).'. '.$l, $losses, array_keys($losses)))
                    ."\n确定撤回，再说一句「确定撤回」；不撤了就不用管。"];
            }
        }

        $before = $this->blueprints->latestRecord($session);
        $this->sessions->revertTo($session, $previous, $userId);
        $after = $this->blueprints->latestRecord($session->refresh());
        // 记下撤回前、撤回后各是哪一版：「撤错了，恢复回去」时回到撤回前那一版
        $message->update(['payload_json' => array_replace($message->payload_json, [
            'undone' => true,
            'undo_from' => $before?->id,
            'undo_result' => $after?->id,
        ])]);

        $reply = '已撤回上一步的改动，'.($published ? '工作台' : '系统').'回到了第 '.$previous->version.' 版的样子。'
            .($published ? '正在用的系统还没变，点「同步到系统」后才会改过去。' : '');

        return ['reverted' => true, 'reply' => $reply, 'version' => (int) $previous->version];
    }

    /**
     * 把刚才的撤回再恢复（重做一次）：回到撤回之前的那一版，存成新的一版，这次改动又可以撤回。
     * 撤回之后又改过别的，就不直接恢复（会冲掉后面的改动），照实说。
     *
     * @return array{reverted: bool, reply: string, version?: int, redone?: bool}
     */
    public function redoLastUndo(AiGenSession $session, ?int $userId = null): array
    {
        $message = LastChange::latestUndone($session);
        $latest = $this->blueprints->latestRecord($session);

        if ($message === null || $latest === null) {
            return ['reverted' => false, 'reply' => '最近没有撤回过的改动，没有可以恢复的。'];
        }

        $payload = $message->payload_json;
        $result = (int) ($payload['undo_result'] ?? 0);

        if ($result > 0 && $result !== (int) $latest->id) {
            return ['reverted' => false, 'reply' => '撤回之后又改过别的，直接恢复会把后面的改动一起冲掉，这次先没动。要的话把刚才撤掉的那处再说一遍，我重新改上。'];
        }

        $from = (int) ($payload['undo_from'] ?? 0);
        $target = $from > 0
            ? AiGenBlueprint::query()->where('session_id', $session->id)->whereKey($from)->first()
            // 以前的撤回没记「撤回前是哪一版」：撤回总是紧接着存一版，前一版就是撤回前的样子
            : AiGenBlueprint::query()->where('session_id', $session->id)->where('version', '<', $latest->version)->orderByDesc('version')->first();

        if ($target === null) {
            return ['reverted' => false, 'reply' => '找不到撤回之前的那一版，没法直接恢复。把刚才撤掉的那处再说一遍，我重新改上。'];
        }

        $published = $session->phaseOrDerived()->isPublished();
        $next = (int) $latest->version + 1;
        $reply = '已恢复刚才撤回的改动，'.($published ? '工作台' : '系统').'回到了撤回之前的样子（存成第 '.$next.' 版）。'
            .($published ? '正在用的系统还没变，点「同步到系统」后才会改过去。' : '')
            .'要再撤回就说「撤回」。';

        $this->sessions->revertTo($session, $target, $userId, $reply, true);
        $message->update(['payload_json' => array_replace($payload, ['undone' => false, 'redone' => true, 'undo_from' => null, 'undo_result' => null])]);

        return ['reverted' => true, 'redone' => true, 'reply' => $reply, 'version' => $next];
    }

    /**
     * 模型看到的菜单和补丁器校验用的目录必须是同一份：菜单里列了
     * risk_notice_card，校验却拿通用目录去查，模型只会被连拒两轮后
     * 退回 standard_document —— 行业版式就这样被绕过去了。
     *
     * @return array{0: PatternCatalog, 1: DataFlowCatalog}
     */
    public function catalogs(AiGenSession $session): array
    {
        $this->bound = $session;
        $this->requirements = null;
        $this->unsupportedRounds = 0;
        $this->failedSignature = null;
        $this->recent = '';

        $pack = $session->knowledgePack();
        $flows = $this->dataFlows->withExpertFlows($pack->dataFlows());

        // 和产物阶段同一份目录（ArtifactsService::dataFlowCatalogFor）：通用模式现推的「按分类统计」也认，
        // 否则系统里已有的 generic_ 报表在对话里既改不了也删不掉
        try {
            if (($pack->isEmpty() || ($session->isStudio() && ExpertTeam::lead($session) === null)) && GenericMode::dataFlowsEnabled()) {
                $flows = $flows->withExpertFlows(GenericDataFlows::definitions($this->blueprints->latest($session)));
            }
        } catch (Throwable) {
            // 还没有蓝图（目录前）时没有可推的
        }

        return [
            $this->patterns->withExpertTemplates($pack->printTemplates()),
            $flows,
        ];
    }

    /**
     * 改动类提示词共用的上下文：目录树、选区、选区细节、最近对话、版式菜单、行业知识。
     * 方案流（先分析再出方案）和直接修改看的是同一份材料，差别只在系统提示词。
     *
     * @param  array<string, mixed>  $selection
     * @return array<string, mixed>
     */
    public function context(
        AiGenSession $session,
        Blueprint $current,
        string $instruction,
        array $selection,
        PatternCatalog $catalog,
        DataFlowCatalog $flowCatalog,
        ?array $tools = null,
    ): array {
        $set = $this->requirementService()->forTurn($session, $current, $instruction, $selection);
        $this->bound = $session;
        $this->requirements = new ModifyRequirements($set);
        $this->recent = $this->recentText($session);

        return [
            'instruction' => $instruction,
            // 已发布的系统：转审批这类改栏目类型的操作补丁器会直接拦，提示词按这个说清楚
            'published' => $session->phaseOrDerived()->isPublished(),
            'ai_tools_text' => ToolCatalog::promptText($tools ?? $this->toolsFor($session)),
            'app_name' => $current->appName(),
            'columns_text' => $this->columnsText($current),
            'selection_text' => $this->selectionText($current, $selection),
            'selection_detail' => $this->selectionDetail($current, $selection),
            'history_text' => $this->historyText($session),
            'field_types' => FieldTypeVocabulary::promptReference(),
            'approval_menu' => $catalog->menuFor(AiPattern::KIND_APPROVAL_FLOW),
            'print_menu' => $catalog->menuFor(AiPattern::KIND_PRINT_TEMPLATE),
            // 排名 / 按某一项统计：任何表单都能用的通用版式（狠测 P2 B3、R3），和系统里已有的报表一起并进菜单，方案流（ProposalPrompt）也看得到
            // F5（HK5 H5）：版式菜单（跟着专家走、各会话一样）和「系统里已有的统计报表」（每个系统不同）分开放：
            // 后者挪到系统提示词最后，前面那一大段（操作词汇等）各会话一字不差，模型那边的缓存才命中得上
            'data_flow_menu' => trim(implode("\n", array_filter([
                $flowCatalog->menu(),
                RankingDataFlows::menu(),
            ]))),
            'existing_flows_text' => ($existing = self::existingFlowsText($current)) === '' ? '' : "系统里已有的统计报表（改、删用这里的 flowCode）：\n".$existing,
            'rank_menu' => RankingDataFlows::menu(),
            'persona' => $session->expert?->persona,
            'knowledge_text' => trim($this->knowledgeText($session, $current, $selection)
                .(class_exists(ExpertTeam::class) ? "\n\n".ExpertTeam::chatKnowledge($session, $instruction) : '')),
            'reference_text' => $this->referenceText($session, $current, $instruction, $selection, $set),
            // 复测 D4 · N3：回答「谁来填」时按系统现在的样子（每张单子的填写项、审批每一步能填哪几项），别凭印象
            'forms_facts' => \App\Domain\Generation\Chat\CapabilityAnswer::systemFacts($current, $instruction."\n".$this->recent),
            'asks_styling' => \App\Domain\Generation\Chat\ProposalService::asksForStyling($instruction),
            // W1：看板清单（dashboardKey、组件编号、主题；说到看板 / 图表时带组件明细和取数字段）
            'dashboards_text' => Ops\DashboardDescriber::overview($current, $instruction),
        ];
    }

    /**
     * 把一份已经试应用过的操作集落成蓝图版本。
     *
     * 直接修改和「同意方案」都走这里：版本怎么存、阶段指针拨到哪、消息怎么记，
     * 只能有一份规则。调用方要自己先 beginGeneration 抢到锁。
     *
     * @param  array{reply: string, ops: array<int, array>, needs_clarification: bool, patched: array}  $value
     * @return array<string, mixed>
     */
    public function commit(
        AiGenSession $session,
        Blueprint $current,
        array $value,
        array $selection,
        Stage $entryStage,
        ?int $userId,
        array $payload = [],
    ): array {
        $patched = $value['patched'];
        $phase = $session->phaseOrDerived();

        // 模型选择反问、或者一条都没应用：不产生蓝图版本，会话回到原样
        if ($value['needs_clarification'] || $patched['applied'] === 0) {
            $session->update([
                'stage' => $entryStage->value,
                'status' => SessionStatus::Active->value,
                'phase' => $phase->value,
                'last_error' => null,
            ]);

            $this->sessions->recordMessage($session, $entryStage, 'system', $value['reply']);

            return [
                'record' => null,
                'reply' => $value['reply'],
                'ops' => $value['ops'],
                'notes' => $patched['notes'],
                'needs_clarification' => true,
                'resume_stage' => null,
            ];
        }

        $resume = $this->resumeStageFor($session, $patched);

        // 目录还没确认：这一轮只是把目录改了一版，人还得再看一眼才算数
        $stillOutlining = $resume === null;
        $recordStage = $stillOutlining ? Stage::Outline : $resume;

        // F5（HK5 H1 / H4）：目录阶段改目录（对话直改、方案卡同意都走这里）——
        // 某块业务的表删光了就同步取消勾选（和规则 / 手工改目录同一套）；改完会话仍是「等确认目录」，不改成 active
        $outlineOnly = $stillOutlining && \App\Domain\Generation\Chat\OutlineEdit::stageFits($session, $current);
        if ($outlineOnly && $patched['blueprint'] instanceof Blueprint) {
            // 以改后的模块表为准（模型可能也动了模块），只拿改前的目录来比哪块被删光了
            $synced = \App\Domain\Generation\Stages\OutlineService::syncModuleSelection($patched['blueprint']->with('columns', $current->columns()), $patched['blueprint']->columns());
            $patched['blueprint'] = $patched['blueprint']->with('modules', $synced->modules());
        }
        $awaitOutline = $outlineOnly && $patched['blueprint'] instanceof Blueprint
            && $patched['blueprint']->formColumns() !== [] && $patched['blueprint']->forms() === [];

        // 蓝图存在「被改动的那一格」名下：撤回时阶段指针能跟着一起回去
        $record = $this->blueprints->save($session, $recordStage, $patched['blueprint'], 'ai', $userId);

        // 蓝图版本本身就是这次改动的确认，不需要再等人点一次。
        // 目录是唯一的例外：确认它是用户的动作，不能替他按掉。
        if (! $stillOutlining) {
            $this->blueprints->confirm($record);
        }

        $session->update([
            'stage' => $recordStage->value,
            'status' => $awaitOutline ? SessionStatus::AwaitingConfirmation->value : SessionStatus::Active->value,
            'phase' => match (true) {
                // 已发布的系统保持已发布：改完要同步租户库，不是重新走一遍发布
                $phase->isPublished() => SessionPhase::Published->value,
                $stillOutlining => SessionPhase::Clarified->value,
                default => SessionPhase::Generating->value,
            },
            'last_error' => null,
        ]);

        $message = $this->sessions->recordMessage($session, $recordStage, 'system', $value['reply']);
        $message->update([
            'blueprint_id' => $record->id,
            'selection_json' => $selection === [] ? null : $selection,
            'ops_json' => $value['ops'],
        ] + ($payload === [] ? [] : ['payload_json' => array_replace(is_array($message->payload_json) ? $message->payload_json : [], $payload)]));

        return [
            'record' => $record,
            'reply' => $value['reply'],
            'ops' => $value['ops'],
            'notes' => $patched['notes'],
            'needs_clarification' => false,
            'resume_stage' => $resume?->value,
        ];
    }

    /**
     * 改完之后流水线该从哪一格接着跑。
     *
     * 返回 null 表示「哪儿也不跑」—— 目录还没经人确认，下游一个字段都还没有，
     * 这时候把阶段指针推到 relations 只会让流水线撞上「上游未确认」并停在
     * generating 相位上：确认目录的卡片消失了，指令也下不了，用户彻底卡死。
     *
     * 往下游拨的时候也不能只看「有没有新增表单」。字段那一格没有已确认的蓝图
     * 时（目录刚确认、流水线还没开跑），relations 同样无从谈起，必须从 fields
     * 重新来过。
     */
    private function resumeStageFor(AiGenSession $session, array $patched): ?Stage
    {
        if ($this->blueprints->latestConfirmed($session, Stage::Outline) === null) {
            return null;
        }

        if ($patched['effects']['forms_added'] !== []) {
            return Stage::Fields;
        }

        return $this->blueprints->latestConfirmed($session, Stage::Fields) === null
            ? Stage::Fields
            : Stage::Relations;
    }

    /**
     * @return array{value: array|null, validation: ValidationResult}
     */
    /**
     * 把模型吐出的操作集校验并试应用；公开给方案流复用（方案被同意时走同一条校验与落地路径）。
     *
     * @param  array<string, mixed>  $selection
     * @return array{value: array|null, validation: ValidationResult}
     */
    public function interpret(Blueprint $current, array $json, PatternCatalog $catalog, DataFlowCatalog $flowCatalog, array $selection = [], array $tools = []): array
    {
        $validation = ModifyOps::validateShape($json);

        if (! $validation->passed()) {
            return ['value' => null, 'validation' => $validation];
        }

        $requirements = $this->requirementsFor($current, $selection);
        $ops = array_values($json['ops']);

        if ($requirements !== null) {
            // 模型只写引用，选项由程序从附件里取
            $resolved = $requirements->resolve($current, $ops);
            $ops = $resolved['ops'];

            if ($resolved['errors'] !== [] && $requirements->shouldRedo()) {
                return ['value' => null, 'validation' => self::unmet($validation, $resolved['errors'])];
            }
        }

        $needsClarification = (bool) ($json['needs_clarification'] ?? false);
        $reply = trim((string) ($json['reply'] ?? ''));

        // 用户说得清清楚楚、字段也对得上，模型却反问或者什么都不改：打回一次，还不改就由程序直接改
        $verified = null;

        if (($needsClarification || $ops === []) && $requirements !== null && $requirements->isClear($current, $selection)) {
            $verified = $requirements->verify($current, [], [], $selection);

            if ($verified['ops'] !== []) {
                if ($requirements->shouldRedo()) {
                    return ['value' => null, 'validation' => self::unmet($validation, $verified['errors'] !== [] ? $verified['errors']
                        : ['用户的要求已经很明确（见【用户的硬要求】），不要反问，直接给出操作。'])];
                }

                $fixed = (new BlueprintPatcher($catalog, $flowCatalog, $tools, $this->published()))->apply($current, $verified['ops']);

                if ($fixed['applied'] > 0) {
                    $held = self::heldBack($fixed['validation']);

                    return ['value' => [
                        'reply' => trim(ModifyRequirements::appendTo('已按你的要求调整。', $verified)."\n".$held),
                        'model_reply' => '',
                        'program_notes' => trim(ModifyRequirements::appendTo('', $verified)."\n".$held),
                        'ops' => $verified['ops'],
                        'needs_clarification' => false,
                        'patched' => $fixed,
                    ], 'validation' => $validation];
                }
            }
        }

        if ($needsClarification || $ops === []) {
            if ($verified !== null && $verified['lines'] !== []) {
                // 已经是用户要的样子了，或者差的是用户还没给的信息：照实说
                $reply = ModifyRequirements::appendTo($needsClarification ? '' : $reply, $verified);
            }

            if ($verified !== null && isset($fixed)) {
                $reply = trim($reply."\n".self::heldBack($fixed['validation']));
            }

            // 护栏：绝不让客户报编号。回复里在要编号的，换成用业务名称列候选让他点选
            $reply = $reply !== '' ? FieldLocator::scrubReply($reply, $current, (string) ($json['__instruction'] ?? ''), $this->recent) : '';

            return [
                'value' => [
                    'reply' => $reply !== '' ? $reply : self::guessQuestion($current, $selection, $json),
                    'ops' => [],
                    'needs_clarification' => true,
                    'patched' => [
                        'blueprint' => $current,
                        'notes' => [],
                        'applied' => 0,
                        'effects' => ['forms_added' => [], 'forms_changed' => [], 'flows_patched' => [], 'columns_changed' => false],
                    ],
                ],
                'validation' => $validation,
            ];
        }

        $patched = (new BlueprintPatcher($catalog, $flowCatalog, $tools, $this->published()))->apply($current, $ops, $selection);

        // 有操作被拒就把拒绝原因回灌给模型，让它在同一轮里改对
        if (! $patched['validation']->passed()) {
            // 第二次还在设平台没有的属性：不再空转，用业务话告诉用户能怎么做（复测 R9）
            if (self::onlyUnsupported($patched['validation']) && ++$this->unsupportedRounds >= 2) {
                return ['value' => [
                    'reply' => self::unsupportedReply($patched['validation'], (string) ($json['__instruction'] ?? '')),
                    'model_reply' => '',
                    'program_notes' => '',
                    'ops' => [],
                    'needs_clarification' => true,
                    'patched' => ['blueprint' => $current, 'notes' => [], 'applied' => 0,
                        'effects' => ['forms_added' => [], 'forms_changed' => [], 'flows_patched' => [], 'columns_changed' => false]],
                ], 'validation' => new ValidationResult];
            }

            // W3 · 大系统验证问题 1：修正轮的输出和上一轮一字不差（实测三轮都是同一份 2753 token），再回灌也一样。
            // 立刻停：能落的先落，落不了的用人话说清楚；一条都落不了就照实说，不再花第三次钱
            $signature = md5((string) json_encode($ops, JSON_UNESCAPED_UNICODE));

            if ($this->failedSignature !== $signature) {
                $this->failedSignature = $signature;

                return ['value' => null, 'validation' => $validation->merge($patched['validation'])];
            }

            $stuck = self::stuckLines($patched['validation'], $patched['blueprint']);

            if ($patched['applied'] === 0) {
                Log::info('ai.modify.repeat_stop', ['applied' => 0, 'errors' => count($patched['validation']->errors())]);

                return ['value' => [
                    'reply' => "这次系统里没有改动：我连着两次给出的改法都卡在同一处，再试也一样，就先停下了，没有再多花点数。\n- ".implode("\n- ", $stuck)
                        ."\n可以换个说法，或者分两句说：先说要建的单据，再说要加的项。",
                    'model_reply' => '',
                    'program_notes' => '',
                    'ops' => [],
                    'needs_clarification' => true,
                    'held' => $stuck,
                    'patched' => ['blueprint' => $current, 'notes' => [], 'applied' => 0,
                        'effects' => ['forms_added' => [], 'forms_changed' => [], 'flows_patched' => [], 'columns_changed' => false]],
                ], 'validation' => new ValidationResult];
            }

            Log::info('ai.modify.repeat_stop', ['applied' => $patched['applied'], 'errors' => count($patched['validation']->errors())]);
            $dropped = self::rejectedIndexes($patched['validation']);
            $ops = array_values(array_diff_key($ops, array_flip($dropped)));
            $patched['validation'] = new ValidationResult;
            $stuckNote = "下面这几处没做成（连着两次都卡在这里，先停下没再多花点数）：\n- ".implode("\n- ", $stuck);
        }

        $reply = $reply !== '' ? FieldLocator::scrubReply($reply, $patched['blueprint'], (string) ($json['__instruction'] ?? ''), $this->recent) : '';
        $modelReply = $reply;
        $programNotes = '';
        $reply = $reply !== '' ? $reply : '已按你的要求调整。';

        if ($requirements !== null) {
            $verified = $requirements->verify($patched['blueprint'], $patched['effects']['forms_changed'], $patched['effects']['forms_added'], $selection);

            if ($verified['errors'] !== [] && $requirements->shouldRedo()) {
                return ['value' => null, 'validation' => self::unmet($validation, $verified['errors'])];
            }

            if ($verified['ops'] !== []) {
                // 重做过还不对（或者只差选项、必填、默认值）：程序直接改。用户原话要求的，不受选区限制
                $fixed = (new BlueprintPatcher($catalog, $flowCatalog, $tools, $this->published()))->apply($patched['blueprint'], $verified['ops']);
                $patched = self::mergePatched($patched, $fixed);
                $ops = [...$ops, ...$verified['ops']];
                $held = self::heldBack($fixed['validation']);
            }

            $reply = trim(ModifyRequirements::appendTo($reply, $verified)."\n".($held ?? ''));
            $programNotes = trim(ModifyRequirements::appendTo('', $verified)."\n".($held ?? ''));
        }

        // 动过审批的单据：分派 / 整改 / 复查这类处理步骤补上该填的项，不然插进去了也什么都填不了
        $steps = StepFields::fill($patched['blueprint'], array_values(array_map('strval', (array) $patched['effects']['flows_patched'])));

        if ($steps['ops'] !== []) {
            $filled = (new BlueprintPatcher($catalog, $flowCatalog, $tools, $this->published()))->apply($patched['blueprint'], $steps['ops']);

            if ($filled['applied'] > 0) {
                $patched = self::mergePatched($patched, $filled);
                $ops = [...$ops, ...$steps['ops']];
            }
        }

        // R2：用户原话要「X 完了自动生成 Y」，模型却没给 set_doc_rule：程序按原话补一条（同名项自动带过去）
        // 方案流的试应用没有 __instruction（会影响别的兜底），用 __doc_said 只给这一处
        $docOps = \App\Domain\Generation\DocRules\DocRuleSaid::missingOps($patched['blueprint'], (string) ($json['__instruction'] ?? $json['__doc_said'] ?? ''));

        if ($docOps !== []) {
            $docFilled = (new BlueprintPatcher($catalog, $flowCatalog, $tools, $this->published()))->apply($patched['blueprint'], $docOps);

            if ($docFilled['applied'] > 0) {
                $patched = self::mergePatched($patched, $docFilled);
                $ops = [...$ops, ...$docOps];
            }
        }

        if ($steps['missing'] !== []) {
            $programNotes = trim($programNotes."\n".implode("\n", $steps['missing']));
            $reply = trim($reply."\n".implode("\n", $steps['missing']));
        }

        // 拆表时新单据上的审批步骤要等字段生成后才配：照实说一句，不让回复说成已经配好
        $deferred = array_values(array_unique(array_map(
            static fn (array $n): string => (string) $n['message'],
            array_filter($patched['notes'], static fn ($n): bool => is_array($n) && in_array($n['code'] ?? '', ['modify.flow_deferred', 'modify.op_deferred'], true)),
        )));

        if ($deferred !== []) {
            $programNotes = trim($programNotes."\n".implode("\n", $deferred));
            $reply = trim($reply."\n".implode("\n", $deferred));
        }

        if (isset($stuckNote)) {
            $programNotes = trim($programNotes."\n".$stuckNote);
            $reply = trim($reply."\n".$stuckNote);
        }

        return [
            'value' => [
                'reply' => $reply,
                'model_reply' => $modelReply,
                'program_notes' => $programNotes,
                'ops' => array_map(static fn ($op) => is_array($op) ? self::publicOp($op) : $op, array_values($ops)),
                'needs_clarification' => false,
                'patched' => $patched,
                // 方案流用：哪几条操作被拿掉了（下标按模型给的顺序），同意时不再执行它们
                'dropped_ops' => $dropped ?? [],
                'held' => $stuck ?? [],
            ],
            'validation' => $validation,
        ];
    }

    /**
     * 驳回原因换成人话：编号换成名字，去掉「ops.N」这类内部写法。
     *
     * @return list<string>
     */
    public static function stuckLines(ValidationResult $validation, Blueprint $blueprint): array
    {
        $names = [];

        foreach ($blueprint->columns() as $column) {
            $names[(string) ($column['key'] ?? '')] = '「'.(string) ($column['name'] ?? '').'」';
        }

        $lines = [];

        foreach ($validation->errors() as $issue) {
            $message = $issue instanceof ValidationIssue ? $issue->message : (string) ($issue['message'] ?? '');
            $message = (string) preg_replace_callback('/\b(frm|grp|flow)_[A-Za-z0-9_]+\b/', static fn (array $m): string => $names[$m[0]] ?? '这张新单据', $message);
            $message = (string) preg_replace('/\b(fld|appr|cond)_\w+\b/', '那一项', $message);
            $message = str_replace(['「「', '」」'], ['「', '」'], $message);

            if ($message !== '') {
                $lines[$message] = \App\Support\Text::rtrim($message, '。').'。';
            }
        }

        return array_slice(array_values($lines), 0, 4);
    }

    /** @return list<int> 被驳回的操作下标（ops.N） */
    private static function rejectedIndexes(ValidationResult $validation): array
    {
        $out = [];

        foreach ($validation->errors() as $issue) {
            $path = $issue instanceof ValidationIssue ? (string) $issue->path : (string) ($issue['path'] ?? '');

            if (preg_match('/^ops\.(\d+)$/', $path, $m) === 1) {
                $out[] = (int) $m[1];
            }
        }

        return array_values(array_unique($out));
    }

    private static function onlyUnsupported(ValidationResult $validation): bool
    {
        $errors = $validation->errors();

        foreach ($errors as $issue) {
            $message = $issue instanceof ValidationIssue ? $issue->message : (string) ($issue['message'] ?? '');

            if (! str_contains($message, BlueprintPatcher::UNSUPPORTED_MARK)) {
                return false;
            }
        }

        return $errors !== [];
    }

    private static function unsupportedReply(ValidationResult $validation, string $instruction): string
    {
        if (preg_match('/(手机|太长|往下(划|滑|拉)|一页|折叠|收起|分页|翻页|太多了|密密麻麻)/u', $instruction) === 1) {
            return "这次系统里没有改动：平台的单据没有「折叠」「分页」这种开关，我设不上。\n"
                ."能让手机上填起来短一点的办法有这几种：\n"
                ."1. 把督导最常填的几项挪到最前面，其余的放后面；\n"
                ."2. 加几条分割线，把页面分成「基本信息」「问题明细」「备注」几段，找起来快；\n"
                ."3. 不常用的项改成选填，确实用不上的先不显示。\n"
                .'要我按哪种来改？回个数字就行，也可以都要。';
        }

        $first = $validation->errors()[0] ?? null;
        $message = $first instanceof ValidationIssue ? $first->message : '';

        return '这次系统里没有改动：'.\App\Support\Text::rtrim($message, '。').'。'."\n"
            .'能改的是名称、必填、只读、显示 / 不显示、说明、宽度、类型、选项、默认值这些。您想达到什么效果？我按能做的方式来改。';
    }

    private function published(): bool
    {
        return $this->bound?->phaseOrDerived()->isPublished() ?? false;
    }

    // ---------- 硬要求核对 ----------

    private function requirementService(): RequirementService
    {
        return $this->requirementService ?? app(RequirementService::class);
    }

    /**
     * 这一轮的硬要求。「同意方案」不经过 context()，这里按待定方案的原话补出来，而且后面没有模型可以重做，直接由程序改对。
     */
    private function requirementsFor(Blueprint $current, array $selection): ?ModifyRequirements
    {
        if ($this->requirements === null && $this->bound !== null) {
            $proposal = AiGenProposal::query()->where('session_id', $this->bound->id)->where('status', AiGenProposal::STATUS_PENDING)->latest('id')->first();

            if ($proposal !== null) {
                $this->requirements = new ModifyRequirements(
                    $this->requirementService()->forTurn($this->bound, $current, (string) $proposal->instruction, $selection),
                    canRedo: false,
                );
            }
        }

        return $this->requirements;
    }

    /** @param  list<string>  $errors */
    private static function unmet(ValidationResult $validation, array $errors): ValidationResult
    {
        foreach (array_slice($errors, 0, 12) as $message) {
            $validation->add(ValidationIssue::error('requirement.unmet', $message, 'ops', '照用户的硬要求改这一处，重新输出完整的操作集。'));
        }

        return $validation;
    }

    /**
     * 程序按硬要求代改时被补丁器拦下的（多半是改成选项却不知道有哪些选项）：不落占位，照实问一句。
     */
    private static function heldBack(mixed $validation): string
    {
        if (! $validation instanceof ValidationResult) {
            return '';
        }

        $lines = [];

        foreach ($validation->errors() as $issue) {
            $message = $issue instanceof ValidationIssue ? $issue->message : (string) ($issue['message'] ?? '');

            if (preg_match('/字段「([^」]+)」.*占位/u', $message, $m) === 1) {
                $lines[$m[1]] = '「'.$m[1].'」要改成选项，但还不知道有哪几种，这一项我先没动（不会给您留「选项1、选项2」这种空架子）。告诉我有哪几种，我马上加上。';
            } elseif (preg_match('/提醒|统计|排名/u', $message) === 1) {
                $lines[] = \App\Support\Text::rtrim($message, '。').'，这一项我没有加。';
            }
        }

        return implode("\n", array_values($lines));
    }

    /**
     * 模型什么都没说就反问：先按选区和话里的名字猜一个，带着推荐的改法去确认，不问「哪张表单、哪个字段」。
     */
    private static function guessQuestion(Blueprint $current, array $selection, array $json): string
    {
        $text = (string) ($json['__instruction'] ?? '');
        $form = null;
        $field = null;

        foreach ($current->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $name = (string) ($column['name'] ?? $key);
            $picked = in_array($key, array_map('strval', (array) ($selection['ids'] ?? [])), true)
                || (string) ($selection['formKey'] ?? '') === $key;

            if ($picked || ($text !== '' && RequirementLocks::mentions($text, $name))) {
                $form ??= $name;

                foreach ($current->fields($key) as $f) {
                    $label = (string) ($f['label'] ?? '');

                    if ($label !== '' && (in_array((string) ($f['fieldId'] ?? ''), array_map('strval', (array) ($selection['ids'] ?? [])), true)
                        || ($text !== '' && RequirementLocks::mentions($text, $label)))) {
                        $field = $label;
                        $form = $name;
                        break 2;
                    }
                }
            }
        }

        if ($field !== null) {
            return '我猜您说的是「'.$form.'」里的「'.$field.'」。是想把它改成必填，还是换成几个固定选项让人点选？回一句「必填」或「改成选项」，或者直接说想怎么改。';
        }

        if ($form !== null) {
            return '我猜您说的是「'.$form.'」这张单据。是要加一个填写项，还是改里面已有的某一项？直接说那一项的名字和想怎么改就行，比如「把联系电话改成必填」。';
        }

        // 名字对不上原文时按简称、近义说法再找一遍，有候选就让他点选（狠测 P1）
        if ($text !== '' && FieldLocator::candidates($current, $text) !== []) {
            return FieldLocator::pickList($current, $text);
        }

        return '这句话我还没对上系统里的哪一处。您可以点一下右边要改的那张单据，或者直接说那一项的名字和想怎么改，比如「把联系电话改成必填」。';
    }

    private static function mergePatched(array $a, array $b): array
    {
        $effects = $a['effects'];

        foreach (['forms_added', 'forms_changed', 'flows_patched'] as $k) {
            $effects[$k] = array_values(array_unique([...$effects[$k], ...$b['effects'][$k]]));
        }
        $effects['columns_changed'] = $effects['columns_changed'] || $b['effects']['columns_changed'];

        return [
            'blueprint' => $b['blueprint'],
            'notes' => [...$a['notes'], ...$b['notes']],
            'applied' => $a['applied'] + $b['applied'],
            'effects' => $effects,
            'validation' => $a['validation'],
        ];
    }

    /** 存进消息、给前端看的操作：去掉内部标记 */
    private static function publicOp(array $op): array
    {
        foreach ($op as $k => $v) {
            if (is_string($k) && str_starts_with($k, '__')) {
                unset($op[$k]);
            } elseif (is_array($v)) {
                $op[$k] = self::publicOp($v);
            }
        }

        return $op;
    }

    // ---------- 上下文装配 ----------

    /**
     * 附件数据、字段清单、调研笔记、硬要求、记忆。外来内容都包在「不可信数据」声明里，硬要求放最后。
     *
     * @param  array<string, mixed>  $selection
     * @param  array<string, mixed>  $set
     */
    private function referenceText(AiGenSession $session, Blueprint $current, string $instruction, array $selection, array $set): string
    {
        $context = app(SessionContext::class);
        $context->researchIfNeeded($session, $instruction, 'modify');
        $notes = [];

        foreach (array_slice($context->researchNotes((int) $session->id), -3) as $n) {
            $notes[] = '调研「'.$n['query'].'」：'.mb_substr($n['summary'], 0, 400);

            foreach (array_slice($n['findings'], 0, 5) as $f) {
                $notes[] = '- '.mb_substr((string) ($f['point'] ?? ''), 0, 200);
            }
        }

        return implode("\n\n", array_filter([
            ($selection['formKey'] ?? '') === '' && ($selection['kind'] ?? '') !== 'column' ? $this->fieldIndex($current, $instruction, $set, $this->recentText($session)) : '',
            class_exists(MemoryPrompt::class) ? MemoryPrompt::block($session) : '',
            $notes === [] ? '' : "【联网查到的资料】\n".UntrustedData::NOTICE."\n".UntrustedData::wrap('research_notes', mb_substr(implode("\n", $notes), 0, 3000)),
            RequirementService::catalog($set, 5000),
            RequirementService::checklist($set),
            RequirementLocks::load($session)->promptText($current),
            // R2：系统里已有的自动生成单据（改、删时照着认 formKey / to）
            \App\Domain\Generation\DocRules\DocRules::promptText($current),
        ], static fn (string $p): bool => trim($p) !== ''));
    }

    /**
     * 没选中对象时的字段清单。以前这里什么都不给，模型只看得到表单名，不知道字段 id，
     * 「把部门改成下拉」要么反问、要么干脆新加一个同名文本框。
     *
     * 狠测 P1：以前只有表单名 / 字段名在原话里完整出现才给完整清单，「派单那张」「师傅」「先手填吧」
     * 一个都对不上，三张以上的表全是 0 分时一张完整清单都没有，模型只好自己编编号。现在：
     *  - 按 FieldLocator 模糊打分（包含、去虚词、近义、共同字，最近对话也算），最可能的几处单独列在最前面；
     *  - 得分的表给完整清单（≤4 张）；都没得分时尽量全给（≤8 张），仍放不下的也带上 fieldId，绝不只给名字。
     */
    private function fieldIndex(Blueprint $blueprint, string $instruction, array $set, string $context = ''): string
    {
        $fuzzy = FieldLocator::formScores($blueprint, $instruction, $context);
        $scores = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $fields = $blueprint->fields($key);

            if ($fields === []) {
                continue;
            }

            $score = (float) ($fuzzy[$key] ?? 0);

            foreach ($set['items'] as $item) {
                $score += RequirementEnforcer::match($item, $fields) !== [] ? 5 : 0;
            }

            $scores[$key] = $score;
        }

        if ($scores === []) {
            return '';
        }

        arsort($scores);
        // 分数太低的只是撞了一两个常见字，不算提到
        $full = array_slice(array_keys(array_filter($scores, static fn (float $s): bool => $s >= 3)), 0, 4);
        // 只有一两张表：不管提没提到都给全；一张都对不上：尽量全给，别让模型手里只有名字
        $full = count($scores) <= 2 || ($full === [] && count($scores) <= 8) ? array_keys($scores) : ($full === [] ? array_slice(array_keys($scores), 0, 4) : $full);
        $text = [];
        $rest = [];

        foreach (array_keys($scores) as $key) {
            if (in_array($key, $full, true)) {
                $text[] = $this->formDetail($blueprint, (string) $key, []);
            } elseif (count($rest) < 60) {
                $labels = array_map(static fn (array $f): string => (string) ($f['id'] ?? '').' '.($f['label'] ?? ''), array_slice($blueprint->fields((string) $key), 0, 30));
                $rest[] = '  - '.$key.'「'.($blueprint->findColumn((string) $key)['name'] ?? '').'」：'.implode('、', $labels);
            }
        }

        $likely = FieldLocator::promptText($blueprint, $instruction, $context);

        return ($likely !== '' ? $likely."\n\n" : '')
            ."【字段清单】（fieldId 从这里取；这里每一项都带了 fieldId，绝不要自己编编号，也绝不要向用户要编号）\n".implode("\n\n", $text)
            .($rest === [] ? '' : ($text === [] ? '' : "\n\n")."其它表单的字段（fieldId 名称）：\n".mb_substr(implode("\n", $rest), 0, 8000));
    }

    private function columnsText(Blueprint $blueprint): string
    {
        $children = [];

        foreach ($blueprint->columns() as $column) {
            $children[(string) ($column['parent_key'] ?? '')][] = $column;
        }

        $lines = [];

        foreach ($children[''] ?? [] as $top) {
            $key = (string) ($top['key'] ?? '');
            $lines[] = '- '.$key.'：'.($top['name'] ?? '').' ['.($top['node_type'] ?? '').']';

            foreach ($children[$key] ?? [] as $child) {
                $lines[] = '  - '.($child['key'] ?? '').'：'.($child['name'] ?? '').' ['.($child['node_type'] ?? '').']';
            }
        }

        return $lines === [] ? '（还没有栏目）' : implode("\n", $lines);
    }

    /** 选区的一句话描述 */
    private function selectionText(Blueprint $blueprint, array $selection): string
    {
        $kind = (string) ($selection['kind'] ?? '');
        $ids = array_map('strval', is_array($selection['ids'] ?? null) ? $selection['ids'] : []);
        $formKey = (string) ($selection['formKey'] ?? '');
        $flowCode = (string) ($selection['flowCode'] ?? '');

        if ($kind === 'data_flow') {
            return $this->dataFlowSelectionText($blueprint, $flowCode, $ids);
        }

        if ($kind === '' || ($ids === [] && $formKey === '')) {
            return '';
        }

        $formName = $formKey !== ''
            ? (string) ($blueprint->findColumn($formKey)['name'] ?? $formKey)
            : '';

        return match ($kind) {
            'field' => '表单「'.$formName.'」（'.$formKey.'）里的这些字段：'
                .implode('、', $this->fieldLabels($blueprint, $formKey, $ids)),
            'flow_node' => '表单「'.$formName.'」（'.$formKey.'）审批流里的节点：'
                .implode('、', $this->nodeLabels($blueprint, $formKey, $ids)),
            'column' => '栏目：'.implode('、', array_map(
                fn (string $key): string => (string) ($blueprint->findColumn($key)['name'] ?? $key).'（'.$key.'）',
                $ids,
            )),
            'print' => '表单「'.$formName.'」（'.$formKey.'）的打印模板',
            default => '',
        };
    }

    /**
     * 选中一条数据流（或它画布上的某几个节点）时的描述。
     *
     * 节点本身改不了 —— 版式把节点链定死了，能动的只有数据源、槽位和调度。
     * 但用户点的是某个节点，说的是「这个分组不对」，所以要把他点的那几个节点的
     * 配置摊开给模型看，它才知道该怎么换参数重生成整条流。
     *
     * @param  array<int, string>  $nodeIds
     */
    private function dataFlowSelectionText(Blueprint $blueprint, string $flowCode, array $nodeIds): string
    {
        foreach ($blueprint->dataFlows() as $flow) {
            if ((string) ($flow['pattern_code'] ?? '') !== $flowCode) {
                continue;
            }

            $selected = array_flip($nodeIds);
            $lines = [
                '数据流「'.($flow['name'] ?? $flowCode).'」（flowCode='.$flowCode.'）'
                .'，数据源表单「'.($flow['form_name'] ?? '').'」（'.($flow['__columnKey'] ?? '').'）'
                .'，调度 '.($flow['schedule'] ?? '').'。节点：',
            ];

            foreach ($flow['data']['nodes'] ?? [] as $node) {
                $id = (string) ($node['client_id'] ?? '');
                $lines[] = '  - '.$id.' | '.($node['type'] ?? '').'「'.($node['name'] ?? '').'」：'
                    .json_encode($node['config'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    .(isset($selected[$id]) ? '   ← 用户选中了这个' : '');
            }

            $slots = [];

            foreach ($flow['slots'] ?? [] as $slot => $spec) {
                $slots[] = $slot.'→'.($spec['code'] ?? '').'（'.($spec['label'] ?? '').'）';
            }

            if ($slots !== []) {
                $lines[] = '  当前槽位映射：'.implode('、', $slots);
            }

            return implode("\n", $lines);
        }

        return '';
    }

    /**
     * 行业蓝本里与选中表单相关的那一片。
     *
     * 只给这一张表单的字段基线与建议选型。整份知识包有几十万字，全塞进来不仅
     * 超上下文，还会诱导模型「顺手把蓝本里有而这张表没有的都补上」—— 那不是
     * 用户要的修改，是一次没人同意的重生成。
     */
    private function knowledgeText(AiGenSession $session, Blueprint $blueprint, array $selection): string
    {
        $pack = $session->knowledgePack();
        $formKey = (string) ($selection['formKey'] ?? '');

        if ($pack->isEmpty() || $formKey === '') {
            return '';
        }

        $column = $blueprint->findColumn($formKey);
        $fields = $pack->baselineFields($formKey, (string) ($column['name'] ?? ''));

        if ($fields === []) {
            return '';
        }

        $lines = ['这张表单的字段基线（蓝本要求至少有这些，可以多不能少）：'];

        foreach ($fields as $field) {
            $lines[] = '  - '.($field['label'] ?? '').'（'.($field['code'] ?? '').'，'.($field['type'] ?? '').'）';
        }

        return implode("\n", $lines);
    }

    /**
     * 选区所在对象的完整定义。
     *
     * 给的是整张表单的字段清单而不是只给选中的那几个：模型要判断「这个字段该改成
     * 什么类型」「新字段插在哪」，必须看到上下文。但也只给这一张表单 —— 整套系统
     * 的字段一起塞进去，几十张表单能轻松吃掉几万 token。
     */
    private function selectionDetail(Blueprint $blueprint, array $selection): string
    {
        $formKey = (string) ($selection['formKey'] ?? '');

        // 选中的是栏目：表单给字段清单，分组给「分组 + 子栏目 + 各表单字段摘要」。
        // 不给这些，模型只知道一个 key，连该表有没有人员字段都不知道
        if ($formKey === '' && (string) ($selection['kind'] ?? '') === 'column') {
            return $this->columnSelectionDetail($blueprint, $selection);
        }

        if ($formKey === '') {
            return '';
        }

        return $this->formDetail($blueprint, $formKey, $selection);
    }

    /**
     * 选中看板 / 聚合页（会话 35）：告诉模型它从哪些表单、报表取数。
     * W1：看板本身能改了（图表、主题、先后大小），选中看板时先给组件明细（DashboardDescriber），再给取数来源。
     */
    private function pageSelectionDetail(Blueprint $blueprint, string $key, array $column): string
    {
        $sources = ModifyScope::pageSources($blueprint, $key);

        if (($column['node_type'] ?? '') === 'dashboard') {
            $board = Ops\DashboardDescriber::selectionDetail($blueprint, $key, $sources['forms']);

            if ($board !== '') {
                return $board;
            }
        }

        $kind = ($column['node_type'] ?? '') === 'dashboard' ? '看板' : '聚合页';
        $lines = [$kind.'「'.($column['name'] ?? $key).'」（'.$key.'）是自动生成的页面，本身没有字段，内容全来自下面这些表单和报表。'
            .'在这个范围里能做的：给这些表单加 / 改字段、给它们加或重新生成报表（regenerate_data_flow），'.$kind.'会按报表重新生成。'
            .($kind === '看板' ? '看板本身的图表、主题、先后大小用看板操作改（见【看板 / 驾驶舱】）。' : '聚合页的列跟着报表走，要换列就重新生成那条报表。')];
        $flowsByForm = [];

        foreach ($blueprint->dataFlows() as $flow) {
            if (in_array((string) ($flow['pattern_code'] ?? ''), $sources['flows'], true)) {
                $flowsByForm[(string) ($flow['__columnKey'] ?? '')][] = '「'.($flow['name'] ?? $flow['pattern_code']).'」（flowCode='.$flow['pattern_code'].'）';
            }
        }

        foreach ($sources['forms'] as $formKey) {
            $labels = array_slice(array_map(
                static fn (array $f): string => (string) ($f['label'] ?? ''),
                array_filter($blueprint->fields($formKey), static fn (array $f): bool => ($f['parentId'] ?? null) === null),
            ), 0, 12);
            $line = '  - '.$formKey.'：'.($blueprint->findColumn($formKey)['name'] ?? $formKey);
            $line .= $labels === [] ? '（还没有字段）' : ' 字段：'.implode('、', $labels);

            if (isset($flowsByForm[$formKey])) {
                $line .= '；报表：'.implode('、', $flowsByForm[$formKey]);
            }

            $lines[] = $line;
        }

        if ($sources['forms'] === []) {
            $lines[] = '  （这个页面现在没有对上任何表单）';
        }

        return implode("\n", $lines);
    }

    private function columnSelectionDetail(Blueprint $blueprint, array $selection): string
    {
        $ids = array_map('strval', is_array($selection['ids'] ?? null) ? $selection['ids'] : []);
        $blocks = [];

        foreach ($ids as $key) {
            $column = $blueprint->findColumn($key);

            if ($column === null) {
                continue;
            }

            if ($blueprint->isFormColumn($key)) {
                $blocks[] = $this->formDetail($blueprint, $key, []);

                continue;
            }

            if (in_array($column['node_type'] ?? '', ['dashboard', 'aggregate'], true)) {
                $blocks[] = $this->pageSelectionDetail($blueprint, $key, $column);

                continue;
            }

            if (($column['node_type'] ?? '') !== 'group') {
                $blocks[] = '栏目「'.($column['name'] ?? $key).'」（'.$key.'，'.($column['node_type'] ?? '').'）是页面，没有字段。';

                continue;
            }

            $lines = ['分组「'.($column['name'] ?? $key).'」（'.$key.'）下的栏目：'];

            foreach ($blueprint->columns() as $child) {
                if (($child['parent_key'] ?? null) !== $key) {
                    continue;
                }

                $childKey = (string) ($child['key'] ?? '');
                $line = '  - '.$childKey.'：'.($child['name'] ?? '').' ['.($child['node_type'] ?? '').']';

                if ($blueprint->isFormColumn($childKey)) {
                    $labels = array_slice(array_map(
                        static fn (array $f): string => (string) ($f['label'] ?? ''),
                        array_filter($blueprint->fields($childKey), static fn (array $f): bool => ($f['parentId'] ?? null) === null),
                    ), 0, 12);
                    $line .= $labels === [] ? '（还没有字段）' : ' 字段：'.implode('、', $labels);
                }

                $lines[] = $line;
            }

            if (count($lines) === 1) {
                $lines[] = '  （空分组）';
            }

            $blocks[] = implode("\n", $lines);
        }

        return implode("\n\n", $blocks);
    }

    private function formDetail(Blueprint $blueprint, string $formKey, array $selection): string
    {
        $column = $blueprint->findColumn($formKey);

        if ($column === null) {
            return '';
        }

        $ids = array_flip(array_map('strval', is_array($selection['ids'] ?? null) ? $selection['ids'] : []));
        $lines = ['表单「'.($column['name'] ?? $formKey).'」（'.$formKey.'，'.($column['node_type'] ?? '').'）的字段：'];
        $byId = array_column($blueprint->fields($formKey), null, 'id');

        foreach ($blueprint->fields($formKey) as $field) {
            $id = (string) ($field['id'] ?? '');
            $line = '  - '.$id.' | code='.($field['code'] ?? '').' | '.($field['label'] ?? '')
                .' | type='.($field['type'] ?? '')
                .(($field['required'] ?? false) ? ' | 必填' : '');

            $parentId = $field['parentId'] ?? null;

            if ($parentId !== null) {
                $line .= ' | 属于子表 '.($byId[$parentId]['label'] ?? '?');
            }

            $options = $field['specialSettings']['options'] ?? null;

            if (is_array($options) && $options !== []) {
                $line .= ' | 选项：'.implode('/', array_column($options, 'label'));
            }

            if (isset($ids[$id])) {
                $line .= '   ← 用户选中了这个';
            }

            $lines[] = $line;
        }

        $flowText = $this->flowText($blueprint, $formKey, $ids);

        if ($flowText !== '') {
            $lines[] = '';
            $lines[] = $flowText;
        }

        return implode("\n", $lines);
    }

    /** @param array<string, int> $selectedIds */
    private function flowText(Blueprint $blueprint, string $formKey, array $selectedIds): string
    {
        foreach ($blueprint->approvalFlows() as $flow) {
            if ((string) ($flow['__columnKey'] ?? '') !== $formKey) {
                continue;
            }

            $lines = [
                '该表单的审批流（骨架 '.($flow['pattern_code'] ?? '').'）节点：',
            ];

            $this->walkNodes($flow['flow']['nodes'] ?? [], $selectedIds, $lines, '  ');

            return implode("\n", $lines);
        }

        return '';
    }

    /**
     * @param  array<int, array>  $nodes
     * @param  array<string, int>  $selectedIds
     * @param  array<int, string>  $lines
     */
    private function walkNodes(array $nodes, array $selectedIds, array &$lines, string $indent): void
    {
        foreach ($nodes as $node) {
            $id = (string) ($node['id'] ?? '');
            $type = (string) ($node['type'] ?? '');

            if ($type === 'condition') {
                $lines[] = $indent.'- '.$id.' | 条件分支「'.($node['name'] ?? '').'」';

                foreach ($node['branches'] ?? [] as $branch) {
                    $lines[] = $indent.'  · 分支「'.($branch['name'] ?? '').'」'
                        .(($branch['isDefault'] ?? false) ? '（兜底）' : '');
                    $this->walkNodes($branch['children'] ?? [], $selectedIds, $lines, $indent.'    ');
                }

                continue;
            }

            $approver = $node['approver'] ?? [];
            $mode = (string) ($approver['mode'] ?? '');
            $who = match ($mode) {
                'deptLeader' => '第 '.($approver['deptLeaderLevel'] ?? 1).' 级主管',
                'memberField' => '人员字段「'.($approver['memberFieldLabel'] ?? '').'」',
                'initiator' => '发起人',
                default => $mode,
            };

            $perms = [];

            foreach (is_array($node['fields'] ?? null) ? $node['fields'] : [] as $perm) {
                if (is_array($perm) && in_array($perm['visibility'] ?? '', ['editable', 'hidden'], true)) {
                    $perms[] = ($perm['label'] ?? $perm['fieldId'] ?? '').(($perm['visibility'] ?? '') === 'editable' ? '可填' : '看不到');
                }
            }

            $rollback = array_filter(is_array($node['buttons'] ?? null) ? $node['buttons'] : [], static fn ($b): bool => is_array($b) && ($b['key'] ?? '') === 'rollback' && ($b['enabled'] ?? false));

            $lines[] = $indent.'- '.$id.' | 审批「'.($node['name'] ?? '').'」| 审批人：'.$who
                .' | 这一步'.($perms === [] ? '不能填任何项' : '：'.implode('、', $perms))
                .($rollback !== [] ? ' | 可退回重做' : '')
                .(isset($selectedIds[$id]) ? '   ← 用户选中了这个' : '');
        }
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<int, string>
     */
    private function fieldLabels(Blueprint $blueprint, string $formKey, array $ids): array
    {
        $byId = array_column($blueprint->fields($formKey), null, 'id');

        return array_map(
            static fn (string $id): string => '「'.($byId[$id]['label'] ?? $id).'」（'.$id.'）',
            $ids,
        );
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<int, string>
     */
    private function nodeLabels(Blueprint $blueprint, string $formKey, array $ids): array
    {
        $names = [];

        foreach ($blueprint->approvalFlows() as $flow) {
            if ((string) ($flow['__columnKey'] ?? '') !== $formKey) {
                continue;
            }

            $flat = [];
            $this->flattenNodes($flow['flow']['nodes'] ?? [], $flat);

            foreach ($ids as $id) {
                $names[] = '「'.($flat[$id]['name'] ?? $id).'」（'.$id.'）';
            }
        }

        return $names === [] ? $ids : $names;
    }

    /**
     * @param  array<int, array>  $nodes
     * @param  array<string, array>  $flat
     */
    private function flattenNodes(array $nodes, array &$flat): void
    {
        foreach ($nodes as $node) {
            $flat[(string) ($node['id'] ?? '')] = $node;

            foreach ($node['branches'] ?? [] as $branch) {
                $this->flattenNodes($branch['children'] ?? [], $flat);
            }
        }
    }

    /** 最近几轮对话的纯文本（给 FieldLocator 当低权重线索） */
    private function recentText(AiGenSession $session): string
    {
        try {
            return mb_substr($this->historyText($session), -1500);
        } catch (Throwable) {
            return '';
        }
    }

    /** 系统里已有的统计报表：改、删都按这里的 flowCode */
    private static function existingFlowsText(Blueprint $blueprint): string
    {
        // W2：每张报表现在按什么分组、算哪几个数也带上（set_report 改的时候知道已经有什么）
        return Ops\ReportOps::existingText($blueprint);
    }

    /**
     * 最近几轮的对话。
     *
     * 只取 is_conversation 的那些：assistant 里是模型吐的原始 JSON，role=user
     * 里还混着几千字的阶段提示词，塞回提示词除了浪费 token 还会诱导它去复制
     * 上一轮的操作集。
     */
    private function historyText(AiGenSession $session): string
    {
        $messages = $session->messages()
            ->where('is_conversation', true)
            // 状态行（「正在分析您的修改意见」）和思考过程只是给人看的进度，不是对话，不进提示词
            ->where(static fn ($q) => $q->whereNull('kind')->orWhereNotIn('kind', self::NOT_HISTORY))
            ->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get()
            ->reverse();

        $lines = [];

        foreach ($messages as $message) {
            // 查出来的业务数据只属于提问的人：不进别人的对话，也不再发给模型
            $content = $message->privateTo() !== null ? '（已列出查询结果）' : trim((string) $message->content);

            if ($content === '') {
                continue;
            }

            $lines[] = ($message->role === 'user' ? '用户：' : 'AI：').$content;
        }

        return implode("\n", $lines);
    }
}
