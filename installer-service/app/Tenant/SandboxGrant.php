<?php

namespace App\Tenant;

use App\Support\InstallerException;
use Symfony\Component\Process\Process;

/**
 * 调 I 包的授权助手（root 拥有，sudoers 只放行这一个命令）：
 *   sudo -n /opt/jdy2/bin/jdy2-sandbox-grant grant|revoke <company_id>
 * 约定（I 包交接单）：成功输出 OK、退出码 0；2 = 参数不对；3 = 不是未销毁的沙箱或租户库不存在。
 * 助手自己查企业中心库 jdy2_sandbox_companies 判定沙箱，所以就算 installer 被打穿也只能拿到沙箱库的写权限。
 */
class SandboxGrant
{
    public function grant(int $companyId): void
    {
        $this->run('grant', $companyId);
    }

    public function revoke(int $companyId): void
    {
        $this->run('revoke', $companyId);
    }

    private function run(string $op, int $companyId): void
    {
        $cmd = (string) config('installer.sandbox_grant_command', '');
        if ($cmd === '') {
            throw new InstallerException('SANDBOX_GRANT_NOT_CONFIGURED', '沙箱库授权助手没有配置（SANDBOX_GRANT_COMMAND）', 503);
        }
        $argv = array_merge(preg_split('/\s+/', $cmd) ?: [], [$op, (string) $companyId]);
        $p = new Process($argv);
        $p->setTimeout(30);
        $p->run();
        $out = trim($p->getOutput());
        if ($p->getExitCode() !== 0 || ! str_contains($out, 'OK')) {
            $why = match ($p->getExitCode()) {
                2 => '参数不对',
                3 => '不是登记在册的未销毁沙箱，或租户库不存在',
                default => trim($p->getErrorOutput()) ?: $out,
            };
            throw new InstallerException('SANDBOX_GRANT_FAILED', '沙箱库授权失败（'.$op.' '.$companyId.'）：'.$why, 409);
        }
    }
}
