<?php

namespace App\Survey;

/**
 * 显示逻辑 + 跳题的「重放」：给定答案，算出哪些题当前可见。
 * H5 端（h5/src/logic.ts）是同一算法的 TS 版，两边必须保持一致：
 *   - 顺序扫描题目；遇到跳题命中后，直到目标题之前的题全部隐藏（__end 则后面全部隐藏）
 *   - 显示逻辑：来源题必须可见且其答案包含任一指定选项，否则隐藏
 *   - 分页符随同其它题一起参与跳过
 */
final class Visibility
{
    /**
     * @param  list<array<string, mixed>>  $questions
     * @param  array<string, mixed>  $answers
     * @return list<string> 可见题目 id（含分页符）
     */
    public static function visibleIds(array $questions, array $answers): array
    {
        $visible = [];
        $visibleSet = [];
        $skipTo = null;   // 目标题 id；'__end' 表示后面全部隐藏

        foreach ($questions as $q) {
            $id = (string) $q['id'];
            $type = (string) $q['type'];
            if ($skipTo !== null) {
                if ($skipTo === '__end') {
                    continue;
                }
                if ($id === $skipTo) {
                    $skipTo = null;
                } else {
                    continue;
                }
            }
            if ($type === QuestionType::PAGEBREAK) {
                $visible[] = $id;
                $visibleSet[$id] = true;

                continue;
            }
            $show = $q['logic']['show'] ?? null;
            if (is_array($show) && isset($show['qid'])) {
                $src = (string) $show['qid'];
                if (! isset($visibleSet[$src]) || ! self::answerMatches($answers[$src] ?? null, (array) ($show['values'] ?? []))) {
                    continue;
                }
            }
            $visible[] = $id;
            $visibleSet[$id] = true;

            $jumps = $q['logic']['jumps'] ?? [];
            if ($jumps !== [] && array_key_exists($id, $answers)) {
                $ans = $answers[$id];
                if (is_string($ans) && $ans !== '') {
                    foreach ($jumps as $j) {
                        if ((string) $j['optionId'] === $ans) {
                            $skipTo = (string) $j['to'];
                            break;
                        }
                    }
                }
            }
        }

        return $visible;
    }

    /** @param  list<mixed>  $values */
    public static function answerMatches(mixed $answer, array $values): bool
    {
        if ($values === []) {
            return false;
        }
        if (is_string($answer)) {
            return in_array($answer, $values, true);
        }
        if (is_array($answer)) {
            foreach ($answer as $a) {
                if (is_string($a) && in_array($a, $values, true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
