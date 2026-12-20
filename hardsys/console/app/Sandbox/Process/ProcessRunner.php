<?php

namespace App\Sandbox\Process;

/** 跑一个本机进程。抽出来是为了单测时换成假实现。 */
interface ProcessRunner
{
    /**
     * @param  list<string>  $argv
     * @param  array<string, string>  $env
     */
    public function run(array $argv, ?string $stdin = null, int $timeoutSeconds = 120, array $env = []): ProcessResult;
}
