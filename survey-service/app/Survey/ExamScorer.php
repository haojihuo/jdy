<?php

namespace App\Survey;

/**
 * 考试判分：只对「开启考试模式 + 分值 > 0 + 设了标准答案」的题计分。
 *   - 单选 / 下拉 / 判断 / 数字：完全一致得满分
 *   - 多选：全对满分；开了 partial 时「少选且没选错」得一半
 *   - 单行文本：命中任一可接受答案（忽略大小写、首尾和连续空白）
 *   - 多项填空：开了 partial 按空均分，否则全对才得分
 * 总分 = 全部计分题满分之和（被跳过 / 未作答的题按 0 分）。
 */
final class ExamScorer
{
    /** @param  array<string, mixed>  $schema */
    public static function enabled(array $schema): bool
    {
        return (bool) ($schema['exam']['enabled'] ?? false);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<array<string, mixed>>
     */
    public static function scoredQuestions(array $schema): array
    {
        if (! self::enabled($schema)) {
            return [];
        }

        return array_values(array_filter($schema['questions'] ?? [], fn ($q) => in_array($q['type'], QuestionType::SCORABLE, true)
            && (float) ($q['exam']['score'] ?? 0) > 0
            && ($q['exam']['answer'] ?? null) !== null));
    }

    /** @param  array<string, mixed>  $schema */
    public static function totalScore(array $schema): float
    {
        return round(array_sum(array_map(fn ($q) => (float) $q['exam']['score'], self::scoredQuestions($schema))), 1);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $answers  已校验的答案
     * @return array{score: float, total: float, passed: bool, items: array<string, array{score: float, max: float, status: string}>}|null
     */
    public static function score(array $schema, array $answers): ?array
    {
        $questions = self::scoredQuestions($schema);
        if ($questions === []) {
            return null;
        }
        $items = [];
        $sum = 0.0;
        $total = 0.0;
        foreach ($questions as $q) {
            $max = (float) $q['exam']['score'];
            $total += $max;
            $has = array_key_exists($q['id'], $answers);
            $ratio = $has ? self::ratio($q, $answers[$q['id']]) : 0.0;
            $got = round($max * $ratio, 1);
            $sum += $got;
            $items[$q['id']] = [
                'score' => $got,
                'max' => $max,
                'status' => ! $has ? 'blank' : ($ratio >= 1 ? 'right' : ($ratio > 0 ? 'partial' : 'wrong')),
            ];
        }
        $sum = round($sum, 1);

        return [
            'score' => $sum,
            'total' => round($total, 1),
            'passed' => $sum >= (float) ($schema['exam']['passScore'] ?? 0),
            'items' => $items,
        ];
    }

    /**
     * 返回给答题人的成绩单；按 reveal 决定给多少：none → null，score → 只给分数，answers → 再附逐题对错 / 标准答案 / 解析。
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $answers
     * @param  array<string, array<string, string>>  $others
     * @param  array<string, mixed>|null  $result  score() 的结果
     * @param  bool  $allowAnswers  false 时把 answers 降级为 score（审计 Z-054：不能可靠限 1 次作答的考试不回标准答案）
     * @return array<string, mixed>|null
     */
    public static function reveal(array $schema, array $answers, array $others, ?array $result, bool $allowAnswers = true): ?array
    {
        $mode = (string) ($schema['exam']['reveal'] ?? 'score');
        if ($result === null || $mode === 'none') {
            return null;
        }
        if ($mode === 'answers' && ! $allowAnswers) {
            $mode = 'score';
        }
        $out = [
            'score' => $result['score'],
            'total' => $result['total'],
            'pass_score' => (float) ($schema['exam']['passScore'] ?? 0),
            'passed' => $result['passed'],
            'reveal' => $mode,
            'counts' => array_count_values(array_map(fn ($i) => $i['status'], $result['items'])) + ['right' => 0, 'partial' => 0, 'wrong' => 0, 'blank' => 0],
        ];
        if ($mode === 'answers') {
            $numbers = [];
            $n = 0;
            foreach ($schema['questions'] ?? [] as $q) {
                if (QuestionType::isAnswerable($q['type'])) {
                    $numbers[$q['id']] = ++$n;
                }
            }
            $list = [];
            foreach (self::scoredQuestions($schema) as $q) {
                $item = $result['items'][$q['id']];
                $list[] = [
                    'id' => $q['id'],
                    'number' => $numbers[$q['id']] ?? null,
                    'title' => $q['title'],
                    'status' => $item['status'],
                    'score' => $item['score'],
                    'max' => $item['max'],
                    'your' => AnswerFormatter::toText($q, $answers[$q['id']] ?? null, $others[$q['id']] ?? []),
                    'correct' => self::answerText($q),
                    'explanation' => (string) ($q['exam']['explanation'] ?? ''),
                ];
            }
            $out['items'] = $list;
        }
        if (! $allowAnswers) {
            // 复核 R2-14：不能可靠限一次作答的考试，连「对几题错几题」也不回——可以反复交卷，
            // 每次改一题看这几个数怎么变，就能把答案逐题试出来。只留总分和是否及格
            unset($out['counts']);
        }

        return $out;
    }

    /** @param  array<string, mixed>  $q */
    public static function answerText(array $q): string
    {
        $a = $q['exam']['answer'] ?? null;
        if ($a === null) {
            return '';
        }

        return match ($q['type']) {
            QuestionType::TEXT => implode(' / ', (array) $a),
            QuestionType::BLANK => implode('；', array_map(
                fn ($r) => $r['label'].'：'.implode(' / ', (array) ($a[$r['id']] ?? ['—'])),
                $q['rows'] ?? []
            )),
            QuestionType::NUMBER => (fn (float $n) => ($n == (int) $n ? (string) (int) $n : (string) $n).(string) ($q['props']['unit'] ?? ''))((float) $a),
            default => AnswerFormatter::toText($q, $a),
        };
    }

    /** 得分比例 0 ~ 1 @param  array<string, mixed>  $q */
    private static function ratio(array $q, mixed $v): float
    {
        $a = $q['exam']['answer'];
        $partial = (bool) ($q['exam']['partial'] ?? false);
        switch ($q['type']) {
            case QuestionType::RADIO:
            case QuestionType::SELECT:
            case QuestionType::JUDGE:
                return is_string($v) && $v === $a ? 1.0 : 0.0;
            case QuestionType::CHECKBOX:
                $given = array_values(array_unique((array) $v));
                $correct = (array) $a;
                $wrong = array_diff($given, $correct);
                if ($wrong !== [] || $given === []) {
                    return 0.0;
                }
                if (count($given) === count($correct)) {
                    return 1.0;
                }

                return $partial ? 0.5 : 0.0;
            case QuestionType::NUMBER:
                return is_numeric($v) && abs((float) $v - (float) $a) < 1e-9 ? 1.0 : 0.0;
            case QuestionType::TEXT:
                return self::matches((string) $v, (array) $a) ? 1.0 : 0.0;
            case QuestionType::BLANK:
                $keys = array_keys((array) $a);
                if ($keys === []) {
                    return 0.0;
                }
                $hit = 0;
                foreach ($keys as $rid) {
                    if (is_array($v) && isset($v[$rid]) && self::matches((string) $v[$rid], (array) $a[$rid])) {
                        $hit++;
                    }
                }
                if ($hit === count($keys)) {
                    return 1.0;
                }

                return $partial ? $hit / count($keys) : 0.0;
        }

        return 0.0;
    }

    /** @param  list<string>  $accepted */
    private static function matches(string $given, array $accepted): bool
    {
        $norm = fn (string $s) => mb_strtolower(preg_replace('/\s+/u', ' ', trim($s)) ?? '');
        $g = $norm($given);
        foreach ($accepted as $acc) {
            if ($g !== '' && $g === $norm((string) $acc)) {
                return true;
            }
        }

        return false;
    }
}
