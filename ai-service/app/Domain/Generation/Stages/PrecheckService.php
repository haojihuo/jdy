<?php

namespace App\Domain\Generation\Stages;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Precheck\PrecheckReport;
use App\Domain\Generation\Precheck\PrecheckRule;
use App\Domain\Generation\Precheck\Rules\ApprovalRules;
use App\Domain\Generation\Precheck\Rules\CompletenessRule;
use App\Domain\Generation\Precheck\Rules\DataFlowRules;
use App\Domain\Generation\Precheck\Rules\FieldRules;
use App\Domain\Generation\Precheck\Rules\OutlineRules;
use App\Domain\Generation\Precheck\Rules\PrintRules;
use App\Domain\Generation\Precheck\Rules\RelationRules;
use App\Domain\Generation\Precheck\SelfHeal;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;

/**
 * 阶段 7：导入前全量校验。
 *
 * 不调模型。这一步的全部意义是把「导进去才发现」的问题提前到导入按钮之前，
 * 而能被机器判定的问题就该由机器判定 —— 问模型只会得到一个语气肯定的错误答案。
 *
 * 六类规则按目录 → 字段 → 关联 → 审批 → 打印 → 数据流的顺序跑，和依赖顺序一致：
 * 目录错了字段必然跟着错，先让用户改上游。
 */
class PrecheckService
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
    ) {}

    /** @return array<int, PrecheckRule> */
    private function rules(): array
    {
        return [
            new OutlineRules,
            new FieldRules,
            new RelationRules,
            new ApprovalRules,
            new PrintRules,
            new DataFlowRules,
            // 复测 F6 · S2：自动生成单据的条件自相矛盾（永远不触发）
            new \App\Domain\Generation\Precheck\Rules\DocRuleConditionRules,
        ];
    }

    /**
     * 对照行业蓝本算完整度。
     *
     * 排在最后：前六类回答「导得进去吗」，它回答「像不像一套真系统」。
     * 两个问题正交，先让用户把导不进去的错改完，再谈完不完整。
     */
    private function completenessRule(AiGenSession $session): CompletenessRule
    {
        return new CompletenessRule($session->knowledgePack());
    }

    /**
     * 跑一遍校验并把报告写进蓝图。
     *
     * 每次跑都存一个新版本：用户改完再校验时，两份报告的差异就是他这轮改动的效果。
     *
     * @throws StageConflictException
     */
    public function run(AiGenSession $session, ?int $userId = null): AiGenBlueprint
    {
        $this->sessions->assertStageReady($session, Stage::Precheck);

        $session = $this->sessions->beginGeneration($session, Stage::Precheck);

        // 只有一种改法的小毛病先由程序改好，不拿去拦客户（E3）
        [$current, $healed] = SelfHeal::apply($this->blueprints->latest($session));
        $report = new PrecheckReport;
        foreach ($healed as $said) {
            $report->add($said);
        }

        foreach ($this->rules() as $rule) {
            $rule->check($current, $report);
        }

        $completeness = $this->completenessRule($session);
        $completeness->check($current, $report);

        // 契约 17 · A6 / A7（AG2）：生成规则机检结果标黄；通用模式补两条质量门槛
        $customPages = \App\Domain\CustomPage\CustomPage::query()->where('session_id', $session->id)->count();
        (new \App\Domain\Generation\Precheck\Rules\GenerationRulesCheck(
            app(\App\Domain\Rules\RuleService::class)->effective((int) $session->company_id),
            $customPages,
        ))->check($current, $report);

        if (\App\Domain\Expert\GenericMode::active($session)) {
            (new \App\Domain\Generation\Precheck\Rules\GenericQualityRule)->check($current, $report);
        }

        $blueprint = $current->with('precheck', $report->toArray());

        // 契约 17 · A9：发布器凭会话号去 ai_custom_pages 取自定义页面（预检之后改判也能生效）
        if ($customPages > 0 || \App\Domain\CapabilityFit\FitService::enabled()) {
            $blueprint = $blueprint->with('custom_pages_ref', ['session_id' => (int) $session->id]);
        }

        // 完整度存在会话上而不是蓝图里：它是「这一版离蓝本还差多远」的当下判断，
        // 回退到历史版本时该跟着那一版重算，而不是把当时的分数一起翻出来
        $session->update(['completeness_json' => $completeness->result()]);

        $record = $this->sessions->completeGeneration($session, Stage::Precheck, $blueprint, $userId ?? $session->user_id);

        // 有 error 就把会话标成失败状态，前端据此禁用「开始导入」
        if (! $report->passed()) {
            $this->sessions->failGeneration(
                $session,
                '导入前校验发现 '.count($report->errors()).' 个必须修复的问题。',
            );
        }

        return $record;
    }

    /**
     * 确认校验结果，进入导入。
     *
     * 没过的报告不允许确认 —— 状态机里也有同样一道闸（SessionService::confirmStage），
     * 两处都拦是故意的：这道门后面就是往租户库里写数据了。
     *
     * @throws StageConflictException
     */
    public function confirm(AiGenSession $session, ?int $userId = null): AiGenSession
    {
        $blueprint = $this->blueprints->latest($session);

        if (! $blueprint->precheckPassed()) {
            throw StageConflictException::precheckNotPassed();
        }

        return $this->sessions->confirmStage($session, $userId);
    }
}
