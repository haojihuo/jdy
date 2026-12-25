<?php

namespace App\FormulaAssist;

use RuntimeException;

/**
 * 说得不够清楚：要反问，不猜。
 *
 * options：给用户点的答案。text = 改写好的整句话；submit=false 表示只填进输入框，让用户自己改了再说。
 * missing：表单里没有、但这句话要用到的字段。只是建议，用户点了「加上」前端才加。
 */
class Clarify extends RuntimeException
{
    /**
     * @param  list<array{label: string, text: string, submit?: bool}>  $options
     * @param  list<array{label: string, type: string}>  $missing
     */
    public function __construct(string $question, public readonly array $options = [], public readonly array $missing = [])
    {
        parent::__construct($question);
    }
}
