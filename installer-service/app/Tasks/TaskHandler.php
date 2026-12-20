<?php

namespace App\Tasks;

interface TaskHandler
{
    /** 校验 payload（建任务时同步执行），返回规范化后的 payload；不合法抛 InstallerException */
    public function validate(array $payload): array;

    /** 执行；返回 [status, result]。status ∈ SUCCEEDED / FAILED / COMPENSATED / COMPENSATE_INCOMPLETE */
    public function handle(TaskContext $ctx): array;

    /** worker 中途被杀（RUNNING 超时）时的善后；返回 [status, result] */
    public function recover(TaskContext $ctx): array;
}
