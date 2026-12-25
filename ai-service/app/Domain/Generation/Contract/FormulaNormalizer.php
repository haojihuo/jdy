<?php

namespace App\Domain\Generation\Contract;

/**
 * 把模型写的计算公式翻译成运行时求值器认的那一种。
 *
 * 模型按字段 key 写公式（`[qty] * [price]`），因为 key 是它自己起的、在那一轮
 * 对话里唯一；运行时求值器却只认字段标题（`[数量] * [单价]`），子表的列还要带上
 * 子表名（`[采购明细-金额]`）。这层翻译必须等整张表单的字段都规范化完才能做 ——
 * 公式完全可以引用一个还没轮到的字段。
 *
 * 翻不过去的公式一律整条丢掉并记 note，不写半成品：一条引用不到字段的公式在运行
 * 时只会让那个控件永远空着，用户在界面上看不出任何线索，只会以为是系统坏了。
 */
class FormulaNormalizer
{
    /**
     * 允许模型使用的函数。
     *
     * 求值器实际认 90 多个（含 PINYINHEADCHAR、RADIANS 这种），但给模型的清单越长
     * 它越容易去挑生僻的用。这里只留业务表单真正用得上的，其余一律当未知函数拦下。
     */
    public const ALLOWED_FUNCTIONS = [
        // 聚合（只能作用于子表的列）
        'SUM', 'AVERAGE', 'MAX', 'MIN', 'COUNT', 'PRODUCT',
        // 数学
        'ROUND', 'ABS', 'CEIL', 'FLOOR', 'INT', 'MOD', 'SQRT', 'POWER', 'FIXED',
        // 条件
        'IF', 'IFS', 'AND', 'OR', 'NOT', 'ISEMPTY', 'TRUE', 'FALSE',
        // 文本
        'CONCAT', 'LEFT', 'RIGHT', 'MID', 'LEN', 'TRIM', 'TEXT', 'UPPER', 'LOWER',
        // 日期
        // 复测 F5：表单运行时（vueweb 表单引擎 / 手机端同一份）没有 DATEDIFF —— 天数差用 DAYS([止],[起])，
        // 时间差用 TIMESTAMP（秒）相减；模型写了 DATEDIFF 的由 rewriteDateDiff 换掉
        'TODAY', 'NOW', 'YEAR', 'MONTH', 'DAY', 'DAYS', 'TIMESTAMP', 'DATEDELTA',
        'WORKDAY', 'NETWORKDAYS', 'DATE_FORMAT',
        // E1 / E2（product/54）：按月、按年推算和相差几个月、几年。和 config/formula_assist.php 的写法对着
        'EDATE', 'DATEDIF', 'DATE', 'YEARBEGIN', 'YEAREND', 'TIMECOMPARE',
    ];

    /**
     * 能挂公式的字段类型。
     *
     * 与前端 default-value-formula-runtime.ts 的 FORMULA_FIELD_TYPES 一致 ——
     * 那边收集公式字段时按这个集合过滤，不在集合里的写了也不会被执行。
     */
    private const FORMULA_CAPABLE_TYPES = [
        'input_text', 'textarea', 'number', 'radio', 'checkbox',
        'select', 'multi_select', 'date_time',
    ];

    /** 聚合函数：参数只能是子表的列，且括号里不能再套括号 */
    private const AGGREGATE_FUNCTIONS = ['SUM', 'AVERAGE', 'MAX', 'MIN', 'COUNT', 'PRODUCT'];

    /** @var array<int, array{level: string, code: string, message: string}> */
    private array $notes = [];

    /**
     * 字段 id => 这个字段在公式里该被写成什么。
     *
     * @var array<string, string>
     */
    private array $refNameById = [];

    /**
     * 模型写的 key / 生成的 code / 字段标题 => 字段 id。
     *
     * 三种写法都接：模型多数时候用自己起的 key，但偶尔会改用标题。
     *
     * @var array<string, string>
     */
    private array $idByToken = [];

