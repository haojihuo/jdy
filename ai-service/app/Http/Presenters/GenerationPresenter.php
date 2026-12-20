<?php

namespace App\Http\Presenters;

use App\Domain\Expert\PlainReply;
use App\Billing\GenerationEstimate;
use App\Domain\Expert\OutlinePhase;
use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Plan\EditMode;
use App\Domain\Generation\Plan\PlanService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ClarifyService;
use App\Infrastructure\DeepSeek\TokenUsage;
use App\Domain\Generation\Pipeline\PipelineProgress;
use App\Domain\Generation\Turn\TurnStream;
use App\Models\AiGenBlueprint;
use App\Models\AiGenImportRun;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;

/**
 * 响应装配。所有下发给前端的结构都过这里，统一两件事：
 *  1. 阶段进度信息（前端向导条直接用）；
 *  2. 绝不下发 reasoning_content 与任何 DeepSeek 凭据相关字段。
 */
class GenerationPresenter
{
    public function session(AiGenSession $session): array
    {
        $stage = $session->stage;
        $phase = $session->phaseOrDerived();

        return [
            'id' => $session->id,
            'title' => $session->title,
            'intent_text' => $session->intent_text,
            'domain' => $session->domain,
            'stage' => $stage->value,
            'stage_label' => $stage->label(),
            'stage_index' => $stage->index(),
            'stage_total' => count(Stage::ordered()),
            'status' => $session->status->value,
            'is_busy' => $session->status->isBusy(),
            'awaiting_confirmation' => $session->status === SessionStatus::AwaitingConfirmation,
            'last_error' => $session->last_error,
            'token_usage' => TokenUsage::fromArray($session->token_usage)->toArray(),
            'confirmed_stage_at' => $session->confirmed_stage_at?->toIso8601String(),
            'created_at' => $session->created_at?->toIso8601String(),
            'updated_at' => $session->updated_at?->toIso8601String(),
            // 以下为工作台（studio）流程新增；wizard 会话拿到的是 mode=wizard
            // 加一组中性默认值，老前端不读这些键，不受影响。
            'mode' => ($session->mode ?? SessionMode::Wizard)->value,
            'phase' => $phase->value,
            'phase_label' => $phase->label(),
            'system_name' => $session->system_name,
            'name_locked' => (bool) $session->name_locked,
            'is_blank' => $session->isBlank(),
            'target_system_app_id' => $session->target_system_app_id,
            'published_blueprint_id' => $session->published_blueprint_id,
            'can_modify' => $session->isStudio()
                && $phase->acceptsModify()
                && ! $session->status->isBusy(),
            'has_unpublished_changes' => $this->hasUnpublishedChanges($session),
            'publish_gap' => $this->publishGap($session),
            'expert' => $this->expert($session),
            'clarify' => $this->clarifyRounds($session),
            'completeness' => $this->completeness($session),
            // 后台流水线的进度；刷新页面时前端据此接着看，而不是再起一条
            'progress' => PipelineProgress::present($session),
            // 当前回合（澄清 / 目录 / 对话…）；刷新页面时据此接着订阅事件流
            'turn' => TurnStream::present($session),
            // 计划模式（契约 43 · 5.6）：直接改 / 先看方案
            'edit_mode' => EditMode::describe($session),
        ];
    }

    /**
     * 对照行业蓝本还差多少。
     *
     * 预检时算一次存在会话上。没算过就返回 null 而不是 0 分 —— 「还没测量」
     * 和「测出来是 0」在界面上必须长得不一样。
     */
    private function completeness(AiGenSession $session): ?array
    {
        $data = $session->completeness_json;

        if (! is_array($data) || ! isset($data['score'])) {
            return null;
        }

        $missing = is_array($data['missing'] ?? null) ? $data['missing'] : [];

        return [
            'score' => (int) $data['score'],
            'total' => (int) ($data['total'] ?? 0),
            'missing_count' => count($missing),
            'missing' => $missing,
        ];
    }

    /**
     * 这一单交给了谁，以及为什么。
     *
     * routing 原样带上判断依据与置信度：路由判错时用户得先看懂它为什么这么判，
     * 才知道该换专家还是该把需求说清楚。
     */
    private function expert(AiGenSession $session): ?array
    {
        if (! $session->isStudio()) {
            return null;
        }

        $routing = is_array($session->routing_json) ? $session->routing_json : [];

        if ($session->expert_id === null) {
            return $routing === [] ? null : ['id' => null, 'routing' => $routing];
        }

        $expert = $session->expert;

        return [
            'id' => $session->expert_id,
            'code' => $expert?->code,
            'name' => $expert?->name,
            'pack_version' => $session->expert_pack_version,
            'routing' => $routing,
        ];
    }

