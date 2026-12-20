<?php

namespace App\Domain\Generation\Contract;

/**
 * 公式里和单选 / 下拉 / 多选项比较的字面值，换成平台真正存的那个值（W3 · 会话 42 发现）。
 *
 * 平台怎么存（upstream/vueweb form-designer）：
 *  - `relation-attribute-utils.ts::choiceOptionStoredValue`：选项「实际存进数据的取值：有单独取值用取值，否则用标题」；
 *  - `default-value-formula-runtime.ts::buildDefaultFormulaEvalRow`：公式求值时 [字段名] 取的就是 model 里存的那个值。
 * AI 生成的选项只有 label（FieldNormalizer::normalizeOptions 只留 label + color），所以存的、比的都是标题。
 *
 * 模型写字段时常给选项起英文 key（{key: "recheck", label: "复查"}），公式里就照 key 写：
 * `IF(OR([体检结论] = "recheck", …` —— 存的是「复查」，这条公式永远不成立。这里把它换成标题：
 *  1. 生成时有模型给的 key → 标题对照，直接换；
 *  2. 已生成的蓝图 key 早丢了：按常见英文词 → 中文词对照，在选项标题里找唯一最像的；
 *  3. 都对不上：返回 null，调用方把整条公式丢掉并说明（宁可让人填，也不留一条永远算错的公式）。
 */
final class ChoiceLiterals
{
    public const CHOICE_TYPES = ['radio', 'select', 'checkbox', 'multi_select'];

    /** 常见英文选项 key 的中文说法；前面的更具体 */
    private const WORDS = [
        'pass' => ['合格', '通过'], 'passed' => ['合格', '通过'], 'qualified' => ['合格'], 'ok' => ['合格', '正常'],
        'fail' => ['不合格', '未通过'], 'failed' => ['不合格', '未通过'], 'unqualified' => ['不合格'],
        'done' => ['已完成', '已落实', '已办结', '完成', '落实', '已'], 'completed' => ['已完成', '完成', '已'], 'finished' => ['已完成', '完成', '已'], 'closed' => ['闭环', '关闭', '已'],
        'open' => ['未', '待'], 'pending' => ['待', '未'], 'todo' => ['未开始', '待'], 'not' => ['未', '不'], 'started' => ['开始'],
        'in' => [], 'progress' => ['中', '进行'], 'ongoing' => ['中', '进行'], 'doing' => ['中', '进行'],
        'invalid' => ['失效', '无效'], 'expired' => ['过期', '失效'], 'valid' => ['有效'],
        'approved' => ['通过', '同意'], 'rejected' => ['退回', '驳回', '不通过'], 'returned' => ['退回'],
        'yes' => ['是', '有'], 'no' => ['否', '无'], 'true' => ['是'], 'false' => ['否'],
        'red' => ['红'], 'orange' => ['橙'], 'yellow' => ['黄'], 'blue' => ['蓝'], 'green' => ['绿'],
        'major' => ['重大'], 'significant' => ['较大'], 'general' => ['一般'], 'minor' => ['一般', '轻微'], 'low' => ['低'], 'high' => ['高'], 'medium' => ['中'],
        'recheck' => ['复查', '复检'], 'review' => ['复查', '复核', '审核'], 'normal' => ['正常', '未见异常'], 'abnormal' => ['异常'],
        'suspected' => ['疑似'], 'occupational' => ['职业'], 'disease' => ['病'], 'contraindication' => ['禁忌'],
        'other' => ['其他', '其它'], 'none' => ['无', '没有'], 'partial' => ['部分'], 'continue' => ['继续'],
        'male' => ['男'], 'female' => ['女'], 'daily' => ['日常', '每日'], 'special' => ['专项'], 'monthly' => ['月'], 'weekly' => ['周'],
    ];

