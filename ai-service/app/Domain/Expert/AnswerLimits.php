<?php

namespace App\Domain\Expert;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 追问卡上的答案是硬约束（W3 · 大系统验证问题 3）。
 *
 * 会话 42：「现场会发生哪些特殊作业」只勾了动火、受限空间、高处、吊装、临时用电五类，「是否构成重大危险源」
 * 选的是「是，但未构成重大危险源」，标准档目录里却照蓝本建了盲板抽堵、动土、断路三张作业票和「重大危险源档案」。
 * 蓝本是按「大多数企业」写的，客户的答案说了他不是那种企业，就不能再按蓝本建。
 *
 * 从每道答过的题里取「客户没选的选项」，清成一个业务词（「是，且构成重大危险源」→「重大危险源」）：
 *  - 客户选了的选项里也有这个词、而且不是否定说的（「未构成重大危险源」是否定），不算排除；
 *  - 「没有」「几乎没有」「偶尔」「多台」这类程度、频次的选项不是业务对象，不拿来排除；
 *  - 客户原话里点名要了的，不排除。
 * 目录里名字带这些词的表单不建（OutlinePhase 选表时就不选，模型给了也裁掉），裁了什么照实告诉客户。
 */
final class AnswerLimits
{
    /** 程度、频次、范围这类选项：不是业务对象，没选它不代表不要哪类表 */
    private const GENERIC = '/没有|不涉及|基本|几乎|偶尔|经常|少量|多台|多个|若干|其他|其它|都有|全部|不确定|不清楚|暂时|以后|规模|一般|较大|较小|很少|很多|大量|自填|仅/u';

    /** @param list<array{term: string, label: string, question: string}> $terms */
    private function __construct(public readonly array $terms) {}

    public static function of(Blueprint $blueprint, string $intent = ''): self
    {
        $answers = $blueprint->answers();
        $terms = [];
        // 复测 F14（HK14 · B2）：选中的模块名（「期末盘点」模块选了，就不能因为别的题没勾「期末盘点表」把它去掉）
        $modules = implode('|', array_map(static fn (array $m): string => (string) ($m['name'] ?? ''), array_filter($blueprint->modules(), static fn (array $m): bool => (bool) ($m['selected'] ?? $m['recommended'] ?? false))));

        foreach ($blueprint->questions() as $question) {
            $key = (string) ($question['key'] ?? '');
            $picked = array_map('strval', (array) ($answers[$key] ?? []));

            if ($key === '' || $picked === []) {
                continue;   // 没答的题不算约束
            }
            // 复测 F14（HK14 · B2）：「哪些单据要打印 / 提醒 / 导出」问的是怎么用这张表，没勾不等于不要这张表
            if (preg_match('/打印|纸质|导出|提醒|通知|推送|签字留档|格式|样式|模板/u', (string) ($question['title'] ?? '')) === 1) {
                continue;
            }

            $options = is_array($question['options'] ?? null) ? $question['options'] : [];
            $chosenLabels = [];

            foreach ($options as $option) {
                if (in_array((string) ($option['key'] ?? ''), $picked, true)) {
                    $chosenLabels[] = (string) ($option['label'] ?? '');
                }
            }

            foreach ($options as $option) {
                if (in_array((string) ($option['key'] ?? ''), $picked, true)) {
                    continue;
                }

                $label = (string) ($option['label'] ?? '');

                // 单选题的选项多是「怎么做」的二选一（按天数 / 按日期），没选不代表不要那类表；
                // 只有「是，且构成重大危险源」这种说「有没有」的选项，没选才是不要
                if (($question['type'] ?? 'single') !== 'multiple' && preg_match('/^(是|有|构成|涉及|存在|使用|需要)|构成/u', $label) !== 1) {
                    continue;
                }

                $term = self::term($label);

                if ($term === null || ($intent !== '' && mb_strpos($intent, $term) !== false)) {
                    continue;
                }
                // 复测 F14（HK14 · B2）：原话说了「每学期末盘点一次」、或者选了「期末盘点」模块，就是要「期末盘点表」
                $stem = (string) preg_replace('/(登记表|记录表|申请单|登记|记录|表|单)$/u', '', $term);
                if (mb_strlen($stem) >= 2 && (($intent !== '' && mb_strpos($intent, $stem) !== false) || ($modules !== '' && mb_strpos($modules, $stem) !== false))) {
                    continue;
                }

                if (self::affirmedIn($term, $chosenLabels)) {
                    continue;
                }

                $terms[] = ['term' => $term, 'label' => $label, 'question' => (string) ($question['title'] ?? '')];
            }
        }

        return new self($terms);
    }

    public function isEmpty(): bool
    {
        return $this->terms === [];
    }

