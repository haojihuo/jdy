<?php

namespace App\Market\Tasks;

/** 会占企业用量的任务：建任务时、任务开始时各查一次；放不下抛 INSTALL_PRECHECK_FAILED */
interface ChecksUsage
{
    /** @param  array<string, mixed>  $payload  validate() 之后的 */
    public function checkUsage(array $payload): void;
}