    /**
     * 把一条公式里「[选项字段] = "字面值"」这类比较换成存的值。
     *
     * @param  callable(string): ?array  $fieldOf  公式里的引用写法 → 字段（拿不到返回 null）
     * @param  array<string, array<string, string>>  $aliases  字段 id => [模型给的 key => 标题]
     * @return array{formula: ?string, fixed: list<array{field: string, from: string, to: string}>, unknown: list<array{field: string, value: string}>}
     */
    public static function fix(string $formula, callable $fieldOf, array $aliases = []): array
    {
        $fixed = [];
        $unknown = [];
        $op = '(?:==|=|<>|!=)';

        $replace = static function (string $ref, string $literal) use ($fieldOf, $aliases, &$fixed, &$unknown): ?string {
            $field = $fieldOf($ref);

            if ($field === null || ! in_array((string) ($field['type'] ?? ''), self::CHOICE_TYPES, true) || $literal === '') {
                return null;
            }

            $stored = self::storedValues($field);

            if ($stored === [] || in_array($literal, $stored, true)) {
                return null;
            }

            $to = self::resolve($literal, $field, $aliases[(string) ($field['id'] ?? '')] ?? []);

            if ($to === null) {
                $unknown[] = ['field' => (string) ($field['label'] ?? $ref), 'value' => $literal];

                return null;
            }

            $fixed[] = ['field' => (string) ($field['label'] ?? $ref), 'from' => $literal, 'to' => $to];

            return $to;
        };

        $out = (string) preg_replace_callback('/(\[([^\]\r\n]+)\])(\s*'.$op.'\s*)"([^"]*)"/u', static function (array $m) use ($replace): string {
            $to = $replace($m[2], $m[4]);

            return $to === null ? $m[0] : $m[1].$m[3].'"'.$to.'"';
        }, $formula);

        $out = (string) preg_replace_callback('/"([^"]*)"(\s*'.$op.'\s*)(\[([^\]\r\n]+)\])/u', static function (array $m) use ($replace): string {
            $to = $replace($m[4], $m[1]);

            return $to === null ? $m[0] : '"'.$to.'"'.$m[2].$m[3];
        }, $out);

        return ['formula' => $unknown === [] ? $out : null, 'fixed' => $fixed, 'unknown' => $unknown];
    }

    /**
     * 复测 F10（会话 76「是否需返工」）：单选 / 下拉自己的公式，算出来的值必须是它的选项之一。
     * 公式里作为结果的字面值（不是拿来比较的那种）：选项里有 → 不动；能认出是哪个选项（yes → 是）→ 换成存的值；认不出 → 整条不可用。
     *
     * @param  array<string, mixed>  $field  这条公式所在的字段（带 specialSettings.options）
     * @param  array<string, string>  $aliases  模型给的 key => 标题
     * @return array{formula: ?string, fixed: list<array{field: string, from: string, to: string}>, unknown: list<array{field: string, value: string}>}
     */
    public static function fixResults(string $formula, array $field, array $aliases = []): array
    {
        if (! in_array((string) ($field['type'] ?? ''), self::CHOICE_TYPES, true) || self::storedValues($field) === []) {
            return ['formula' => $formula, 'fixed' => [], 'unknown' => []];
        }
        $stored = self::storedValues($field);
        $label = (string) ($field['label'] ?? '');
        $fixed = [];
        $unknown = [];
        $op = '(?:==|=|<>|!=|>=|<=|>|<)';

        $out = (string) preg_replace_callback('/(?<cmpL>'.$op.'\s*)?"(?<lit>[^"]*)"(?<cmpR>\s*'.$op.')?/u', static function (array $m) use ($stored, $field, $aliases, $label, &$fixed, &$unknown): string {
            $literal = $m['lit'];
            // 拿来比较的不管（ChoiceLiterals::fix 管）；空串是「不填」
            if (($m['cmpL'] ?? '') !== '' || ($m['cmpR'] ?? '') !== '' || trim($literal) === '' || in_array($literal, $stored, true)) {
                return $m[0];
            }
            $to = self::resolve($literal, $field, $aliases);
            if ($to === null) {
                $unknown[] = ['field' => $label, 'value' => $literal];

                return $m[0];
            }
            $fixed[] = ['field' => $label, 'from' => $literal, 'to' => $to];

            return '"'.$to.'"';
        }, $formula);

        return ['formula' => $unknown === [] ? $out : null, 'fixed' => $fixed, 'unknown' => $unknown];
    }

