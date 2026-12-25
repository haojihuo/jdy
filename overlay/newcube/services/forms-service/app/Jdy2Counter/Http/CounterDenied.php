<?php

namespace App\Jdy2Counter\Http;

/** jdy2 overlay 新增文件：没有搭建权限，或者套餐里没有（403） */
final class CounterDenied extends \RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'FORBIDDEN')
    {
        parent::__construct($message);
    }
}