    /** 列表页不需要蓝图与用量明细，给个轻量版 */
    public function sessionSummary(AiGenSession $session): array
    {
        $phase = $session->phaseOrDerived();

        return [
            'id' => $session->id,
            'title' => $session->title,
            'domain' => $session->domain,
            'stage' => $session->stage->value,
            'stage_label' => $session->stage->label(),
            'status' => $session->status->value,
            'total_tokens' => TokenUsage::fromArray($session->token_usage)->totalTokens,
            'updated_at' => $session->updated_at?->toIso8601String(),
            'mode' => ($session->mode ?? SessionMode::Wizard)->value,
            'phase' => $phase->value,
            'phase_label' => $phase->label(),
            'system_name' => $session->system_name,
            'is_blank' => $session->isBlank(),
            'intent_text' => $session->intent_text,
            'target_system_app_id' => $session->target_system_app_id,
            'created_at' => $session->created_at?->toIso8601String(),
        ];
    }

    /**
     * 已发布的系统里还有没有没同步下去的改动。
     *
     * 判断依据是「最新蓝图版本 ≠ 上次落库的那一版」，比记一个脏标记可靠：
     * 同步失败、撤回、并发修改都会自然地让这两个数字错开。
     */
    private function hasUnpublishedChanges(AiGenSession $session): bool
    {
        if (! $session->isStudio() || $session->published_blueprint_id === null) {
            return false;
        }

        return $session->latestBlueprint()?->id !== $session->published_blueprint_id;
    }

    /**
     * 系统已经发布了，但还差几张报表。
     *
     * 只有一种情况会这样：套餐的数据工厂额度打满，后面的报表和报表页没建成
     * （见 AiGenImportRun::blockedOnlyByQuota）。这时候系统本身是能用的，所以
     * 界面不该说「发布失败」，而该说清差多少、怎么补 —— 用户升级套餐之后按
     * 同一条运行记录续传一次就补齐了。
     *
     * 没有缺口就返回 null：前端少一个分支，也不会把「没缺」显示成「缺 0 张」。
     *
     * H2（2026-12-20）起也覆盖「带硬错误的部分发布」和「建了应用后中途停下」：
     * kind = soft / retryable / needs_fix / failed，外加 built（已建好）、missing（还差几项）、
     * items（逐条：名字 + 人话原因）、app_id。前端据此摆常驻提示和「继续发布」。
     *
     * @return array<string, mixed>|null
     */
    private function publishGap(AiGenSession $session): ?array
    {
        if (! $session->isStudio()) {
            return null;
        }

        $run = $session->importRuns()
            ->where('kind', AiGenImportRun::KIND_IMPORT)
            ->orderByDesc('id')
            ->first();

        if ($run === null) {
            return null;
        }

        if ($run->blockedOnlySoftly()) {
            return $this->softGap($run) + $this->gapDetails($run);
        }

        // H2（2026-12-20）：带硬错误的部分成功、或建了应用之后停下的失败，以前一律
        // 返回 null —— 界面上既没有提示也没有入口，只剩一个像从没发布过的「发布到系统」。
        if ($run->partiallyBuilt()) {
            return $this->hardGap($run) + $this->gapDetails($run);
        }

        return null;
    }

    /** @return array<string, mixed> 只差报表（额度 / 空表）的老口径，措辞与键不变 */
    private function softGap(AiGenImportRun $run): array
    {
        $shortfall = $run->shortfall();
        $reports = (int) ($shortfall['data_flows'] ?? 0);
        $pages = (int) ($shortfall['pages'] ?? 0);
        $gap = $reports.' 张报表'.($pages > 0 ? '和 '.$pages.' 个报表页' : '');

        $reasons = $run->softReasons();
        $quota = in_array(AiGenImportRun::QUOTA_EXCEEDED, $reasons, true);
        $empty = in_array(AiGenImportRun::SOURCE_EMPTY, $reasons, true);

        [$reason, $message] = match (true) {
            $quota && $empty => [
                'data_factory_mixed',
                '还差 '.$gap.'：一部分是套餐的数据工厂额度已用完，一部分是报表统计的表单里还没有数据。'
                .'系统其余部分已经可以用了，升级套餐、并在表单里录入几条数据之后，回到这里点「补齐报表」即可。',
            ],
            $empty => [
                'data_flow_source_empty',
                '还差 '.$gap.'：这些报表统计的表单里还没有任何数据，数据工厂发布时推不出输出列。'
                .'系统其余部分已经可以用了，在对应表单里录入几条数据之后，回到这里点「补齐报表」即可。',
            ],
            default => [
                'data_factory_quota',
                '套餐的数据工厂额度已用完，还差 '.$gap
                .'。系统其余部分已经可以用了，升级套餐或删掉几条现有数据流之后，回到这里点「补齐报表」即可。',
            ],
        };

        return [
            'reason' => $reason,
            'kind' => 'soft',
            'missing_reports' => $reports,
            'missing_pages' => $pages,
            'resumable' => $run->status->canResume(),
            'message' => $message,
        ];
    }

