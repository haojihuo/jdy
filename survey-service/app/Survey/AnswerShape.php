<?php

namespace App\Survey;

/**
 * 存着的答案是不是这种题型的样子。改过题型（多选改单选等）的问卷，旧答案和现在的题对不上，
 * 直接按新题型去读会报错或算错，读之前先用它判断。
 */
final class AnswerShape
{
    public static function fits(string $type, mixed $v): bool
    {
        $strings = fn (array $a): bool => count(array_filter($a, fn ($x) => ! is_scalar($x))) === 0;

        return match ($type) {
            QuestionType::RADIO, QuestionType::SELECT, QuestionType::JUDGE, QuestionType::SCALE,
            QuestionType::TEXT, QuestionType::TEXTAREA, QuestionType::DATE => is_scalar($v),
            QuestionType::NUMBER, QuestionType::RATING, QuestionType::NPS, QuestionType::SLIDER => is_numeric($v),
            QuestionType::CHECKBOX, QuestionType::SORT => is_array($v) && array_is_list($v) && $strings($v),
            QuestionType::MATRIX_RADIO, QuestionType::BLANK, QuestionType::CONTACT => is_array($v) && ! ($v !== [] && array_is_list($v)) && $strings($v),
            QuestionType::MATRIX_CHECKBOX => is_array($v) && ! ($v !== [] && array_is_list($v))
                && count(array_filter($v, fn ($x) => ! is_array($x) || ! $strings($x))) === 0,
            QuestionType::FILE, QuestionType::SIGNATURE => is_array($v) && array_is_list($v)
                && count(array_filter($v, fn ($x) => ! is_array($x) || ! isset($x['file_id']))) === 0,
            default => false,
        };
    }
}
