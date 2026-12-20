<?php

namespace App\Modules\Core\Contracts;

final class NullApplicationGate implements ApplicationGate
{
    public function check(int $subjectId, string $roleTypeCode, string $planCode, array $context): void {}
}
