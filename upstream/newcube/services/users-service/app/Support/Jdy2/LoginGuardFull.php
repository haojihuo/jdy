<?php

namespace App\Support\Jdy2;

/** LoginGuard 内部用：某一项名额满了 */
final class LoginGuardFull extends \RuntimeException
{
    public function __construct(public readonly string $scope, public readonly int $retryAfter)
    {
        parent::__construct('login guard full');
    }
}
