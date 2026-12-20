<?php

namespace App\Domain\Generation\Precheck\Rules;

use App\Domain\Expert\KnowledgePack;
use App\Domain\Expert\OutlinePhase;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Precheck\PrecheckIssue;
use App\Domain\Generation\Precheck\PrecheckReport;
use App\Domain\Generation\Precheck\PrecheckRule;
use App\Domain\Generation\Stage;

/**
 * 对照行业蓝本算一个完整度分。
 *
 * 前面五类规则回答的是「这套东西导得进去吗」，这一条回答的是另一个问题：
 * 「这套东西像不像一套真正的安全生产管理系统」。两者是正交的 —— 一套只有
 * 三张表的系统可以完美通过全部导入校验。
 *
 * 一律只出 warning，不阻塞导入。客户可能就是不需要危化品管理，把「不够完整」
 * 变成拦路虎，用户只会学会点「忽略」。
 */
class CompletenessRule implements PrecheckRule
{
    /** @var array<int, array{kind: string, label: string, reason: string, locator: array<string, mixed>}> */
    private array $missing = [];

    /** @var array<string, true> 已经报过整张缺失的表单，用来给多条字段规则去重 */
    private array $reportedForms = [];

    private int $total = 0;

    public function __construct(private readonly KnowledgePack $pack) {}

    public function category(): string
    {
        return PrecheckIssue::CATEGORY_OUTLINE;
    }

    public function check(Blueprint $blueprint, PrecheckReport $report): void
    {
        $this->missing = [];
        $this->reportedForms = [];
        $this->total = 0;

        if ($this->pack->isEmpty()) {
            return;
        }

        $selected = array_flip($blueprint->selectedModuleKeys());

        foreach ($this->pack->completenessRules() as $rule) {
            match ((string) ($rule['kind'] ?? '')) {
                'module_required' => $this->checkModule($blueprint, $rule, $selected),
                'field_required' => $this->checkField($blueprint, $rule),
                default => null,
            };
        }

        if ($this->total === 0 || $this->missing === []) {
            return;
        }

        $report->add(PrecheckIssue::warning(
            $this->category(),
            'completeness.below_blueprint',
            sprintf(
                '对照行业蓝本，这套系统的完整度是 %d%%，还差 %d 项：%s。',
                $this->score(),
                count($this->missing),
                implode('、', array_slice(array_column($this->missing, 'label'), 0, 5))
                    .(count($this->missing) > 5 ? ' 等' : ''),
            ),
            '可以在工作台点「让专家补齐」，由专家按蓝本把缺的模块与字段补上；确实用不到的忽略即可。',
            PrecheckIssue::locator(Stage::Outline->value),
        ));
    }

    /** 0~100。没有规则可对照时给 100 —— 没有标尺不等于不合格 */
    public function score(): int
    {
        if ($this->total === 0) {
            return 100;
        }

        return (int) round((($this->total - count($this->missing)) / $this->total) * 100);
    }

    /**
     * 缺了哪些东西。前端拿它渲染缺项抽屉，autofix 拿它生成补齐操作。
     *
     * @return array<int, array{kind: string, label: string, reason: string, locator: array<string, mixed>}>
     */
    public function missing(): array
    {
        return $this->missing;
    }

    /** @return array{score: int, total: int, missing: array<int, array<string, mixed>>} */
    public function result(): array
    {
        return [
            'score' => $this->score(),
            'total' => $this->total,
            'missing' => $this->missing,
        ];
    }

    /**
     * @param  array<string, mixed>  $rule
     * @param  array<string, int>  $selected
     */
    private function checkModule(Blueprint $blueprint, array $rule, array $selected): void
    {
        $moduleKey = (string) ($rule['module'] ?? '');

        if ($moduleKey === '') {
            return;
        }

        $packModule = $this->pack->module($moduleKey);

        // 客户明确没勾的可选模块不算缺项：他就是不需要危化品管理，
        // 硬算进分母只会让分数永远上不去，然后所有人都不再看这个分数
        if (($packModule['priority'] ?? '') === KnowledgePack::PRIORITY_OPTIONAL && ! isset($selected[$moduleKey])) {
            return;
        }

        $covered = in_array($moduleKey, array_column($blueprint->formColumns(), 'module'), true);

        // 说好以后再加的不是漏了
        if (! $covered && OutlinePhase::modulePostponed($blueprint, $moduleKey)) {
            return;
        }

        $this->total++;

        if ($covered) {
            return;
        }

        $this->missing[] = [
            'kind' => 'module',
            'key' => $moduleKey,
            'label' => (string) ($packModule['name'] ?? $moduleKey),
            'reason' => '蓝本要求有这个模块，但栏目树里一张对应的表单都没有。',
            // 整个模块都不在：同上，没有栏目可跳
            'locator' => PrecheckIssue::locator(Stage::Outline->value, ['module' => $moduleKey]),
        ];
    }

