<?php

namespace Tests\Support\CubeSim;

/** 搭建接口拒绝了 */
final class SimRefused extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status, string $message)
    {
        parent::__construct("{$errorCode} {$status} {$message}");
    }
}
