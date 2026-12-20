<?php

namespace App\Docgen;

use RuntimeException;

/**
 * jdy2 overlay 新增文件：单据生成的内部写入口拒绝了这次写入。
 * reason 给调用方（docgen-service）分情况用，message 是给人看的一句话。
 */
class DocgenWriteRejected extends RuntimeException
{
    public const NOT_FOUND = 'not_found';     // 记录不在这个栏目里，或者已经删了

    public const DEFINITION = 'definition';   // 表单定义不是这个栏目的，或者读不到

    public const FIELD = 'field';             // 字段不能由程序回写（不存在、不是主表字段、不是只读、类型不在名单里）

    public const VALUE = 'value';             // 值和字段对不上

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
