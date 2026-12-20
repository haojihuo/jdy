<?php

namespace App\Jdy2Formula;

/**
 * 服务端给不出和电脑端一定相同的结果（随机数、不规范的日期文字、中文先后比较、算太久）。
 * 抛出后这个字段记为「未核对」，绝不拿一个没把握的值去改写或拒绝别人的提交。
 */
final class CannotCompute extends \RuntimeException
{
    public const RANDOM = 'random';

    public const DATE_TEXT = 'date_text';

    public const TEXT_ORDER = 'text_order';

    /** 公式用到了选择数据、成员、附件一类字段 */
    public const COMPLEX = 'complex_operand';

    public const TOO_HEAVY = 'too_heavy';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
