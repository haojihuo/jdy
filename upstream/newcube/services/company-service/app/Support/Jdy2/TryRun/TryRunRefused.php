<?php

namespace App\Support\Jdy2\TryRun;

/** 对不上就拒：code 给程序看，message 给日志看 */
final class TryRunRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }
}