    /**
     * 指向多个字段、因而无法判断指谁的 token。
     *
     * @var array<string, true>
     */
    private array $ambiguousTokens = [];

    /** @var array<string, array<string, mixed>> 字段 id => 字段元信息 */
    private array $metaById = [];

    /** @var array<string, array<string, string>> 字段 id => [模型给的选项 key => 标题]（W3，见 ChoiceLiterals） */
    private array $optionAliases = [];

    /**
     * 给字段写上计算公式。
     *
     * @param  array<int, array>  $fields  扁平字段，就地改写
     * @param  array<string, string>  $formulas  字段 id => 模型写的原始公式
     * @param  array<string, string>  $rawKeys  字段 id => 模型给的原始 key
     * @return array<int, array{level: string, code: string, message: string}>
     */
    public function apply(array &$fields, array $formulas, array $rawKeys = [], array $optionAliases = []): array
    {
        $this->notes = [];
        $this->optionAliases = $optionAliases;

        if ($formulas === []) {
            return [];
        }

        $this->buildIndex($fields, $rawKeys);

        // 先全部翻译，再统一落盘：环检测要看到所有公式的依赖才能判断
        $translated = [];

        foreach ($formulas as $fieldId => $raw) {
            $result = $this->translate($fieldId, (string) $raw);

            if ($result !== null) {
                $translated[$fieldId] = $result;
            }
        }

        $translated = $this->dropCycles($translated);

        foreach ($fields as &$field) {
            $id = (string) ($field['id'] ?? '');

            if (! isset($translated[$id])) {
                continue;
            }

            $field['specialSettings']['defaultMode'] = 'formula';
            $field['specialSettings']['defaultFormulaText'] = $translated[$id]['text'];
            // 算出来的值不该让人改：改了下一次依赖变动又会被算回去，
            // 用户会以为自己的输入被系统吃掉了
            $field['readonly'] = true;
        }

        unset($field);

        return $this->notes;
    }

    /**
     * 建立「公式里的写法」与字段的对应关系。
     *
     * @param  array<int, array>  $fields
     * @param  array<string, string>  $rawKeys
     */
    private function buildIndex(array $fields, array $rawKeys): void
    {
        $this->refNameById = [];
        $this->idByToken = [];
        $this->ambiguousTokens = [];
        $this->metaById = [];

        $labelById = [];

        foreach ($fields as $field) {
            $labelById[(string) ($field['id'] ?? '')] = (string) ($field['label'] ?? '');
        }

        $refNameCount = [];

        foreach ($fields as $field) {
            $id = (string) ($field['id'] ?? '');

            if ($id === '') {
                continue;
            }

            $parentId = $field['parentId'] ?? null;
            $parentId = is_string($parentId) && $parentId !== '' ? $parentId : null;
            $label = (string) ($field['label'] ?? '');

            // 子表的列在公式里要写成「子表名-列名」，否则主表同名字段会先被匹配走
            $refName = $parentId !== null && ($labelById[$parentId] ?? '') !== ''
                ? $labelById[$parentId].'-'.$label
                : $label;

            $this->refNameById[$id] = $refName;
            $refNameCount[$refName] = ($refNameCount[$refName] ?? 0) + 1;

            $this->metaById[$id] = [
                'label' => $label,
                'type' => (string) ($field['type'] ?? ''),
                'parentId' => $parentId,
                'refName' => $refName,
                'options' => (array) ($field['specialSettings']['options'] ?? []),
            ];

            foreach ([$rawKeys[$id] ?? '', (string) ($field['code'] ?? ''), $label] as $token) {
                $token = trim((string) $token);

                if ($token === '') {
                    continue;
                }

                if (isset($this->idByToken[$token]) && $this->idByToken[$token] !== $id) {
                    $this->ambiguousTokens[$token] = true;
                } else {
                    $this->idByToken[$token] = $id;
                }
            }
        }

        // 两个字段翻译出同一个引用名时，运行时取到的是先登记的那个。
        // 与其让它悄悄算错，不如把这些字段的公式整条作废
        foreach ($this->metaById as $id => $meta) {
            if (($refNameCount[$meta['refName']] ?? 0) > 1) {
                $this->ambiguousTokens['#ref#'.$meta['refName']] = true;
            }
        }
    }