    /**
     * 有硬错误的部分发布：说清已建好什么、还差哪几项、为什么，给「继续发布」。
     *
     * 续传按同一条运行记录的 id_map 跳过已建对象（BlueprintImporter 每一步都先查
     * id_map），所以「继续发布」不会建出第二套表单。
     *
     * @return array<string, mixed>
     */
    private function hardGap(AiGenImportRun $run): array
    {
        $shortfall = $run->shortfall();
        $reports = (int) ($shortfall['data_flows'] ?? 0);
        $pages = (int) ($shortfall['pages'] ?? 0);
        $errors = $run->classifiedErrors();
        $kinds = array_count_values(array_column($errors, 'kind'));
        $needsFix = array_values(array_filter(
            $errors,
            static fn (array $e): bool => $e['kind'] === \App\Publish\ImportFailure::KIND_NEEDS_FIX,
        ));
        $retryable = (int) ($kinds[\App\Publish\ImportFailure::KIND_RETRYABLE] ?? 0);
        $dependent = (int) ($kinds[\App\Publish\ImportFailure::KIND_DEPENDENT] ?? 0);
        $failedRun = $run->status === \App\Domain\Generation\ImportRunStatus::Failed;

        $why = [];
        if ($retryable > 0) {
            $why[] = self::serviceName($errors).'刚才出了临时故障（服务器没响应或报错），不是你的设计有问题';
        }
        if ($dependent > 0) {
            $why[] = '报表页是跟着它们的报表一起没建成的，报表补上它们就跟着补上';
        }
        if ($needsFix !== []) {
            $why[] = '有 '.count($needsFix).' 项被平台退了回来（'.mb_strimwidth(self::plainError($needsFix[0]), 0, 60, '…').'）';
        }
        if (($kinds[\App\Publish\ImportFailure::KIND_NOTICE] ?? 0) > 0) {
            $why[] = '有报表的定时刷新没配上';
        }

        $reason = match (true) {
            $failedRun => 'publish_stopped',
            $needsFix !== [] => 'needs_fix',
            default => 'downstream_unavailable',
        };
        $kind = $failedRun ? 'failed' : ($needsFix === [] ? 'retryable' : 'needs_fix');

        $next = $needsFix === []
            ? '过几分钟点「继续发布」：已经建好的不会重复建，只补还差的这几项。'
            : '可以先在左边对话里让 AI 调整这几项，再点「继续发布」；已经建好的不会重复建。';

        return [
            'reason' => $reason,
            'kind' => $kind,
            'missing_reports' => $reports,
            'missing_pages' => $pages,
            'resumable' => $run->status->canResume(),
            'message' => ($failedRun ? '发布中途停下了。' : '系统已经建好了一部分，还没发布完。')
                .($why !== [] ? '原因：'.implode('；', $why).'。' : '')
                .$next,
        ];
    }

    /**
     * 两种缺口共用的明细：已建好什么、还差哪几项（带名字）、建到了哪个应用。
     *
     * @return array<string, mixed>
     */
    private function gapDetails(AiGenImportRun $run): array
    {
        $steps = (is_array($run->progress_json) ? $run->progress_json : [])['steps'] ?? [];
        $built = [];
        $missing = [];

        foreach (is_array($steps) ? $steps : [] as $step) {
            if (! is_array($step) || ! isset(self::GAP_UNITS[$step['key'] ?? ''])) {
                continue;
            }
            [$unit, $noun] = self::GAP_UNITS[$step['key']];
            $done = (int) ($step['done'] ?? 0);
            $left = (int) ($step['total'] ?? 0) - $done;

            if ($done > 0 && $step['key'] !== 'app') {
                $built[] = $done.' '.$unit.$noun;
            }
            if ($left > 0) {
                $missing[] = ['step' => (string) $step['key'], 'count' => $left, 'text' => $left.' '.$unit.$noun];
            }
        }

        $names = self::blueprintNames($run);
        $items = [];

        foreach ($run->classifiedErrors() as $error) {
            $key = (string) ($error['object_key'] ?? '');
            $items[] = [
                'step' => (string) ($error['step'] ?? ''),
                'step_label' => self::GAP_UNITS[$error['step'] ?? ''][1] ?? '对象',
                'name' => $names[$key] ?? self::quotedName((string) ($error['message'] ?? '')) ?? '',
                'kind' => $error['kind'],
                'reason' => self::plainError($error),
            ];
        }

        return [
            'app_id' => (int) $run->target_system_app_id > 0 ? (int) $run->target_system_app_id : null,
            'run_status' => $run->status->value,
            'built' => $built,
            'missing' => $missing,
            'items' => array_slice($items, 0, 30),
        ];
    }

    /** 进度步骤 → 量词 + 名词 */
    private const GAP_UNITS = [
        'app' => ['个', '应用'],
        'columns' => ['个', '栏目'],
        'definitions' => ['张', '表单'],
        'prints' => ['份', '打印模板'],
        'flows' => ['条', '流转'],
        'data_flows' => ['张', '报表'],
        'pages' => ['个', '看板/报表页'],
        'doc_rules' => ['条', '单据生成规则'],
    ];

    /** @return array<string, string> 蓝图里对象 key → 名字（栏目、报表、打印模板） */
    private static function blueprintNames(AiGenImportRun $run): array
    {
        $bp = $run->blueprint?->blueprint_json;
        if (! is_array($bp)) {
            return [];
        }
        $names = [];
        foreach (is_array($bp['columns'] ?? null) ? $bp['columns'] : [] as $c) {
            if (is_array($c) && isset($c['key'], $c['name'])) {
                $names[(string) $c['key']] = (string) $c['name'];
            }
        }
        foreach (is_array($bp['data_flows'] ?? null) ? $bp['data_flows'] : [] as $f) {
            if (! is_array($f) || ! isset($f['name'])) {
                continue;
            }
            foreach ([$f['pattern_code'] ?? null, $f['params']['definition']['code'] ?? null] as $code) {
                if (is_string($code) && $code !== '') {
                    $names[$code] = (string) $f['name'];
                }
            }
        }

        return $names;
    }

