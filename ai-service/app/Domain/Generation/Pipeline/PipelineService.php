<?php

namespace App\Domain\Generation\Pipeline;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use Illuminate\Support\Facades\DB;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\Precheck\PrecheckReport;
use App\Domain\Generation\Precheck\Rules\CompletenessRule;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ArtifactsService;
use App\Domain\Generation\Stages\FieldsService;
use App\Domain\Generation\Stages\PrecheckService;
use App\Domain\Generation\Stages\RelationsService;
use App\Domain\Generation\Turn\TurnStream;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;
use Throwable;

/**
 * 目录确认之后那一段无人值守的流水线。
 *
 * 工作台的产品要求是「确认需求一次、确认目录一次，剩下的自己跑完」。实现上
 * 没有引入队列：每次只推进一个阶段然后把控制权交回前端，由前端接着调下一次。
 * 这样做的理由是两条——
 *  1. 每个阶段都在网关 300s 超时以内，一次跑完四个阶段则未必；
 *  2. 页面刷新/断网后，前端照着会话当前 stage 再调一次就能原地续跑，
 *     不需要额外的任务表和补偿逻辑。
 *
 * 阶段本身的自动确认在 {@see SessionService::completeGeneration} 里做，
 * 这里只负责「下一步该跑哪个阶段」。
 */
class PipelineService
{
    /** 一次补齐最多处理几条缺项 */
    private const MAX_FILL_PER_ROUND = 12;

    public function __construct(
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
        private readonly FieldsService $fields,
        private readonly RelationsService $relations,
        private readonly ArtifactsService $artifacts,
        private readonly PrecheckService $precheck,
        private readonly ModifyService $modify,
    ) {}

    /**
     * 推进一个阶段。
     *
     * @return array{stage: Stage, record: AiGenBlueprint|null, done: bool}
     *
     * @throws StageConflictException
     */
    public function advance(AiGenSession $session, ?int $userId = null): array
    {
        $this->assertStudio($session);

        $phase = $session->phaseOrDerived();

        // 需求与目录必须由人点确认，流水线不越过这两道门
        if ($phase === SessionPhase::Drafting || $phase === SessionPhase::Clarified) {
            throw StageConflictException::nothingToGenerate($session->stage);
        }

        $stage = $session->stage;

        try {
            $record = match ($stage) {
                // 只补还没有字段的表单：用户加了一张表单回到这一格时，其余几十张
                // 已经生成好的没理由重来一遍 —— 既慢，还会把他改过的字段冲掉
                Stage::Fields => $this->runFields($session, $userId),
                Stage::Relations => $this->relations->resolve($session, $userId),
                Stage::Artifacts => $this->runArtifacts($session, $userId),
                Stage::Precheck => $this->runPrecheck($session, $userId),
                // 已经跑到发布/完成阶段：没有下一步要跑的东西，不算错
                Stage::Import, Stage::Done => null,
                default => throw StageConflictException::nothingToGenerate($stage),
            };
        } catch (Throwable $e) {
            $this->releaseFromGenerating($session, $e);

            throw $e;
        }

        $session->refresh();

        return [
            'stage' => $stage,
            'record' => $record,
            'done' => $this->isPipelineDone($session),
        ];
    }

    /**
     * 字段那一格：缺哪张补哪张。
     *
     * 第一次生成时所有表单都没字段，等于全量；用户加了一张表单回到这一格时只补那一张，
     * 其余几十张已经生成好的没理由重来 —— 既慢，还会把他改过的字段冲掉。
     * 一张都不缺（例如撤回之后指针停在这里）就直接确认往下走。
     */
    private function runFields(AiGenSession $session, ?int $userId): ?AiGenBlueprint
    {
        $blueprint = $this->blueprints->latest($session);
        $missing = [];
        $total = 0;

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');

            if ($key === '') {
                continue;
            }

            $total++;

            if ($blueprint->fields($key) === []) {
                $missing[] = $key;
            }
        }

        if ($total > 0 && $missing === [] && $this->blueprints->latestRecord($session, Stage::Fields) !== null) {
            $this->fields->confirm($session, $userId);

            return $this->blueprints->latestRecord($session, Stage::Fields);
        }

