<?php

namespace Tests\E2E;

use Symfony\Component\Process\Process;

/**
 * AiTool / QrCode / DemoData 适配器回环（kit 层、端口为内存替身）：转调 kit 的市场测试引导跑 kit/AdaptersLoopbackKit.php。
 */
final class KitAdaptersTest extends E2ETestCase
{
    public function test_adapters_loopback_in_kit(): void
    {
        $kit = self::env('E2E_KIT_DIR');
        $p = new Process(['vendor/bin/phpunit', '--bootstrap', 'tests/Market/bootstrap.php', __DIR__.'/kit/AdaptersLoopbackKit.php'], $kit, null, null, 300);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), mb_substr($p->getOutput().$p->getErrorOutput(), -3000));
        $this->assertStringContainsString('OK (1 test', $p->getOutput());
    }
}