    /** @param array<string, mixed> $rule */
    private function checkField(Blueprint $blueprint, array $rule): void
    {
        $formKey = (string) ($rule['form'] ?? '');
        $code = (string) ($rule['code'] ?? '');

        if ($formKey === '' || $code === '') {
            return;
        }

        $packForm = $this->pack->form($formKey);
        $packFormName = (string) ($packForm['name'] ?? '');
        // 蓝本里的 key 和生成出来的栏目 key 对不上是常态 —— 生成时 key 是现造的
        $column = $this->findColumn($blueprint, $formKey, $packFormName);

        // 表单本身就不在，这条字段规则记在表单头上而不是字段头上：
        // 让用户去一张不存在的表里找一个字段，是最没用的提示
        if ($column === null) {
            // 一张表单上常挂着好几条字段规则。整张表都不在的时候，每条规则各报
            // 一次，用户在抽屉里会看到几条一模一样的「缺这张表」，缺项数和分母
            // 也跟着虚高。补齐时补的是同一张表，所以只该算一项
            if (isset($this->reportedForms[$formKey]) || OutlinePhase::postponed($blueprint, $packFormName)) {
                return;
            }

            $this->reportedForms[$formKey] = true;
            $this->total++;
            $this->missing[] = [
                'kind' => 'form',
                'key' => $formKey,
                'label' => $packFormName !== '' ? $packFormName : $formKey,
                'reason' => '蓝本要求有这张表单，但栏目树里没有。',
                // 整张表都不在：没有能跳的栏目，column_key 不给（前端归到顶部全局提示）；pack_form 是新键名，form 保留兼容
                'locator' => PrecheckIssue::locator(Stage::Outline->value, ['pack_form' => $formKey, 'form' => $formKey]),
            ];

            return;
        }

        $this->total++;
        $columnKey = (string) ($column['key'] ?? '');
        $label = $this->packFieldLabel($packForm, $code);

        foreach ($blueprint->fields($columnKey) as $field) {
            if ((string) ($field['code'] ?? '') === $code) {
                return;
            }

            // code 是模型现起的，未必和蓝本一致；标签对上也算有
            if ($label !== '' && (string) ($field['label'] ?? '') === $label) {
                return;
            }
        }

        $this->missing[] = [
            'kind' => 'field',
            'key' => $code,
            'form' => $columnKey,
            'label' => ($column['name'] ?? $columnKey).' · '.($label !== '' ? $label : $code),
            'reason' => '蓝本要求这张表单有这个字段。',
            // H2：统一带 column_key / field_code（前端按它给目录树标色、跳栏目）；form / code 是老键，保留兼容
            'locator' => PrecheckIssue::locator(Stage::Fields->value, [
                'column_key' => $columnKey,
                'field_code' => $code,
                'form' => $columnKey,
                'code' => $code,
            ]),
        ];
    }

    /**
     * 先按 key 找，再按表单名找。
     *
     * @return array<string, mixed>|null
     */
    private function findColumn(Blueprint $blueprint, string $formKey, string $formName): ?array
    {
        foreach ($blueprint->formColumns() as $column) {
            if ((string) ($column['key'] ?? '') === $formKey) {
                return $column;
            }
        }

        if ($formName === '') {
            return null;
        }

        foreach ($blueprint->formColumns() as $column) {
            if ((string) ($column['name'] ?? '') === $formName) {
                return $column;
            }
        }

        return null;
    }

    /** @param array<string, mixed>|null $packForm */
    private function packFieldLabel(?array $packForm, string $code): string
    {
        foreach (is_array($packForm['fields'] ?? null) ? $packForm['fields'] : [] as $field) {
            if ((string) ($field['code'] ?? '') === $code) {
                return (string) ($field['label'] ?? '');
            }
        }

        return '';
    }
}