    /**
     * 已生成的蓝图（模型给的 key 早丢了）：逐张表单把公式里对不上的选项字面值换成存的值。
     * 猜不出的那条不动，只记下来（不替人删公式）。修改、同步前调一次。
     *
     * @param  array<string, mixed>  $forms  蓝图的 forms（formKey => FormDocument）
     * @return array{forms: array<string, mixed>, fixed: list<string>, unknown: list<string>}
     */
    public static function repairForms(array $forms): array
    {
        $fixedLines = [];
        $unknownLines = [];

        foreach ($forms as $formKey => $form) {
            $fields = is_array($form['fieldSchema'] ?? null) ? $form['fieldSchema'] : null;

            if ($fields === null) {
                continue;
            }

            $byId = array_column($fields, null, 'id');
            $fieldOf = static function (string $token) use ($fields, $byId): ?array {
                $token = trim($token);
                $hits = [];

                foreach ($fields as $f) {
                    $parent = $byId[(string) ($f['parentId'] ?? '')] ?? null;
                    $names = $parent === null
                        ? [(string) ($f['label'] ?? ''), (string) ($f['code'] ?? '')]
                        : [(string) $parent['label'].'-'.$f['label'], (string) $parent['label'].'.'.$f['label'], (string) ($f['code'] ?? '')];

                    if (in_array($token, $names, true)) {
                        $hits[] = $f;
                    }
                }

                return count($hits) === 1 ? $hits[0] : null;
            };

            $changed = false;

            foreach ($fields as $i => $field) {
                $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
                $text = (string) ($settings['defaultFormulaText'] ?? '');

                if (($settings['defaultMode'] ?? '') !== 'formula' || $text === '') {
                    continue;
                }

                $out = self::fix($text, $fieldOf);
                // 复测 F10：单选 / 下拉自己的公式算出来的值也要是它的选项
                if ($out['formula'] !== null) {
                    $res = self::fixResults($out['formula'], $field);
                    if ($res['formula'] !== null && $res['fixed'] !== []) {
                        $out = ['formula' => $res['formula'], 'fixed' => [...$out['fixed'], ...$res['fixed']], 'unknown' => $out['unknown']];
                    }
                    foreach ($res['unknown'] as $u) {
                        $unknownLines[] = '「'.($field['label'] ?? '').'」的公式会算出「'.$u['value'].'」，但它的选项里没有这个值';
                    }
                }

                foreach ($out['unknown'] as $u) {
                    $unknownLines[] = '「'.($field['label'] ?? '').'」的公式拿「'.$u['field'].'」和「'.$u['value'].'」比，选项里没有这个值';
                }

                if ($out['formula'] !== null && $out['fixed'] !== [] && $out['formula'] !== $text) {
                    $fields[$i]['specialSettings']['defaultFormulaText'] = $out['formula'];
                    $changed = true;

                    foreach ($out['fixed'] as $f) {
                        $fixedLines[] = '「'.($field['label'] ?? '').'」的公式里「'.$f['field'].'」= "'.$f['from'].'" 改成 "'.$f['to'].'"';
                    }
                }
            }

            if ($changed) {
                $forms[$formKey]['fieldSchema'] = $fields;
            }
        }

        return ['forms' => $forms, 'fixed' => $fixedLines, 'unknown' => $unknownLines];
    }

    /** 选项存进数据的值：有单独取值用取值，否则用标题（同 choiceOptionStoredValue） */
    public static function storedValues(array $field): array
    {
        $out = [];

        foreach ((array) ($field['specialSettings']['options'] ?? []) as $option) {
            if (is_array($option)) {
                $v = trim((string) ($option['value'] ?? '')) ?: trim((string) ($option['label'] ?? ''));
            } else {
                $v = trim((string) $option);
            }

            if ($v !== '') {
                $out[] = $v;
            }
        }

        return $out;
    }

    /** 一个对不上的字面值 → 存的值；猜不出唯一的一个返回 null */
    private static function resolve(string $literal, array $field, array $aliases): ?string
    {
        $options = [];

        foreach ((array) ($field['specialSettings']['options'] ?? []) as $option) {
            $label = is_array($option) ? trim((string) ($option['label'] ?? '')) : trim((string) $option);
            $stored = is_array($option) ? (trim((string) ($option['value'] ?? '')) ?: $label) : $label;

            if ($label !== '') {
                $options[$label] = $stored;
            }
        }

        // 1. 模型当时给的 key → 标题
        if (isset($aliases[$literal]) && isset($options[$aliases[$literal]])) {
            return $options[$aliases[$literal]];
        }

        // 2. 写的是标题（选项有单独取值时存的是取值）
        if (isset($options[$literal])) {
            return $options[$literal];
        }

        $key = strtolower(trim($literal));

        // 3. 英文缩写开头：「lec」→「LEC 作业条件危险性分析」
        if (preg_match('/^[a-z][a-z0-9]{1,9}$/', $key) === 1) {
            $hits = array_filter(array_keys($options), static fn (string $l): bool => preg_match('/^'.preg_quote($key, '/').'(?![a-z])/i', $l) === 1);

            if (count($hits) === 1) {
                return $options[array_values($hits)[0]];
            }
        }

        // 4. 英文词 → 中文词，在标题里找最像的唯一一个
        $parts = array_values(array_filter(preg_split('/[_\-\s]+/', $key) ?: []));

        if ($parts === [] || preg_match('/^[a-z0-9_\-\s]+$/', $key) !== 1) {
            return null;
        }

        $scores = [];

        foreach (array_keys($options) as $label) {
            $score = 0;

            foreach ($parts as $part) {
                foreach (self::WORDS[$part] ?? [] as $rank => $word) {
                    $at = mb_strpos($label, $word);

                    // 「合格」不能认成「不合格退回」
                    if ($at !== false && ! (mb_substr($word, 0, 1) !== '不' && $at > 0 && mb_substr($label, $at - 1, 1) === '不')) {
                        $score += 10 - $rank;
                        break;
                    }
                }
            }

            if ($score > 0) {
                $scores[$label] = $score;
            }
        }

        if ($scores === []) {
            return null;
        }

        arsort($scores);
        $top = array_values($scores);

        if (count($top) > 1 && $top[0] === $top[1]) {
            return null;
        }

        return $options[array_key_first($scores)];
    }
}