        return $this->fields->generate($session, count($missing) === $total ? [] : $missing);
    }

    /**
     * 把流水线丢进后台队列。
     *
     * 幂等：后台已经有活着的进程在跑这个会话时，不再派第二个 —— 用户刷新三次页面
     * 只能有一条流水线。返回 true 表示这次真的派了任务。
     *
     * @throws StageConflictException
     */
    public function start(AiGenSession $session, ?int $userId = null): bool
    {
        $this->assertStudio($session);

        /*
         * 「看一眼有没有在跑 → 标成排队 → 派任务」必须是原子的（审计 Z-120）：
         * 以前中间没有锁，两个并发请求都能看到「没在跑」，各派一个任务；worker 多于一个时会并行改同一份蓝图。
         * 这里对会话行加行锁，第二个请求要等第一个把「已排队」写进去才读得到，自然走 isAlive 分支返回 false。
         * 任务在事务提交之后再派：否则 worker 可能在提交前领到任务，读到的还是旧状态。
         */
        $dispatch = DB::transaction(function () use ($session, $userId): bool {
            $locked = AiGenSession::query()->whereKey($session->id)->lockForUpdate()->first();
            if ($locked === null) {
                return false;
            }

            return $this->claimStart($locked, $userId);
        });
        $session->refresh();

        if ($dispatch) {
            \App\Jobs\RunPipelineJob::dispatch($session->id, $userId);
        }

        return $dispatch;
    }

    /** 在会话行锁里判断并占位；返回 true 表示调用方应当派任务 */
    private function claimStart(AiGenSession $session, ?int $userId): bool
    {
        if ($this->isPipelineDone($session) && $session->phaseOrDerived() !== SessionPhase::Generating) {
            return false;
        }

        if (PipelineProgress::isAlive($session)) {
            return false;
        }

        $phase = $session->phaseOrDerived();

        if ($phase === SessionPhase::Drafting || $phase === SessionPhase::Clarified) {
            throw StageConflictException::nothingToGenerate($session->stage);
        }

        PipelineProgress::queued($session, $userId);

        // 相位立刻切到「生成中」，而不是等第一段（字段）跑完再切。
        // 目录刚确认时相位是 outlined，字段那一格要跑好几分钟；这期间刷新页面，
        // 前端只看相位会以为什么都没在跑，正在生成的提示就没了。
        if (! $session->phaseOrDerived()->isPublished()) {
            $session->update(['phase' => SessionPhase::Generating->value, 'last_error' => null]);
        }

        // 回合在派任务之前就开：接口回去的会话上已经带着 turn，浏览器立刻就能订阅，
        // 不用等 worker 领到任务。worker 进来 resume 这同一个回合接着写
        TurnStream::healStale($session);

        if (! TurnStream::isRunning($session)) {
            TurnStream::begin($session, 'pipeline', ['label' => '正在生成']);
        }

        return true;
    }

    /**
     * 用户按了停。
     *
     * 跑在后台的那一段不会被打断（打断一半的字段生成只会留下半张表），下一段开始前
     * 会看到这个标记收手。会话随后落到「待修正」：那里既能让 AI 接着跑，也能直接下指令。
     */
    public function requestStop(AiGenSession $session): void
    {
        PipelineProgress::requestStop($session);
    }

    /** 后台任务看到停止标记之后调用：把会话从「生成中」放出来 */
    public function markStopped(AiGenSession $session): void
    {
        $session->refresh();

        if ($session->phaseOrDerived() !== SessionPhase::Generating) {
            return;
        }

        $session->update([
            'phase' => SessionPhase::NeedsFix->value,
            'status' => SessionStatus::Active->value,
            'last_error' => '生成已手动停止。可以让 AI 接着跑完，或直接告诉它要改什么。',
        ]);
    }

    /**
     * 心跳停了很久、相位却还卡在「生成中」的会话，放出来。
     *
     * 这是进程被 kill、机器重启、worker 超时之后唯一的出路。读接口每次都顺手查一下，
     * 代价是一次时间比较，换来的是用户永远不会对着一个转不完的进度条束手无策。
     */
    public function healStale(AiGenSession $session, bool $force = false): bool
    {
        if (! $session->isStudio()) {
            return false;
        }

        $session->refresh();

        $stuckGenerating = $session->phaseOrDerived() === SessionPhase::Generating
            || $session->status === SessionStatus::Generating;

        if (! $stuckGenerating) {
            return false;
        }

        // 只认「多久没动静」这一件事，不看进度记录长什么样。
        //
        // 之前这里把「进度记录是上一轮留下的 done」当成失联：同意方案 / 直接修改之后
        // commit 把相位拨到 generating、等前端来派流水线，这中间前端先读一次会话 ——
        // 进度还是旧的 done、心跳也不新鲜，立刻就被当失联放到「待修正」，用户看到的
        // 是刚改完就报「有几处没生成好」，而流水线一次都没跑。
        if (! $force && ! $this->isIdleTooLong($session)) {
            return false;
        }

        if (is_array($session->progress_json) && in_array($session->progress_json['status'] ?? '', [PipelineProgress::QUEUED, PipelineProgress::RUNNING], true)) {
            PipelineProgress::finished($session, PipelineProgress::FAILED, '后台生成进程失联，已自动释放');
        }

        if ($session->status === SessionStatus::Generating) {
            $session->update(['status' => SessionStatus::Active->value]);
        }

        // 半成品和回合一起收：读到的得是最近一个正式版本，对话区也别再转圈
        $this->blueprints->clearWorking($session);
        TurnStream::healStale($session, '后台生成进程失联，已自动释放');

        $this->releaseFromGenerating($session, new \RuntimeException('后台生成进程失联，已自动释放。可以让 AI 接着跑完，或直接下指令。'));

        return true;
    }

    /**
     * 心跳和最近一次写会话，两者取新的那个；超过阈值才算失联。
     *
     * commit 只动 updated_at 不动 heartbeat_at，所以不能只看心跳 —— 刚改完蓝图的
     * 会话心跳可能还是十分钟前流水线留下的。
     */
    private function isIdleTooLong(AiGenSession $session): bool
    {
        $marks = array_filter([$session->heartbeat_at, $session->updated_at]);

        if ($marks === []) {
            return true;
        }

        $latest = max(array_map(static fn ($t) => $t->getTimestamp(), $marks));

        return now()->getTimestamp() - $latest >= PipelineProgress::STALE_AFTER_SECONDS;
    }

    /**
     * 流水线跑不动的时候，别把会话丢在「生成中」。
     *
     * 「生成中」这个相位不接受修改指令，界面上也没有任何确认卡片 —— 一旦某一
     * 格抛错而相位留在这里，用户会看到一个永远转不完的进度条，既不能重试也
     * 不能说话，只能放弃这个会话。落到「待修正」则两条路都还在：让 AI 自己
     * 修一轮，或者直接下一句指令。
     *
     * 并发冲突（409）不在此列：那是另一个请求正在跑，改相位只会把它的结果
     * 覆盖掉。
     */
    private function releaseFromGenerating(AiGenSession $session, Throwable $error): void
    {
        if ($error instanceof StageConflictException && $error->status === 409) {
            return;
        }

        $session->refresh();

        if ($session->phaseOrDerived() !== SessionPhase::Generating) {
            return;
        }

        // 目录那道门压根没过，说明阶段指针是被越级拨过来的。放回门口重新等
        // 用户确认，而不是丢进「待修正」—— 那里给的自动修复入口同样要求目录
        // 已确认，按下去只会再错一次。
        if ($this->blueprints->latestConfirmed($session, Stage::Outline) === null) {
            $this->refileAsOutline($session);

            $session->update([
                'stage' => Stage::Outline->value,
                'phase' => SessionPhase::Clarified->value,
                'last_error' => null,
            ]);

            return;
        }

        $session->update([
            'phase' => SessionPhase::NeedsFix->value,
            'last_error' => mb_substr($error->getMessage(), 0, 2000),
        ]);
    }

    /**
     * 把最新那版蓝图重新归到目录名下。
     *
     * 越级时存下来的蓝图挂在 relations/fields 名下，可它的内容其实只是一版
     * 改过的目录。不改回来的话有两处会对不上：确认目录时找到的是改动之前的
     * 那一版，版本历史里这一条也会显示成「关联」，撤回过去会再次越级。
     *
     * 只动最新一条：更早的版本是如实发生过的历史，没有理由改写。
     */
    private function refileAsOutline(AiGenSession $session): void
    {
        $latest = $this->blueprints->latestRecord($session);

        if ($latest !== null && $latest->stage !== Stage::Outline) {
            $latest->update(['stage' => Stage::Outline->value, 'confirmed' => false]);
        }
    }

    /**
     * 预检那一格：先做能力匹配与自定义页面需求书（契约 17 · A8，AG2），再跑预检。
     *
     * 放在这里而不是另开一个阶段：字段、审批、看板此刻都已生成，判断「标准能力够不够」有实物可依，
     * 需求书也能引用真实的表单 / 字段逻辑键。匹配只自动跑一次（之后用户在工作台改判或手动重跑）；
     * 需求书只补还没写的。两样都不拦流水线：出错记在匹配表上，预检照跑。
     */
    private function runPrecheck(AiGenSession $session, ?int $userId): AiGenBlueprint
    {
        if (\App\Domain\CapabilityFit\FitService::enabled() && $session->isStudio()) {
            try {
                $fit = app(\App\Domain\CapabilityFit\FitService::class);
                if ($fit->current($session) === null) {
                    $fit->run($session);
                }
                app(\App\Domain\CustomPage\SpecWriter::class)->writePending($session);
            } catch (Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('ai.capability_fit.failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
            $session->refresh();
        }

        return $this->precheck->run($session, $userId);
    }

    /**
     * 产物阶段：该重新选型，还是照着原选型重新展开。
     *
     * 只在「有流程表单还没有审批流」时才让模型重新选型 —— 那意味着这是第一次
     * 生成，或者 AI 修改新增了流程表单。其余情况（只动了字段、只调了某个审批
     * 节点）走确定性展开：既省一次 token，也不会把上一轮已经定好的审批级数
     * 悄悄改成另一套。
     *
     * 这个判断刻意从蓝图结构推导，而不是靠一个「脏」标记：标记要么得多存一个
     * 蓝图版本去清，要么得原地改历史版本，两条路都比重新数一遍栏目更糟。
     */
    private function runArtifacts(AiGenSession $session, ?int $userId): AiGenBlueprint
    {
        $blueprint = $this->blueprints->latest($session);
        $covered = array_flip(array_map(
            static fn (array $flow): string => (string) ($flow['__columnKey'] ?? ''),
            $blueprint->approvalFlows(),
        ));

        foreach ($blueprint->flowFormColumns() as $column) {
            if (! isset($covered[(string) ($column['key'] ?? '')])) {
                return $this->artifacts->generate($session);
            }
        }

        if ($blueprint->approvalFlows() === [] && $blueprint->printTemplates() === []) {
            return $this->artifacts->generate($session);
        }

        return $this->artifacts->reexpand($session, $userId);
    }

    /**
     * 流水线跑完了没有。
     *
     * 判据是相位而不是阶段：预检没过时阶段也会停在 precheck，但那属于
     * 「要人介入」而不是「跑完了」，两者对前端的意义完全不同。
     */
    public function isPipelineDone(AiGenSession $session): bool
    {
        $phase = $session->phaseOrDerived();

        // 已发布的系统改完之后相位一直是 published，不能只看相位：那会在第一格
        // （关联）跑完就宣布结束，产物重展开和预检永远轮不到 —— 用户看到的就是
        // 一份 0 行 0 列的打印模板。这里改成看阶段指针有没有走过预检。
        if ($phase === SessionPhase::Published) {
            return $this->publishedPipelineDone($session);
        }

        // 用户自己按停的也落在「待修正」，但后面几格还没做：当成跑完的话，「接着生成」点了没有任何反应
        if ($phase === SessionPhase::NeedsFix && PipelineProgress::stoppedByUser($session)) {
            return false;
        }

        return $phase === SessionPhase::Ready
            || $phase === SessionPhase::NeedsFix
            || $phase === SessionPhase::Archived;
    }

    /**
     * 已发布会话的流水线终点。
     *
     * 预检过了会被自动确认，指针推到 import 之后；没过则指针停在 precheck、
     * 状态是「失败」或「等确认」—— 那是要人来修，同样算跑完，否则会原地重跑预检。
     */
    private function publishedPipelineDone(AiGenSession $session): bool
    {
        $stage = $session->stage;

        if ($stage->isAtOrAfter(Stage::Import)) {
            return true;
        }

        return $stage === Stage::Precheck
            && in_array($session->status, [SessionStatus::AwaitingConfirmation, SessionStatus::Failed], true);
    }

    /**
     * 自动修一轮。
     *
     * 只处理「表单没生成出来」这一类确定能靠重跑解决的问题：把失败的表单
     * 重新生成，然后让流水线继续往下走。字段语义上的毛病（缺个责任人、
     * 审批链不对）不在这里猜，交给用户用一句话指令去改。
     *
     * @return array{retried: array<int, string>, stage: Stage}
     *
     * @throws StageConflictException
     */
    public function autofix(AiGenSession $session, ?int $userId = null): array
    {
        $this->assertStudio($session);

        $blueprint = $this->blueprints->latest($session);
        $missing = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');

            if ($key !== '' && $blueprint->fields($key) === []) {
                $missing[] = $key;
            }
        }

        if ($missing === []) {
            // 没有空表单可补，那就把流水线从当前阶段再推一格：
            // 关联/产物/预检都是纯计算或幂等重跑，重来一次没有副作用。
            $this->rewindTo($session, $this->rerunStageFor($session->stage));
        } else {
            // 字段阶段已经被自动确认推到了下游，重跑前要先把阶段拉回来。
            // 真正的补跑交给后台流水线：字段那一格只会补还没有字段的表单
            $this->rewindTo($session, Stage::Fields);
        }

        $this->start($session->refresh(), $userId);

        return ['retried' => $missing, 'stage' => $session->refresh()->stage];
    }

    /**
     * 让专家按行业蓝本补齐缺项。
     *
     * 不新写一条生成路径：把缺项写成一句话需求，交给已有的 modify 旁路。
     * 补齐和用户手动说「加一个动火作业票」本质是同一件事，共用一条路子，
     * 下游的校验、打补丁、阶段回拨、重跑关联与产物全都白得。
     *
     * 一次只补一批。缺二十项时一口气塞给模型，它会把后半段草草了事；
     * 前端按返回的 remaining 再调一次即可。
     *
     * @return array{filled: array<int, string>, remaining: int, score: int, stage: Stage}
     *
     * @throws StageConflictException
     */
    public function fillMissing(AiGenSession $session, ?int $userId = null): array
    {
        $this->assertStudio($session);

        $rule = new CompletenessRule($session->knowledgePack());
        $rule->check($this->blueprints->latest($session), new PrecheckReport);

        $missing = $rule->missing();
        $session->update(['completeness_json' => $rule->result()]);

        if ($missing === []) {
            return ['filled' => [], 'remaining' => 0, 'score' => $rule->score(), 'stage' => $session->stage];
        }

        $batch = array_slice($missing, 0, self::MAX_FILL_PER_ROUND);
        $this->modify->modify($session, $this->fillInstruction($batch), [], $userId);

        return [
            'filled' => array_column($batch, 'label'),
            'remaining' => max(0, count($missing) - count($batch)),
            'score' => $rule->score(),
            'stage' => $session->refresh()->stage,
        ];
    }

    /**
     * 把缺项写成给模型看的一句话。
     *
     * @param  array<int, array<string, mixed>>  $missing
     */
    private function fillInstruction(array $missing): string
    {
        $lines = ['对照行业蓝本，这套系统还缺下面这些东西，请补齐（只补这些，不要顺手改别的）：'];

        foreach ($missing as $item) {
            $lines[] = match ((string) $item['kind']) {
                'module' => '- 缺整个模块「'.$item['label'].'」：请新建这个模块下该有的表单。',
                'form' => '- 缺表单「'.$item['label'].'」：请新建这张表单。',
                default => '- 表单字段缺失：'.$item['label'].'，请补上这个字段。',
            };
        }

        return implode("\n", $lines);
    }

    /** 重跑当前阶段时该回到哪一格 */
    private function rerunStageFor(Stage $stage): Stage
    {
        return match ($stage) {
            Stage::Import, Stage::Done => Stage::Precheck,
            Stage::Fields => Stage::Fields,
            default => $stage,
        };
    }

    /**
     * 把阶段指针挪回上游，供重跑。
     *
     * 只动 stage 与 phase，不碰蓝图：上游阶段的 confirmed 记录还在，
     * assertStageReady 照样能通过。
     */
    private function rewindTo(AiGenSession $session, Stage $stage): void
    {
        if ($session->stage === $stage) {
            return;
        }

        $session->update([
            'stage' => $stage->value,
            'phase' => $session->phaseOrDerived()->isPublished()
                ? SessionPhase::Published->value
                : SessionPhase::Generating->value,
            'last_error' => null,
        ]);
    }

    private function assertStudio(AiGenSession $session): void
    {
        if (! $session->isStudio()) {
            throw StageConflictException::studioOnly();
        }
    }
}