    private static function quotedName(string $message): ?string
    {
        return preg_match('/「([^」]{1,40})」/u', $message, $m) === 1 ? $m[1] : null;
    }

    /** 哪个服务出的故障：按失败所在步骤说，用户认得「数据工厂」，不认得 502 */
    private static function serviceName(array $errors): string
    {
        $steps = [];
        foreach ($errors as $e) {
            if ($e['kind'] === \App\Publish\ImportFailure::KIND_RETRYABLE) {
                $steps[(string) ($e['step'] ?? '')] = true;
            }
        }

        return match (true) {
            count($steps) === 1 && isset($steps['data_flows']) => '数据工厂服务',
            count($steps) === 1 && isset($steps['prints']) => '打印服务',
            count($steps) === 1 && isset($steps['flows']) => '流转（审批）服务',
            count($steps) === 1 && isset($steps['pages']) => '页面服务',
            default => '平台的后台服务',
        };
    }

    /** 一条失败的人话原因：不把 SQL、英文 500 原样摆给用户 */
    private static function plainError(array $error): string
    {
        $message = trim((string) ($error['message'] ?? ''));

        return match ($error['kind'] ?? \App\Publish\ImportFailure::kindOf($error)) {
            \App\Publish\ImportFailure::KIND_RETRYABLE => '服务临时故障，稍后继续发布即可',
            \App\Publish\ImportFailure::KIND_DEPENDENT => '它的报表还没建成',
            default => preg_match('/SQLSTATE|Exception|Stack trace|\{.*\}/', $message) === 1 || $message === ''
                ? '平台没有接受，原因未说明'
                : mb_strimwidth($message, 0, 120, '…'),
        };
    }

    public function blueprintRecord(?AiGenBlueprint $record): ?array
    {
        if ($record === null) {
            return null;
        }

        return [
            'id' => $record->id,
            'stage' => $record->stage->value,
            'version' => $record->version,
            'source' => $record->source,
            'confirmed' => (bool) $record->confirmed,
            'diff' => $record->diff_json,
            'blueprint' => $record->blueprint_json,
            'created_at' => $record->created_at?->toIso8601String(),
        ];
    }

    /** 版本历史：只给元信息，蓝图正文按需单独取 */
    public function version(AiGenBlueprint $record): array
    {
        return [
            'id' => $record->id,
            'stage' => $record->stage->value,
            'stage_label' => $record->stage->label(),
            'version' => $record->version,
            'source' => $record->source,
            'confirmed' => (bool) $record->confirmed,
            'diff' => $record->diff_json,
            'created_at' => $record->created_at?->toIso8601String(),
        ];
    }

    /** @param  int|null  $viewerId  谁在看；查业务数据的回复只给提问的人看 */
    public function message(AiGenMessage $message, ?int $viewerId = null): array
    {
        $hidden = $message->privateTo() !== null && $message->privateTo() !== $viewerId;
        $payload = $message->payload_json;

        if ($message->privateTo() !== null) {
            $payload = array_diff_key($payload, [AiGenMessage::PRIVATE_TO => 1]) ?: null;
        }

        // 刻意不含 reasoning_content：那是模型的思维链，既冗长也不该外泄
        return [
            'id' => $message->id,
            'stage' => $message->stage->value,
            'role' => $message->role,
            // say（说的话）/ thinking（深度思考）/ status（状态行），前端按 kind 画
            'kind' => $message->kind ?: 'say',
            'payload' => $payload,
            // AI 说的话换成业务话；原话放 tech_content，给打开「看技术细节」的人看（product/41 · 第 6 节）
            ...PlainReply::present($message, $hidden ? '（查询结果只有提问的人能看到）' : (string) $message->content),
            'repair_round' => $message->repair_round,
            'created_at' => $message->created_at?->toIso8601String(),
            // 工作台的对话流要能从一条消息跳回它当时产出的蓝图版本
            'blueprint_id' => $message->blueprint_id,
            'selection' => $message->selection_json,
            'ops' => $message->ops_json,
            'proposal_id' => $message->proposal_id,
            // 计划模式（契约 43 · 2.1）：这条回复是在哪种模式下出的；老消息 null 不显示
            'edit_mode' => $message->edit_mode,
            // 契约 30：这次发送的编号、属于哪个回合、随消息发出去的附件
            'client_id' => $message->client_id,
            'turn_id' => $message->turn_id,
            'attachments' => $message->role === 'user'
                ? $message->attachments->map(static fn ($a): array => $a->toCard())->values()->all()
                : [],
        ];
    }

