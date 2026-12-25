<?php

namespace App\Domain\Generation;

use App\Domain\Expert\SessionExpert;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Plan\EditMode;
use App\Domain\Generation\Turn\TurnContext;
use App\Infrastructure\DeepSeek\TokenUsage;
use App\Models\AiGenBlueprint;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 会话状态机。负责阶段推进、并发保护、用量累计与错误留痕。
 *
 * 并发保护很重要：一个阶段可能触发几十次 DeepSeek 调用，用户手抖点两次
 * 就会白烧一倍 token，所以生成期间会话被标记为 busy 并拒绝新请求。
 */
class SessionService
{
    /** 空白会话的占位名；目录阶段由 AI 起的名字替换 */
    public const UNNAMED = '未命名系统';

    public function __construct(private readonly BlueprintRepository $blueprints) {}

    public function create(
        int $companyId,
        int $userId,
        string $intentText,
        SessionMode $mode = SessionMode::Wizard,
        ?string $systemName = null,
    ): AiGenSession {
        $systemName = $systemName !== null ? trim($systemName) : null;

        return AiGenSession::query()->create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'mode' => $mode->value,
            'stage' => Stage::Intent->value,
            'status' => SessionStatus::Active->value,
            // wizard 不用相位，留 null 以免老接口与老前端读到新字段
            'phase' => $mode->isStudio() ? SessionPhase::Drafting->value : null,
            'title' => $systemName !== '' && $systemName !== null
                ? mb_substr($systemName, 0, 60)
                : mb_substr(trim($intentText), 0, 60),
            'system_name' => $systemName !== '' ? $systemName : null,
            'intent_text' => $intentText,
            'token_usage' => TokenUsage::zero()->toArray(),
        ]);
    }

    /**
     * 空白会话：先进工作台、再说需求（契约 30 · 2.1）。
     *
     * 同一个人已有一个没动过的空白会话（没说过话、没传过附件、没改过名）就直接给回那一个，
     * 免得「创建系统」点几次就攒几个空壳。按人加锁：连点两次也只会建一个。
     *
     * @param  bool  $autoExpert  页面说了「专家改回自动挑」：给回旧的那个时，把上次选了没用上的专家清掉
     * @param  string|null  $openId  页面这次「新搭一套」的编号：同一个编号只清一次，连点的第二下不会清掉刚选的专家
     */
    public function createBlank(int $companyId, int $userId, bool $autoExpert = false, ?string $openId = null): AiGenSession
    {
        $open = function () use ($companyId, $userId, $autoExpert, $openId): AiGenSession {
            $unused = static fn () => AiGenSession::query()
                ->where('company_id', $companyId)
                ->where('user_id', $userId)
                ->where('mode', SessionMode::Studio->value)
                ->where('status', SessionStatus::Active->value)
                ->where('intent_text', '')
                ->where('name_locked', false)
                ->whereDoesntHave('messages')
                ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('ai_session_attachments')->whereColumn('ai_session_attachments.session_id', 'ai_gen_sessions.id'))
                // 绑定了手建系统的空白会话不能拿来给工作台用（契约 37）
                ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('ai_cube_bindings')->whereColumn('ai_cube_bindings.session_id', 'ai_gen_sessions.id'));
            $existing = $unused()->orderByDesc('id')->first();
            $seen = $openId === null ? null : 'ai:blank-open:'.sha1("{$companyId}:{$userId}:{$openId}");

            if ($existing !== null && $autoExpert && ($seen === null || ! Cache::has($seen))) {
                // 锁住这一行再核一遍还是没用过的：另一个页面可能刚好在它里面说了第一句，那就不碰它，另建一个
                $existing = DB::transaction(static function () use ($unused, $existing): ?AiGenSession {
                    $fresh = $unused()->whereKey($existing->id)->lockForUpdate()->first();
                    $fresh?->update(SessionExpert::UNPICKED);

                    return $fresh;
                });
            }

            $session = $existing ?? $this->create($companyId, $userId, '', SessionMode::Studio, self::UNNAMED);
            $seen !== null && Cache::put($seen, 1, 3600);

            return $session;
        };

        try {
            return Cache::lock("ai:blank-session:{$companyId}:{$userId}", 10)->block(5, $open);
        } catch (LockTimeoutException) {
            return $open();
        }
    }

    /** 用户自己改系统名。改过之后 AI 起名不再覆盖；已发布的系统同样只改这里（与系统卡片上改名一致） */
    public function rename(AiGenSession $session, string $name): AiGenSession
    {
        $session->update([
            'system_name' => $name,
            'title' => mb_substr($name, 0, 60),
            'name_locked' => true,
        ]);

        return $session->refresh();
    }

    /**
     * 目录生成好时定下系统叫什么：
     *  - 用户改过名：蓝图里的应用名跟着用户的；
     *  - 没改过、还叫「未命名系统」：用 AI 起的名字。条件写在 UPDATE 里，生成期间用户刚好改了名也不会被盖掉。
     * 老会话（system_name 为空，或新建时自己填了名字）不动。
     */
    private function settleName(AiGenSession $session, Stage $stage, Blueprint $blueprint): Blueprint
    {
        if ($stage !== Stage::Outline || ! $session->isStudio()) {
            return $blueprint;
        }

        $aiName = mb_substr(trim($blueprint->appName()), 0, 50);

        if ($aiName !== '' && $aiName !== '未命名应用') {
            AiGenSession::query()
                ->whereKey($session->id)
                ->where('name_locked', false)
                ->where('system_name', self::UNNAMED)
                ->update(['system_name' => $aiName, 'title' => $aiName]);
        }

        $fresh = AiGenSession::query()->whereKey($session->id)->first(['id', 'system_name', 'title', 'name_locked']);

        if ($fresh === null) {
            return $blueprint;
        }

        $session->forceFill(['system_name' => $fresh->system_name, 'title' => $fresh->title, 'name_locked' => $fresh->name_locked])
            ->syncOriginalAttributes(['system_name', 'title', 'name_locked']);

        return $fresh->name_locked && trim((string) $fresh->system_name) !== ''
            ? $blueprint->with('app.name', (string) $fresh->system_name)
            : $blueprint;
    }

    /**
     * 声明进入某阶段的生成动作。会话已在忙 → 直接拒绝。
     *
     * @throws StageConflictException
     */
    public function beginGeneration(AiGenSession $session, Stage $stage): AiGenSession
    {
        // 用行锁 + 条件更新来抢占，避免两个请求同时读到 active
        $claimed = DB::transaction(function () use ($session, $stage): bool {
            $fresh = AiGenSession::query()->whereKey($session->id)->lockForUpdate()->first();

            if ($fresh === null) {
                return false;
            }

            if ($fresh->status->isBusy()) {
                return false;
            }

            if ($fresh->status->isTerminal()) {
                return false;
            }

            $fresh->update([
                'stage' => $stage->value,
                'status' => SessionStatus::Generating->value,
                'last_error' => null,
            ]);

            return true;
        });

        if (! $claimed) {
            $current = $session->refresh();

            throw StageConflictException::busy($current->status, $current->stage);
        }

        return $session->refresh();
    }

    /** 生成成功：落蓝图版本，转入等待人工确认 */
    public function completeGeneration(
        AiGenSession $session,
        Stage $stage,
        Blueprint $blueprint,
        ?int $createdBy = null,
    ): AiGenBlueprint {
        $blueprint = $this->settleName($session, $stage, $blueprint);
        $record = $this->blueprints->save($session, $stage, $blueprint, 'ai', $createdBy);

        $session->update([
            'stage' => $stage->value,
            'status' => $stage->requiresConfirmation()
                ? SessionStatus::AwaitingConfirmation->value
                : SessionStatus::Active->value,
            'domain' => $blueprint->domain() ?? $session->domain,
            'last_error' => null,
        ]);

        // studio 会话在流水线中段不停下等人点确认：就地把确认做掉，蓝图版本
        // 照常留、依赖检查照常走，只是少了一次纯仪式性的点击。
        if ($this->shouldAutoConfirm($session, $stage, $blueprint)) {
            $this->confirmStage($session, $createdBy);
        } else {
            $this->syncPhaseAfterGeneration($session, $stage, $blueprint);
        }

        return $record;
    }

    /**
     * 该阶段的结果能不能不问人就算通过。
     *
     * 只对 studio 生效，且只覆盖「用户看不懂也改不动」的中段阶段；预检必须
     * 真的过了才自动放行，否则等于把已知的坏数据往下游带。
     */
    private function shouldAutoConfirm(AiGenSession $session, Stage $stage, Blueprint $blueprint): bool
    {
        if (! $session->isStudio()) {
            return false;
        }

        return match ($stage) {
            // 有表单没生成出来就别往下走：下游的关联与审批都会挂在空表单上
            Stage::Fields => $this->everyFormHasFields($blueprint),
            Stage::Relations, Stage::Artifacts => true,
            Stage::Precheck => $blueprint->precheckPassed(),
            default => false,
        };
    }

    private function everyFormHasFields(Blueprint $blueprint): bool
    {
        foreach ($blueprint->formColumns() as $column) {
            if ($blueprint->fields((string) ($column['key'] ?? '')) === []) {
                return false;
            }
        }

        return true;
    }

    /** 停下来等人确认（或等人修）时的相位 */
    private function syncPhaseAfterGeneration(AiGenSession $session, Stage $stage, Blueprint $blueprint): void
    {
        if (! $session->isStudio() || $session->phaseOrDerived()->isPublished()) {
            return;
        }

        $phase = match ($stage) {
            Stage::Intent, Stage::Clarify => SessionPhase::Drafting,
            Stage::Outline => SessionPhase::Clarified,
            // 走到这里说明该阶段没能自动放行（表单有缺、预检没过），
            // 交给用户下一条修改指令，而不是硬着头皮往下生成
            Stage::Fields, Stage::Precheck => SessionPhase::NeedsFix,
            default => SessionPhase::Generating,
        };

        $session->update(['phase' => $phase->value]);
    }

    public function failGeneration(AiGenSession $session, string $reason): void
    {
        // 半成品不留：失败后读到的应该是最近一个正式版本
        $this->blueprints->clearWorking($session);

        $session->update([
            'status' => SessionStatus::Failed->value,
            'last_error' => mb_substr($reason, 0, 2000),
        ]);
    }

    /**
     * 人工确认当前阶段，推进到下一阶段。
     *
     * @throws StageConflictException
     */
    public function confirmStage(AiGenSession $session, ?int $userId = null): AiGenSession
    {
        $stage = $session->stage;
        $record = $this->blueprints->latestRecord($session, $stage);

        if ($record === null) {
            throw StageConflictException::nothingToConfirm($stage);
        }

        // precheck 没过就放行，等于把已知的坏数据往租户库里写
        if ($stage === Stage::Precheck && ! Blueprint::fromArray($record->blueprint_json)->precheckPassed()) {
            throw StageConflictException::precheckNotPassed();
        }

        $this->blueprints->confirm($record);

        $session->update([
            'stage' => ($stage->next() ?? $stage)->value,
            'status' => SessionStatus::Active->value,
            'confirmed_stage_at' => now(),
        ]);

        if ($session->isStudio() && ! $session->phaseOrDerived()->isPublished()) {
            $session->update(['phase' => $this->phaseAfterConfirm($stage)->value]);
        }

        return $session->refresh();
    }

    private function phaseAfterConfirm(Stage $confirmed): SessionPhase
    {
        return match ($confirmed) {
            Stage::Clarify => SessionPhase::Clarified,
            Stage::Outline => SessionPhase::Outlined,
            // 预检过了就没有下一个要生成的东西了，剩下的动作是发布
            Stage::Precheck, Stage::Import => SessionPhase::Ready,
            default => SessionPhase::Generating,
        };
    }

    /** 回退到指定历史版本，并把会话阶段拉回该版本所属阶段 */
    /**
     * @param  string|null  $say  对话里留的那句话；不给就是「已撤回，系统回到了第 N 版的样子。」
     * @param  bool  $restoring  这是把刚才的撤回再恢复（重做）：刚才撤掉的那几句话里的要求重新算数
     */
    public function revertTo(AiGenSession $session, AiGenBlueprint $target, ?int $userId = null, ?string $say = null, bool $restoring = false): AiGenSession
    {
        if ($target->session_id !== $session->id) {
            throw StageConflictException::blueprintNotInSession();
        }

        // 复测 D4 · N4：回到某一版时，那一版之后说的话里解析出的需求（「那就」「改成选人」）不能再被套用。
        // 回退目标存好之前的最后一条消息为界，之后到这次回退之间用户说的话，需求解析时跳过（RequirementService::userTexts）
        $boundary = $restoring ? null : (int) (AiGenMessage::query()->where('session_id', $session->id)
            ->where('created_at', '<=', $target->created_at ?? now())->max('id') ?? 0);

        $this->blueprints->revertTo($session, $target, $userId);

        if ($session->isStudio()) {
            // 工作台的撤回是「回到刚才那个样子」，不是「退回去重走一遍确认」，
            // 所以状态给 active，相位按回退目标重算；已发布的保持已发布，
            // 由调用方随后触发一次差异同步把租户库拉回去。
            $blueprint = Blueprint::fromArray($target->blueprint_json);
            $published = $session->phaseOrDerived()->isPublished();

            $session->update([
                'stage' => $target->stage->value,
                'status' => SessionStatus::Active->value,
                'phase' => $published
                    ? SessionPhase::Published->value
                    : SessionPhase::fromStage($target->stage, $blueprint->precheckPassed())->value,
                'last_error' => null,
            ]);
            // 在对话里留一句：不然点完撤回什么都没变，用户不知道成没成；AI 也看不到刚才撤过
            // 复测 N2：先看方案模式下撤回不自动同步，正在用的系统没变，话不能说成「系统回到了」
            $say ??= $published && EditMode::effective($session) === EditMode::PLAN
                ? "已撤回，工作台回到了第 {$target->version} 版的样子。正在用的系统还没变，点「同步到系统」才会生效。"
                : "已撤回，系统回到了第 {$target->version} 版的样子。";
            $message = $this->recordMessage($session, $target->stage, 'system', $say);
            $this->markRequirementRange($session, $message, $boundary, $restoring);

            return $session->refresh();
        }

        $session->update([
            'stage' => $target->stage->value,
            'status' => SessionStatus::AwaitingConfirmation->value,
            'last_error' => null,
        ]);

        return $session->refresh();
    }

    /**
     * 回退：把「这一段话不再算需求」记在回退那条消息上；恢复（重做）：把最近一次回退记的那一段作废，那几句话重新算数。
     * 需求账本里从这些话解析出的条目一起清掉。记不下来不影响回退本身。
     */
    private function markRequirementRange(AiGenSession $session, ?AiGenMessage $message, ?int $boundary, bool $restoring): void
    {
        try {
            if ($restoring) {
                $last = AiGenMessage::query()->where('session_id', $session->id)->whereNotNull('payload_json')
                    ->orderByDesc('id')->limit(60)->get(['id', 'payload_json'])
                    ->first(static fn (AiGenMessage $m): bool => is_array($m->payload_json['requirements_reverted'] ?? null) && ! ($m->payload_json['requirements_reverted']['restored'] ?? false));

                if ($last !== null) {
                    $range = $last->payload_json['requirements_reverted'];
                    $last->update(['payload_json' => array_replace($last->payload_json, ['requirements_reverted' => ['restored' => true] + $range])]);
                }

                return;
            }

            if ($boundary === null) {
                return;
            }

            $until = $message?->id ?? (int) (AiGenMessage::query()->where('session_id', $session->id)->max('id') ?? 0);
            $range = ['after' => $boundary, 'until' => $until];

            if ($message !== null) {
                $message->update(['payload_json' => array_replace(is_array($message->payload_json) ? $message->payload_json : [], ['requirements_reverted' => $range])]);
            }

            app(\App\Domain\Requirements\RequirementService::class)->forgetSaidBetween($session, $boundary, $until);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ai.requirements.revert_mark_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /**
     * 记下用户真的说出来的那一句话。
     *
     * 和 recordMessage 分开，是因为两者角色相同但用途完全不同：那边记的是发给
     * 模型的整段阶段提示词，这边记的是对话流里要显示的一句话。
     *
     * @param  array<string, mixed>  $selection  他说这句话时在画布上选中的东西
     */
    public function recordUserSay(
        AiGenSession $session,
        Stage $stage,
        string $content,
        array $selection = [],
    ): AiGenMessage {
        // 对话走后台回合时，控制器在 202 之前就把用户这句话落好了（这样它排在
        // 状态行 / 思考之前，浏览器也能立刻画出来）。worker 里业务服务再记一次
        // 就会出现两条一样的话 —— 回合上带着那条消息的 id，内容一致就直接复用。
        $preRecorded = TurnContext::current()?->meta('user_message_id');

        if (is_numeric($preRecorded)) {
            $existing = AiGenMessage::query()
                ->where('session_id', $session->id)
                ->where('role', 'user')
                ->find((int) $preRecorded);

            if ($existing !== null && $existing->content === $content) {
                return $existing;
            }
        }

        return AiGenMessage::query()->create([
            'session_id' => $session->id,
            'turn_id' => TurnContext::current()?->id,
            'stage' => $stage->value,
            'role' => 'user',
            'is_conversation' => true,
            'content' => $content,
            'selection_json' => $selection === [] ? null : $selection,
        ]);
    }

    /** 记录一条对话消息并累计用量 */
    public function recordMessage(
        AiGenSession $session,
        Stage $stage,
        string $role,
        string $content,
        ?TokenUsage $usage = null,
        ?string $model = null,
        ?string $reasoning = null,
        ?int $repairOfId = null,
        int $repairRound = 0,
    ): AiGenMessage {
        $message = AiGenMessage::query()->create([
            'session_id' => $session->id,
            'turn_id' => TurnContext::current()?->id,
            'stage' => $stage->value,
            'role' => $role,
            // system 这个角色只有一处在用：AI 回给用户的那句话
            'is_conversation' => $role === 'system',
            'content' => $content,
            'reasoning_content' => $reasoning,
            'token_usage' => $usage?->toArray(),
            'model' => $model,
            'repair_of_id' => $repairOfId,
            'repair_round' => $repairRound,
            // 计划模式（契约 43 · 2.1）：这条 AI 回复是在哪种模式下出的，取开回合时记下的；同步接口由调用方补写
            'edit_mode' => $role !== 'user' ? self::turnEditMode() : null,
        ]);

        if ($usage !== null) {
            $this->addUsage($session, $usage, $model);
        }

        // 模型每回一次话就是一次心跳：逐表单生成那一格能跑十来分钟，中间不报平安
        // 的话，读接口会把还活着的流水线当成失联给放掉
        if ($role === 'assistant') {
            AiGenSession::query()->whereKey($session->id)->update(['heartbeat_at' => now()]);
        }

        return $message;
    }

    private static function turnEditMode(): ?string
    {
        $mode = TurnContext::current()?->meta('edit_mode');

        return in_array($mode, ['direct', 'plan'], true) ? $mode : null;
    }

    public function addUsage(AiGenSession $session, TokenUsage $usage, ?string $model = null): void
    {
        $total = TokenUsage::fromArray($session->token_usage)->plus($usage);
        // 复测 F11：分段额度的起点（budget_base / budget_segment）跟着累计数一起存，别被覆盖掉
        $keep = array_intersect_key(is_array($session->token_usage) ? $session->token_usage : [], array_flip(['budget_base', 'budget_segment']));

        $session->update([
            'token_usage' => $total->toArray() + $keep,
            'model' => $model ?? $session->model,
        ]);
    }

    /**
     * 预算闸门。超预算就停手，别让一个跑飞的会话烧穿账户。
     */
    public function assertWithinBudget(AiGenSession $session): void
    {
        $budget = (int) config('deepseek.session_token_budget');

        if ($budget <= 0) {
            return;
        }

        $used = TokenUsage::fromArray($session->token_usage)->totalTokens;
        $base = (int) (($session->token_usage ?? [])['budget_base'] ?? 0);

        // 复测 F11：上限按段算（见 turnBudget）：这一段从 budget_base 起，用满一段才停；防的仍是一个回合里跑飞
        if ($used - $base >= $budget) {
            throw StageConflictException::budgetExceeded($used, $budget);
        }
    }

    /**
     * 复测 F11（会话 65）：每个客户回合开头先查上限，再调任何模型——以前先跑了折叠、路由才在生成那一步被拒，被拒的回合照样扣了 5.71 点。
     *
     * 超了怎么办（评估见交接单）：上限是「单会话累计 token」的防失控闸门，不是上下文长度，压缩对话不会让累计数变少；
     * 会话里每一轮带给模型的对话早已由「对话上下文」自动整理（只带摘要和最近几句），大系统累计数高是因为系统大、改得多，不是跑飞。
     * 所以：已经生成好的系统（正在改）用满一段，自动开下一段接着用（最多 deepseek.session_budget_segments 段），状态行告诉客户；
     * 段数也用满了，或者还在生成中（可能是跑飞），就在调模型之前停下，说清楚没扣点、怎么办。
     *
     * @return array{status: string, message: string}  status：ok / opened（开了新一段）/ exhausted（停）
     */
    public function turnBudget(AiGenSession $session): array
    {
        $budget = (int) config('deepseek.session_token_budget');
        if ($budget <= 0) {
            return ['status' => 'ok', 'message' => ''];
        }
        $usage = is_array($session->token_usage) ? $session->token_usage : [];
        $used = TokenUsage::fromArray($usage)->totalTokens;
        $base = (int) ($usage['budget_base'] ?? 0);
        if ($used - $base < $budget) {
            return ['status' => 'ok', 'message' => ''];
        }
        $segment = max(1, (int) ($usage['budget_segment'] ?? 1));
        $max = max(1, (int) config('deepseek.session_budget_segments', 5));
        $built = in_array($session->stage, [Stage::Import, Stage::Precheck], true) || $session->published_blueprint_id !== null;
        $wan = (int) round($used / 10000);

        if ($built && $segment < $max) {
            $session->update(['token_usage' => ['budget_base' => $used, 'budget_segment' => $segment + 1] + $usage]);

            return ['status' => 'opened', 'message' => '这个会话已经很长了（累计约 '.$wan.' 万 token），已自动续上第 '.($segment + 1).' 段额度（共 '.$max.' 段），接着改。'];
        }

        return ['status' => 'exhausted', 'message' => $built
            ? '这个会话已经很长了（累计约 '.$wan.' 万 token，'.$max.' 段额度都用完了），为防止失控先停在这里。这一句没有调用模型，没有扣点。要接着改，请平台管理员在「AI 设置 → 单会话 token 上限」调高后再说一次。'
            // 复测 F12（HK12 轻微）：生成中那句也要说去哪里调
            : '这个会话累计已用约 '.$wan.' 万 token，超过单会话上限，为防止失控先停在这里。这一句没有调用模型，没有扣点。要接着做，请平台管理员在「AI 设置 → 单会话 token 上限」调高后再说一次；也可以新开一个会话重新生成。'];
    }

    /**
     * 要求上游阶段已确认，否则当前阶段的输入根本不可信。
     *
     * @throws StageConflictException
     */
    public function assertStageReady(AiGenSession $session, Stage $stage): void
    {
        $required = match ($stage) {
            Stage::Outline => Stage::Clarify,
            Stage::Fields => Stage::Outline,
            Stage::Relations => Stage::Fields,
            Stage::Artifacts => Stage::Relations,
            Stage::Precheck => Stage::Artifacts,
            Stage::Import => Stage::Precheck,
            default => null,
        };

        if ($required === null) {
            return;
        }

        if ($this->blueprints->latestConfirmed($session, $required) === null) {
            throw StageConflictException::upstreamNotConfirmed($stage, $required);
        }
    }
}
