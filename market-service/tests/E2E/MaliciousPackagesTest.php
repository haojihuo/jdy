<?php

namespace Tests\E2E;

use Symfony\Component\Process\Process;

/**
 * 恶意包样本集（fixtures/malicious/samples.php）：路径穿越、绝对路径、压缩炸弹、超大 JSON、文件 / 对象数超限、可执行文件、
 * 签名被篡改、未知公钥、未签名、对象内容被改、夹带未登记文件、脚本注入、javascript: 链接、事件属性、未声明外部域名、AI 提示词注入、AI 联网步骤。
 * 校验口与 installer package_verify 相同（kit Jdpkg::read + ContentScanner）；纯 kit 层，不依赖整套服务，只要 installer 的 vendor。
 * 期望：每个样本按预期原因被拒，干净对照包通过。
 */
final class MaliciousPackagesTest extends E2ETestCase
{
    public function test_every_malicious_sample_is_rejected(): void
    {
        $p = new Process(['php', '-d', 'memory_limit=1G', __DIR__.'/fixtures/malicious/samples.php', self::env('E2E_INSTALLER_DIR')], null, null, null, 300);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $res = json_decode(trim($p->getOutput()), true);
        $this->assertIsArray($res, $p->getOutput());
        $this->assertGreaterThanOrEqual(17, count($res));
        foreach ($res as $name => $r) {
            if ($r['expect'] === 'PASS') {
                $this->assertFalse($r['rejected'], $name.' 是干净对照包，必须通过：'.$r['code']);
            } elseif ($r['expect'] === 'G4') {
                $this->assertStringStartsWith('G4:', $r['code'], $name);
            } else {
                $this->assertSame($r['expect'], $r['code'], $name);
            }
        }
    }
}