    /**
     * 翻译一条公式。
     *
     * @return array{text: string, deps: array<int, string>}|null null 表示这条公式不可用
     */
    private function translate(string $fieldId, string $raw): ?array
    {
        $formula = trim($raw);
        $meta = $this->metaById[$fieldId] ?? null;

        if ($formula === '' || $meta === null) {
            return null;
        }

        $label = $meta['label'];

        if (! in_array($meta['type'], self::FORMULA_CAPABLE_TYPES, true)) {
            $this->note('warning', 'field.formula.unsupported_type',
                "字段「{$label}」是 {$meta['type']} 类型，挂不了计算公式，已忽略这条公式。");

            return null;
        }

        $rewritten = self::rewriteDateDiff($formula);
        if ($rewritten !== $formula) {
            $this->note('info', 'field.formula.datediff_rewritten', "字段「{$label}」的公式用了表单里算不了的 DATEDIFF，已换成按时间戳相减的写法。");
            $formula = $rewritten;
        }

        // 复测 F6 · 一般问题：表单公式只在填单、保存时算一次，存下来不再变。拿「现在 / 今天」去减的（已留样多久、还剩几天、超期几天）
        // 存的是填单那一刻的值（≈0），永远不会随时间变 —— 这种数不能放在表单里，要放到报表 / 到期预警里实时算。
        // 只写 NOW() / TODAY() 本身（记下填单时间）不算
        if (self::usesLiveNow($formula)) {
            $this->note('warning', 'field.formula.frozen_now',
                "字段「{$label}」的公式拿「现在 / 今天」来算（{$formula}），表单里的公式只在填单、保存时算一次，存下来就不会再变（已过多久、还剩几天会一直停在填单那一刻），已去掉这条公式。要看实时的已过多久、快到期、超期，用到期预警报表或看板来做");

            return null;
        }

        if (! $this->checkFunctions($formula, $label)) {
            return null;
        }

        if (! $this->checkAggregates($formula, $label)) {
            return null;
        }

        // W3：和单选 / 下拉比较的字面值换成平台存的值（模型常照自己起的英文 key 写，存的却是标题）
        $choice = ChoiceLiterals::fix($formula, fn (string $token): ?array => $this->fieldForToken($token), $this->optionAliases);

        if ($choice['formula'] === null) {
            $bad = $choice['unknown'][0];
            $this->note('warning', 'field.formula.unknown_option',
                "字段「{$label}」的公式拿「{$bad['field']}」和「{$bad['value']}」比，但「{$bad['field']}」没有这个选项，这条公式永远不成立，已忽略。");

            return null;
        }

        foreach ($choice['fixed'] as $f) {
            $this->note('info', 'field.formula.option_literal_fixed',
                "字段「{$label}」的公式里「{$f['field']}」的「{$f['from']}」换成了它存的值「{$f['to']}」。");
        }

        $formula = $choice['formula'];

        // 复测 F10：单选 / 下拉自己的公式，算出来的值必须是它的选项之一（「是否需返工」选项是「是 / 否」，公式却返回 "yes" / "no"）
        $own = ChoiceLiterals::fixResults($formula, ['id' => $fieldId, 'label' => $label, 'type' => $meta['type'], 'specialSettings' => ['options' => $meta['options'] ?? []]], $this->optionAliases[$fieldId] ?? []);
        if ($own['formula'] === null) {
            $bad = $own['unknown'][0];
            $this->note('warning', 'field.formula.result_not_option',
                "字段「{$label}」的公式会算出「{$bad['value']}」，但「{$label}」的选项里没有这个值，算出来也存不进去，已忽略这条公式。");

            return null;
        }
        foreach ($own['fixed'] as $f) {
            $this->note('info', 'field.formula.result_literal_fixed',
                "字段「{$label}」的公式算出来的「{$f['from']}」换成了它的选项「{$f['to']}」。");
        }
        $formula = $own['formula'];
        $refs = $this->extractRefs($formula);

        if ($refs === []) {
            $this->note('warning', 'field.formula.no_reference',
                "字段「{$label}」的公式没有引用任何字段，已忽略。");

            return null;
        }

        $deps = [];
        $replacements = [];

        foreach ($refs as $token) {
            $depId = $this->resolveRef($token, $fieldId, $label);

            if ($depId === null) {
                return null;
            }

            if (! $this->checkScope($fieldId, $depId, $formula, $token, $label)) {
                return null;
            }

            $deps[] = $depId;
            $replacements['['.$token.']'] = '['.$this->refNameById[$depId].']';
        }

        return [
            // IF(x,ROUND(a,0)+1,0) 这种，引擎会把 +1 丢掉：补上括号
            'text' => \App\FormulaAssist\Ast::engineSafe(strtr($formula, $replacements)),
            'deps' => array_values(array_unique($deps)),
        ];
    }

