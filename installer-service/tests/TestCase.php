<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['installer.package_dir' => sys_get_temp_dir().'/jdy2-installer-test-'.getmypid()]);
    }

    /** 内部口令头（phpunit.xml 里的假值） */
    protected function token(): array
    {
        return ['X-Installer-Internal-Token' => 'test-installer-token', 'X-Service-Name' => 'partner-service'];
    }
}