    public function proposal(AiGenProposal $proposal): array
    {
        $card = PlainReply::proposal([
            'id' => $proposal->id,
            'session_id' => $proposal->session_id,
            'version' => $proposal->version,
            'status' => $proposal->status,
            'instruction' => $proposal->instruction,
            'selection' => $proposal->selection_json,
            'analysis' => (string) ($proposal->analysis_json['analysis'] ?? ''),
            // confirm_destructive：破坏性改动停下来等确认（ModifyService::parkForConfirmation），卡片换成「可以 / 不要」
            'kind' => (string) ($proposal->analysis_json['kind'] ?? 'plan'),
            'assumptions' => array_values($proposal->analysis_json['assumptions'] ?? []),
            'plan' => $proposal->plan_json ?? ['summary' => '', 'items' => []],
            'ops' => $proposal->ops_json ?? [],
            'questions' => $proposal->questions_json ?? [],
            'answers' => $proposal->answers_json ?? (object) [],
            'open_questions' => $proposal->openQuestions(),
            'applied_blueprint_id' => $proposal->applied_blueprint_id,
            'created_at' => $proposal->created_at?->toIso8601String(),
            'updated_at' => $proposal->updated_at?->toIso8601String(),
        ]);

        // 计划模式（契约 43 · 5.6）：在 PlainReply 之后追加，不改 PlainReply。
        // 键名用 plan_summary：方案上本来就有 plan = {summary, items}，覆盖会让老卡片崩（前端 planSummaryOf 两个都认）
        $card['plan_summary'] = $this->planSummary($proposal);

        return $card;
    }