    /** 公式里出现的每一个 `[xxx]` */
    private function extractRefs(string $formula): array
    {
        preg_match_all('/\[([^\]\r\n]+)\]/u', $formula, $matches);

        $refs = [];

        foreach ($matches[1] ?? [] as $token) {
            $token = trim((string) $token);

            if ($token !== '' && ! in_array($token, $refs, true)) {
                $refs[] = $token;
            }
        }

        return $refs;
    }

    /** 公式里的写法 → 字段（给 ChoiceLiterals 用；认不出、有歧义返回 null） */
    private function fieldForToken(string $token): ?array
    {
        $token = trim($token);
        $id = isset($this->ambiguousTokens[$token]) ? null : ($this->idByToken[$token] ?? null);

        if ($id === null) {
            foreach ($this->metaById as $mid => $meta) {
                if ($meta['refName'] === $token) {
                    $id = $mid;
                    break;
                }
            }
        }

        $meta = $id !== null ? ($this->metaById[$id] ?? null) : null;

        return $meta === null ? null : ['id' => $id, 'label' => $meta['label'], 'type' => $meta['type'], 'specialSettings' => ['options' => $meta['options']]];
    }

    /** 把一个引用解析到具体字段 */
    private function resolveRef(string $token, string $selfId, string $label): ?string
    {
        if (isset($this->ambiguousTokens[$token])) {
            $this->note('warning', 'field.formula.ambiguous_reference',
                "字段「{$label}」的公式引用了「{$token}」，但表单里有多个字段都叫这个名字，分不清指谁，已忽略这条公式。");

            return null;
        }

        $depId = $this->idByToken[$token] ?? null;

        if ($depId === null) {
            $this->note('warning', 'field.formula.unknown_reference',
                "字段「{$label}」的公式引用了不存在的字段「{$token}」，已忽略这条公式。");

            return null;
        }

        if ($depId === $selfId) {
            $this->note('warning', 'field.formula.self_reference',
                "字段「{$label}」的公式引用了它自己，已忽略这条公式。");

            return null;
        }

        $refName = $this->refNameById[$depId] ?? '';

        if (isset($this->ambiguousTokens['#ref#'.$refName])) {
            $this->note('warning', 'field.formula.ambiguous_reference',
                "字段「{$label}」的公式引用的「{$token}」在表单里重名，运行时分不清指谁，已忽略这条公式。");

            return null;
        }

        return $depId;
    }

