<?php

namespace Tests\Feature;

use Jdy2\InternalGuard\Testing\GuardContract;
use Tests\TestCase;

// 测试类在应用启动前就要用到共用包里的 trait
require_once dirname(__DIR__, 5).'/packages/jdy-internal-guard/load.php';

/** S19 M2：除白名单外，每条路由都要网关或内部服务的口令。用例在共用包 packages/jdy-internal-guard/src/Testing/GuardContract.php */
class Jdy2InternalGuardTest extends TestCase
{
    use GuardContract;

    protected function guardedService(): string
    {
        return 'datafactory-service';
    }
}