    private function planSummary(AiGenProposal $proposal): ?array
    {
        try {
            return app(PlanService::class)->summary($proposal);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ai.plan.summary_failed', ['proposal_id' => $proposal->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /**
     * 目录树阶段的视图。额外给出 form/flow_form 计数，前端可以直接提示
     * 「将生成 N 张表单，其中 M 张带审批」，让用户在确认前有个量级预期。
     */
    public function outline(Blueprint $blueprint, ?AiGenSession $session = null): array
    {
        $columns = $blueprint->columns();
        $forms = $blueprint->formColumns();

        return [
            'app' => ['name' => $blueprint->appName()],
            'columns' => $columns,
            'counts' => [
                'total' => count($columns),
                'groups' => count($columns) - count($forms),
                'forms' => count($forms),
                'flow_forms' => count($blueprint->flowFormColumns()),
                'print_wanted' => count(array_filter($forms, static fn (array $c): bool => (bool) ($c['needs_print'] ?? false))),
            ],
            'notes' => $blueprint->get('outline_notes', []),
            // 第一期没放、可以继续加的内容，按模块；不分期时是空数组
            'later' => OutlinePhase::later($blueprint),
            'estimate' => $session === null ? null : app(GenerationEstimate::class)->for((int) $session->company_id, $blueprint, $session),
            // 规模三档（精简 / 标准 / 完整）各建几张、几个页面、多少点；老向导、说死了张数、生成过字段时是 null
            'scale' => $session === null ? null : app(GenerationEstimate::class)->tiers($session, $blueprint),
        ];
    }

    /**
     * 字段阶段的概览。刻意不下发每张表单的完整 fieldSchema —— 几十张表单一次
     * 几百 KB，前端向导只需要知道每张表单生成了多少字段、哪张失败了。
     */
    public function fields(Blueprint $blueprint): array
    {
        $failures = $blueprint->get('field_failures', []);
        $forms = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $fields = $blueprint->fields($key);

            $forms[] = [
                'column_key' => $key,
                'name' => (string) ($column['name'] ?? ''),
                'node_type' => (string) ($column['node_type'] ?? 'form'),
                'title' => (string) $blueprint->get('forms.'.$key.'.formSchema.title', $column['name'] ?? ''),
                'field_count' => count(array_filter($fields, static fn (array $f): bool => ($f['parentId'] ?? null) === null)),
                'subfield_count' => count(array_filter($fields, static fn (array $f): bool => ($f['parentId'] ?? null) !== null)),
                'relation_count' => count(array_filter($fields, static fn (array $f): bool => ($f['type'] ?? '') === 'select_data')),
                'generated' => $fields !== [],
                'error' => is_array($failures) ? ($failures[$key] ?? null) : null,
            ];
        }

        return [
            'forms' => $forms,
            'counts' => [
                'total' => count($forms),
                'generated' => count(array_filter($forms, static fn (array $f): bool => $f['generated'])),
                'failed' => count(array_filter($forms, static fn (array $f): bool => $f['error'] !== null)),
            ],
        ];
    }

    /** 单张表单的完整定义，前端就地编辑时才拉 */
    public function form(Blueprint $blueprint, string $columnKey): array
    {
        $column = $blueprint->findColumn($columnKey);

        return [
            'column_key' => $columnKey,
            'name' => (string) ($column['name'] ?? ''),
            'node_type' => (string) ($column['node_type'] ?? 'form'),
            'document' => $blueprint->form($columnKey),
        ];
    }

    /** 一次导入的进度。前端轮询这个接口画进度条。 */
    public function importRun(AiGenImportRun $run): array
    {
        $progress = is_array($run->progress_json) ? $run->progress_json : [];
        $total = (int) ($progress['total'] ?? 0);
        $done = (int) ($progress['done'] ?? 0);

        return [
            'id' => $run->id,
            'kind' => $run->kind ?? AiGenImportRun::KIND_IMPORT,
            'status' => $run->status->value,
            'resumable' => $run->status->canResume(),
            'finished' => $run->status->isFinished(),
            'attempt' => $run->attempt,
            'system_app_id' => $run->target_system_app_id,
            'total' => $total,
            'done' => $done,
            // 百分比在服务端算：前端两处画进度条算出两个数就说不清了
            'percent' => $total > 0 ? (int) floor($done * 100 / $total) : 0,
            'current_step' => $progress['step'] ?? null,
            'steps' => $progress['steps'] ?? [],
            // 演示数据那一趟顺手报一下总共写了多少行，别的 kind 为 0
            'rows_written' => (int) ($progress['rows_written'] ?? 0),
            // 流程单自动走完审批的条数 / 没走完（可能留在某人待办里）的条数
            'approvals_walked' => (int) ($progress['approvals_walked'] ?? 0),
            'approvals_stuck' => (int) ($progress['approvals_stuck'] ?? 0),
            // 同步趟没有进度条，取而代之的是「这一趟改了什么」
            'changes' => is_array($run->changes_json) ? $run->changes_json : [],
            // 网关读这份映射决定续传时跳过哪些对象；前端用不到，但也没什么可藏的
            'id_map' => is_array($run->id_map_json) ? $run->id_map_json : [],
            'errors' => is_array($run->error_json) ? $run->error_json : [],
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
        ];
    }

    /**
     * 导入前校验报告。
     *
     * 还没跑过时给一个 never_run 的空报告，而不是 null —— 前端少一个分支，
     * 也不会把「没跑过」显示成「通过了」。
     */
    public function precheck(Blueprint $blueprint): array
    {
        $precheck = $blueprint->get('precheck');

        if (! is_array($precheck) || $precheck === []) {
            return [
                'ran' => false,
                'passed' => false,
                'issues' => [],
                'summary' => ['errors' => 0, 'warnings' => 0, 'by_category' => []],
                'stats' => [],
            ];
        }

        return ['ran' => true] + $precheck;
    }

    /**
     * 产物概览。
     *
     * 审批流图和打印网格都很大（一份打印模板的 cells 动辄几十 KB），
     * 列表里只给摘要，前端点开某一份时再单独拉全量。
     */
    public function artifacts(Blueprint $blueprint): array
    {
        $flows = [];

        foreach ($blueprint->approvalFlows() as $flow) {
            $flows[] = [
                'column_key' => (string) ($flow['__columnKey'] ?? ''),
                'form_name' => (string) ($flow['form_name'] ?? ''),
                'pattern_code' => (string) ($flow['pattern_code'] ?? ''),
                'params' => $flow['params'] ?? [],
                'node_count' => $this->countNodes($flow['flow']['nodes'] ?? []),
                'revoke_rule' => (string) ($flow['flow']['settings']['revokeRule'] ?? ''),
                'flow' => $flow['flow'] ?? ['nodes' => []],
            ];
        }

        $templates = [];

        foreach ($blueprint->printTemplates() as $template) {
            $data = $template['data'] ?? [];

            $templates[] = [
                'column_key' => (string) ($template['__columnKey'] ?? ''),
                'form_name' => (string) ($template['form_name'] ?? ''),
                'pattern_code' => (string) ($template['pattern_code'] ?? ''),
                'name' => (string) ($template['name'] ?? ''),
                'is_default' => (bool) ($template['is_default'] ?? false),
                'params' => $template['params'] ?? [],
                'row_count' => count($data['cells'] ?? []),
                'col_count' => count($data['colWidths'] ?? []),
                'paper' => $data['paper'] ?? null,
                'has_subform' => ($data['subformRegions'] ?? []) !== [],
            ];
        }

        $dataFlows = [];

        foreach ($blueprint->dataFlows() as $flow) {
            $data = is_array($flow['data'] ?? null) ? $flow['data'] : [];

            $dataFlows[] = [
                'column_key' => (string) ($flow['__columnKey'] ?? ''),
                'form_name' => (string) ($flow['form_name'] ?? ''),
                'pattern_code' => (string) ($flow['pattern_code'] ?? ''),
                'name' => (string) ($flow['name'] ?? ''),
                'kind' => (string) ($flow['kind'] ?? 'report'),
                'priority' => (int) ($flow['priority'] ?? 999),
                'schedule' => (string) ($flow['schedule'] ?? ''),
                'dataset_name' => (string) ($flow['dataset_name'] ?? ''),
                'node_count' => count($data['nodes'] ?? []),
                // 列清单很短，列表里直接给：用户一眼就能判断这张报表是不是他要的
                'output_columns' => DataFlowBuilder::outputColumns($data),
            ];
        }

        $pages = $this->pages($blueprint);

        return [
            'approval_flows' => $flows,
            'print_templates' => $templates,
            'data_flows' => $dataFlows,
            'pages' => $pages,
            // R2 单据生成规则：一张单做完自动生成另一张（发布时写进平台的「生成规则」）
            'doc_rules' => self::docRules($blueprint),
            'notes' => $blueprint->get('artifact_notes', []),
            'counts' => [
                'approval_flows' => count($flows),
                'print_templates' => count($templates),
                'data_flows' => count($dataFlows),
                'pages' => count($pages),
                'flow_forms' => count($blueprint->flowFormColumns()),
            ],
        ];
    }

    /**
     * R2 单据生成规则，给工作台列出来（一句话说清楚什么时候、生成什么、带哪几项）。
     *
     * @return list<array<string, mixed>>
     */
    private static function docRules(Blueprint $blueprint): array
    {
        $out = [];
        foreach (\App\Domain\Generation\DocRules\DocRules::all($blueprint) as $rule) {
            $rule = \App\Domain\Generation\DocRules\DocRules::normalize($blueprint, $rule);
            $out[] = [
                'key' => $rule['key'],
                'name' => $rule['name'],
                'source' => $rule['source'],
                'target' => $rule['target'],
                'trigger' => $rule['trigger'],
                'wanted_auto' => $rule['wanted_auto'],
                'origin' => $rule['origin'],
                'reason' => $rule['reason'],
                'left_blank' => $rule['left_blank'],
                // 还没配上：目标单据里生成时填不了的必填项（这条规则先不写进平台）
                'missing' => $rule['missing'],
                'ready' => $rule['missing'] === [],
                'text' => \App\Domain\Generation\DocRules\DocRules::describe($blueprint, $rule),
            ];
        }

        return $out;
    }

    /**
     * 仪表盘与聚合页。
     *
     * 两种页面合成一张清单下发：它们在目录树上是相邻的两类栏目，工作台也是同一个
     * 检视面板在显示，分成两个数组只会让前端多一次查表。
     *
     * @return array<int, array<string, mixed>>
     */
    public function pages(Blueprint $blueprint): array
    {
        $out = [];

        foreach ($blueprint->dashboards() as $dashboard) {
            $widgets = is_array($dashboard['widgets'] ?? null) ? $dashboard['widgets'] : [];

            $out[] = [
                'column_key' => (string) ($dashboard['__columnKey'] ?? ''),
                'page_type' => 'dashboard',
                'name' => (string) ($dashboard['name'] ?? ''),
                'widget_count' => count($widgets),
                'widgets' => array_values($widgets),
                // W1：整页主题（前端预览按它换底色；空 = 清爽白）、是不是 AI / 对话里设计过
                'theme' => (string) ($dashboard['theme'] ?? ''),
                'theme_label' => \App\Domain\Generation\Artifacts\Dashboard\DashboardThemes::label((string) ($dashboard['theme'] ?? '') ?: 'clean'),
                'theme_dark' => \App\Domain\Generation\Artifacts\Dashboard\DashboardThemes::isDark((string) ($dashboard['theme'] ?? '')),
                'designed' => (string) ($dashboard['__designed'] ?? ''),
            ];
        }

        foreach ($blueprint->aggregatePages() as $page) {
            $fields = array_values(array_filter((array) ($page['fields'] ?? []), 'is_string'));

            $out[] = [
                'column_key' => (string) ($page['__columnKey'] ?? ''),
                'page_type' => 'aggregate',
                'name' => (string) ($page['name'] ?? ''),
                'pattern_code' => (string) ($page['pattern_code'] ?? ''),
                'dataset_name' => (string) ($page['dataset_name'] ?? ''),
                'fields' => $fields,
            ];
        }

        return $out;
    }

    /** 单份打印模板的完整 TemplateData，前端预览时才拉 */
    public function printTemplate(Blueprint $blueprint, int $index): ?array
    {
        $templates = $blueprint->printTemplates();

        return isset($templates[$index])
            ? ['name' => $templates[$index]['name'] ?? '', 'data' => $templates[$index]['data'] ?? []]
            : null;
    }

    /**
     * 单条数据流的完整画布，前端渲染只读画布时才拉。
     *
     * 和打印模板同一个理由：一条流的 nodes[].config 里躺着整棵筛选树和所有公式，
     * 摘要列表里带上会让工作台首屏白等。
     */
    public function dataFlow(Blueprint $blueprint, int $index): ?array
    {
        $flows = $blueprint->dataFlows();

        if (! isset($flows[$index])) {
            return null;
        }

        $flow = $flows[$index];

        return [
            'name' => (string) ($flow['name'] ?? ''),
            'pattern_code' => (string) ($flow['pattern_code'] ?? ''),
            'column_key' => (string) ($flow['__columnKey'] ?? ''),
            'form_name' => (string) ($flow['form_name'] ?? ''),
            'kind' => (string) ($flow['kind'] ?? 'report'),
            'schedule' => (string) ($flow['schedule'] ?? ''),
            'dataset_name' => (string) ($flow['dataset_name'] ?? ''),
            'slots' => is_array($flow['slots'] ?? null) ? $flow['slots'] : [],
            'data' => is_array($flow['data'] ?? null) ? $flow['data'] : ['nodes' => [], 'edges' => []],
        ];
    }

    /** 条件分支里的子节点也要数上，否则一个三层审批看起来只有两个节点 */
    private function countNodes(array $nodes): int
    {
        $count = 0;

        foreach ($nodes as $node) {
            $count++;

            foreach ($node['branches'] ?? [] as $branch) {
                $count += $this->countNodes($branch['children'] ?? []);
            }
        }

        return $count;
    }

    /** 关联解析结果 */
    public function relations(Blueprint $blueprint): array
    {
        return [
            'relations' => $blueprint->get('relations', []),
            'notes' => $blueprint->get('relation_notes', []),
        ];
    }

    /**
     * 工作台一次性拿走整块画布要渲染的东西。
     *
     * 刻意做成一个复合响应而不是让前端分七次拉：右侧画布上的栏目树、表单预览、
     * 审批流、打印模板本来就是同一份蓝图的四个切面，分开拉会出现「树已经更新、
     * 表单还是旧的」这种半截状态，而这套页面每一次 AI 修改都要整体刷一遍。
     */
    public function studio(AiGenSession $session, Blueprint $blueprint): array
    {
        $artifacts = $this->artifacts($blueprint);

        return [
            'session' => $this->session($session),
            'app' => ['name' => $blueprint->appName()],
            'clarify' => $this->clarify($blueprint),
            'columns' => $blueprint->columns(),
            // 和目录接口同一份：可以继续加的内容；确认生成前的预计点数（生成过字段以后是 null）
            'later' => OutlinePhase::later($blueprint),
            'estimate' => app(GenerationEstimate::class)->for((int) $session->company_id, $blueprint, $session),
            'scale' => app(GenerationEstimate::class)->tiers($session, $blueprint),
            // 表单全文：画布要按字段渲染预览并支持点选，给摘要不够用
            'forms' => $blueprint->forms(),
            'field_failures' => $blueprint->get('field_failures', []),
            'relations' => $blueprint->get('relations', []),
            'approval_flows' => $artifacts['approval_flows'],
            'print_templates' => $artifacts['print_templates'],
            'data_flows' => $artifacts['data_flows'],
            'pages' => $artifacts['pages'],
            'doc_rules' => $artifacts['doc_rules'],
            'precheck' => $this->precheck($blueprint),
            'report_suggestions' => $this->reportSuggestions($session, $blueprint),
            'notes' => [
                'outline' => $blueprint->get('outline_notes', []),
                'relation' => $blueprint->get('relation_notes', []),
                'artifact' => $blueprint->get('artifact_notes', []),
            ],
            'counts' => [
                'columns' => count($blueprint->columns()),
                'forms' => count($blueprint->formColumns()),
                'flow_forms' => count($blueprint->flowFormColumns()),
                'approval_flows' => count($blueprint->approvalFlows()),
                'print_templates' => count($blueprint->printTemplates()),
                'data_flows' => count($blueprint->dataFlows()),
                'pages' => count($artifacts['pages']),
            ],
        ];
    }

    /**
     * 行业蓝本建议为哪些表单做报表与预警。
     *
     * 只是建议，本轮不自动去建数据工厂和看板 —— 报表长什么样、预警发给谁，
     * 这两件事没有客户点头就做出来，多半是白做。先把「该有这些」摆在台面上。
     *
     * @return array<int, array{form_key: string, form_name: string, reports: array<int, string>, alerts: array<int, string>}>
     */
    private function reportSuggestions(AiGenSession $session, Blueprint $blueprint): array
    {
        $pack = $session->knowledgePack();

        if ($pack->isEmpty()) {
            return [];
        }

        $suggestions = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $form = $pack->formByKeyOrName($key, (string) ($column['name'] ?? ''));

            if ($form === null) {
                continue;
            }

            $reports = array_values(array_filter((array) ($form['reports'] ?? []), 'is_string'));
            $alerts = array_values(array_filter((array) ($form['alerts'] ?? []), 'is_string'));

            if ($reports === [] && $alerts === []) {
                continue;
            }

            $suggestions[] = [
                'form_key' => $key,
                'form_name' => (string) ($column['name'] ?? ''),
                'reports' => $reports,
                'alerts' => $alerts,
            ];
        }

        return $suggestions;
    }