    /**
     * 引用范围检查。
     *
     * 主表字段要取子表的数据，只能通过聚合函数（一个子表有很多行，不聚合没法变成
     * 一个值）；子表的列则只能引用同一张子表的列和主表字段，跨子表没有逐行对应关系。
     */
    private function checkScope(string $selfId, string $depId, string $formula, string $token, string $label): bool
    {
        $selfParent = $this->metaById[$selfId]['parentId'] ?? null;
        $depParent = $this->metaById[$depId]['parentId'] ?? null;
        $depLabel = $this->metaById[$depId]['label'] ?? $token;

        if ($depParent === null) {
            return true;
        }

        if ($selfParent === null) {
            if ($this->isInsideAggregate($formula, $token)) {
                return true;
            }

            $this->note('warning', 'field.formula.subform_needs_aggregate',
                "字段「{$label}」直接引用了子表的列「{$depLabel}」。子表有很多行，必须用 SUM 这类聚合函数才取得到值，已忽略这条公式。");

            return false;
        }

        if ($selfParent !== $depParent) {
            $this->note('warning', 'field.formula.cross_subform',
                "字段「{$label}」引用了另一张子表的列「{$depLabel}」，两张子表的行对不上，已忽略这条公式。");

            return false;
        }

        return true;
    }

    /** 这个引用是不是被包在聚合函数的括号里 */
    private function isInsideAggregate(string $formula, string $token): bool
    {
        $names = implode('|', self::AGGREGATE_FUNCTIONS);
        preg_match_all('/\b('.$names.')\s*\(([^()]*)\)/iu', $formula, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            if (str_contains($match[2], '['.$token.']')) {
                return true;
            }
        }

        return false;
    }

    /**
     * 复测 F5：DATEDIFF(A, B) → ((TIMESTAMP(A)-TIMESTAMP(B))/86400)，按天、带小数（乘 24 就是小时），和 A - B 的方向一致。
     * 表单运行时认 TIMESTAMP（秒）、不认 DATEDIFF（整段算不出来）。参数按最外层逗号拆，参数里套括号也行。
     */
    public static function rewriteDateDiff(string $formula): string
    {
        $guard = 0;

        while ($guard++ < 20 && preg_match('/\bDATEDIFF\s*\(/i', $formula, $m, PREG_OFFSET_CAPTURE) === 1) {
            $open = $m[0][1] + strlen($m[0][0]) - 1;
            $depth = 0;
            $comma = null;
            $close = null;
            for ($i = $open; $i < strlen($formula); $i++) {
                $ch = $formula[$i];
                if ($ch === '[') {
                    $end = strpos($formula, ']', $i);
                    $i = $end === false ? strlen($formula) : $end;

                    continue;
                }
                if ($ch === '(') {
                    $depth++;
                } elseif ($ch === ')') {
                    $depth--;
                    if ($depth === 0) {
                        $close = $i;

                        break;
                    }
                } elseif ($ch === ',' && $depth === 1 && $comma === null) {
                    $comma = $i;
                }
            }
            if ($close === null || $comma === null) {
                return $formula;   // 拆不开：留着，交给 checkFunctions 当不支持的函数拦下
            }
            $a = trim(substr($formula, $open + 1, $comma - $open - 1));
            $b = trim(substr($formula, $comma + 1, $close - $comma - 1));
            // 和今天比（剩几天、超期几天）按日历天数：DAYS；两个时间点之间（停机时长）按时间戳，带小数
            $today = '/^(?:TODAY|NOW)\(\s*\)$/i';
            $swap = preg_match($today, $a) === 1 || preg_match($today, $b) === 1 ? 'DAYS('.$a.','.$b.')' : '((TIMESTAMP('.$a.')-TIMESTAMP('.$b.'))/86400)';
            $formula = substr($formula, 0, $m[0][1]).$swap.substr($formula, $close + 1);
        }

        return $formula;
    }

    /**
     * 公式里拿 NOW() / TODAY() 参与计算（整条公式就是 NOW() / TODAY() 本身、只记下填单时间的不算）。
     * 复测 F7：TODAY() 的「是否超期」「剩余天数」「逾期天数」同样只在保存时算一次、之后不再变，和 NOW() 一样拦下；
     * 行业包（项目管理 逾期天数）已改成只算完成时逾期天数，没完成的交给逾期预警报表。
     */
    public static function usesLiveNow(string $formula): bool
    {
        $f = trim($formula);
        if (preg_match('/\b(?:NOW|TODAY)\s*\(\s*\)/i', $f) !== 1) {
            return false;
        }

        return preg_match('/^=?\s*(?:NOW|TODAY)\s*\(\s*\)$/i', $f) !== 1;
    }