    /** 这张表单是不是客户在追问卡上没选的那类；是的话返回原来的选项文字 */
    public function excludes(string $formName): ?string
    {
        foreach ($this->terms as $t) {
            if (mb_strpos($formName, $t['term']) !== false) {
                return $t['label'];
            }

            // 「动土作业」对「动土作业许可证」；「盲板抽堵」对「盲板抽堵安全作业票」；也认去掉「作业」的短词
            $short = (string) preg_replace('/(作业|管理|情况|设备)$/u', '', $t['term']);
            if ($short !== $t['term'] && mb_strlen($short) >= 2 && mb_strpos($formName, $short) !== false && preg_match('/作业|许可|票|证/u', $formName) === 1) {
                return $t['label'];
            }
        }

        return null;
    }

    /**
     * 目录里客户没选的那类表单裁掉。一张都不剩就不裁。
     *
     * @param  array<int, array<string, mixed>>  $columns
     * @param  callable(string): bool|null  $named  客户点名要了的表单（点名的不裁）
     * @return array{columns: array<int, array<string, mixed>>, dropped: list<array{name: string, why: string}>}
     */
    public function trimColumns(array $columns, ?callable $named = null): array
    {
        if ($this->isEmpty()) {
            return ['columns' => $columns, 'dropped' => []];
        }

        $isForm = static fn (array $c): bool => in_array((string) ($c['node_type'] ?? ''), ['form', 'flow_form'], true);
        $drop = [];

        foreach ($columns as $i => $column) {
            if (! $isForm($column)) {
                continue;
            }

            $name = (string) ($column['name'] ?? '');
            $label = $this->excludes($name);

            if ($label !== null && ($named === null || ! $named($name))) {
                $drop[$i] = '追问时没选「'.$label.'」';
            }
        }

        $forms = array_keys(array_filter($columns, $isForm));

        if ($drop === [] || array_diff($forms, array_keys($drop)) === []) {
            return ['columns' => $columns, 'dropped' => []];
        }

        $dropped = [];
        foreach ($drop as $i => $why) {
            $dropped[] = ['name' => (string) ($columns[$i]['name'] ?? ''), 'why' => $why];
        }

        $left = array_values(array_diff_key($columns, $drop));
        // 裁空了的分组一起去掉
        $parents = [];
        foreach ($left as $column) {
            $parents[(string) ($column['parent_key'] ?? '')] = true;
        }
        $hadChildren = [];
        foreach ($columns as $column) {
            $hadChildren[(string) ($column['parent_key'] ?? '')] = true;
        }
        $left = array_values(array_filter($left, static function (array $c) use ($parents, $hadChildren, $isForm): bool {
            $key = (string) ($c['key'] ?? '');

            return $isForm($c) || ($c['node_type'] ?? '') !== 'group' || ! isset($hadChildren[$key]) || isset($parents[$key]);
        }));

        return ['columns' => $left, 'dropped' => $dropped];
    }

    /** 给规划目录的提示词：客户没选的，目录里不要建 */
    public function promptText(): string
    {
        if ($this->isEmpty()) {
            return '';
        }

        return '客户没选（目录里不要建这几类表，蓝本里有也不要）：'.implode('、', array_values(array_unique(array_column($this->terms, 'term'))));
    }

    /** 选项文字 → 业务词；程度、频次类的、太长的返回 null */
    public static function term(string $label): ?string
    {
        $t = trim($label);
        $t = (string) preg_replace('/[（(][^）)]*[）)]/u', '', $t);
        $t = (string) preg_replace('/^(是|否|有|对)[，,、\s]*/u', '', $t);
        $t = (string) preg_replace('/^(且|但|并且|而且|也)[，,、\s]*/u', '', $t);
        $t = (string) preg_replace('/^(构成|属于|涉及|存在|使用|需要|要做|要|有)/u', '', $t);
        $t = \App\Support\Text::trim($t, " \t，,、。/");

        if ($t === '' || preg_match(self::GENERIC, $t) === 1 || preg_match('/^(未|不|没|无|非)/u', $t) === 1) {
            return null;
        }

        $len = mb_strlen($t);

        // 「电离/非电离辐射」这类合写的取后半截的核心词
        if (str_contains($t, '/')) {
            $t = (string) preg_replace('/^.*\/(非)?/u', '', $t);
            $len = mb_strlen($t);
        }

        return $len >= 2 && $len <= 8 ? $t : null;
    }

    /** 选了的选项里正面说到了这个词（「未构成重大危险源」是反面，不算） */
    private static function affirmedIn(string $term, array $chosenLabels): bool
    {
        foreach ($chosenLabels as $label) {
            $at = mb_strpos($label, $term);

            if ($at === false) {
                continue;
            }

            $before = mb_substr($label, max(0, $at - 4), min(4, $at));

            if (preg_match('/(未|不|没|无|非)/u', $before) !== 1) {
                return true;
            }
        }

        return false;
    }
}