    /** 需求澄清阶段前端要用的视图：模块勾选 + 问卷 + 已有答案 */
    public function clarify(Blueprint $blueprint): array
    {
        return [
            'domain' => $blueprint->domain(),
            'app' => ['name' => $blueprint->appName()],
            'summary' => $blueprint->get('summary', ''),
            'modules' => $blueprint->modules(),
            'questions' => $blueprint->questions(),
            'answers' => $blueprint->answers(),
            'selected_module_keys' => $blueprint->selectedModuleKeys(),
            // 需求复核追加的、还没答的追问题。非空时前端只显示这几道题，不再让用户重选模块
            'follow_up_keys' => array_values(array_map(
                static fn (array $q): string => (string) ($q['key'] ?? ''),
                ClarifyService::pendingFollowUps($blueprint),
            )),
        ];
    }

    /** 专家追问到第几轮了，还能不能再问一轮 */
    private function clarifyRounds(AiGenSession $session): array
    {
        $round = (int) ($session->clarify_round ?? 0);

        return [
            'round' => $round,
            'max_rounds' => ClarifyService::MAX_CLARIFY_ROUNDS,
            'can_ask_again' => $session->hasExpert() && $round < ClarifyService::MAX_CLARIFY_ROUNDS,
        ];
    }
}