    /** 用到的函数都得在白名单里 */
    private function checkFunctions(string $formula, string $label): bool
    {
        // 先把字段引用抠掉，否则「[本月用量]」这种中文标题里的字会被当成函数名
        $stripped = preg_replace('/\[[^\]\r\n]*\]/u', ' ', $formula) ?? $formula;
        preg_match_all('/([A-Za-z_][A-Za-z0-9_]*)\s*\(/u', $stripped, $matches);

        foreach ($matches[1] ?? [] as $name) {
            if (! in_array(strtoupper($name), self::ALLOWED_FUNCTIONS, true)) {
                $this->note('warning', 'field.formula.unknown_function',
                    "字段「{$label}」的公式用了不支持的函数 {$name}()，已忽略这条公式。");

                return false;
            }
        }

        return true;
    }

    /**
     * 聚合函数的括号里不能再出现括号。
     *
     * 运行时按 `SUM\(([^()]*)\)` 去找聚合调用并把子表列展开成多个参数，一旦括号
     * 里还有括号，这个正则就匹配到错误的位置，算出来的数是错的 —— 比报错更糟。
     */
    private function checkAggregates(string $formula, string $label): bool
    {
        $names = implode('|', self::AGGREGATE_FUNCTIONS);

        if (preg_match('/\b('.$names.')\s*\(/iu', $formula) !== 1) {
            return true;
        }

        $offset = 0;

        while (preg_match('/\b('.$names.')\s*\(/iu', $formula, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $open = $m[0][1] + strlen($m[0][0]) - 1;
            $close = strpos($formula, ')', $open);
            $inner = $close === false ? substr($formula, $open + 1) : substr($formula, $open + 1, $close - $open - 1);

            if (str_contains($inner, '(')) {
                $this->note('warning', 'field.formula.nested_aggregate',
                    "字段「{$label}」的公式在 {$m[1][0]}() 里又套了括号，运行时会算错，已忽略这条公式。");

                return false;
            }

            $offset = $m[0][1] + strlen($m[0][0]);
        }

        return true;
    }

    /**
     * 去掉互相引用成环的公式。
     *
     * A 算 B、B 又算 A，运行时每轮重算都会把两个值推来推去，停不下来。
     *
     * @param  array<string, array{text: string, deps: array<int, string>}>  $translated
     * @return array<string, array{text: string, deps: array<int, string>}>
     */
    private function dropCycles(array $translated): array
    {
        $state = [];
        $onCycle = [];

        $visit = function (string $id) use (&$visit, &$state, &$onCycle, $translated): bool {
            if (($state[$id] ?? '') === 'done') {
                return false;
            }

            if (($state[$id] ?? '') === 'visiting') {
                return true;
            }

            $state[$id] = 'visiting';

            foreach ($translated[$id]['deps'] ?? [] as $dep) {
                if (isset($translated[$dep]) && $visit($dep)) {
                    $onCycle[$id] = true;
                    $onCycle[$dep] = true;
                }
            }

            $state[$id] = 'done';

            return false;
        };

        foreach (array_keys($translated) as $id) {
            $visit($id);
        }

        foreach (array_keys($onCycle) as $id) {
            $label = $this->metaById[$id]['label'] ?? $id;
            $this->note('warning', 'field.formula.circular',
                "字段「{$label}」的公式和别的字段互相引用成了死循环，已忽略这条公式。");
            unset($translated[$id]);
        }

        return $translated;
    }

    private function note(string $level, string $code, string $message): void
    {
        $this->notes[] = ['level' => $level, 'code' => $code, 'message' => $message];
    }
}
