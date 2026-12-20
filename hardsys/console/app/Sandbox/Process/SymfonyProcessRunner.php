<?php

namespace App\Sandbox\Process;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

final class SymfonyProcessRunner implements ProcessRunner
{
    public function run(array $argv, ?string $stdin = null, int $timeoutSeconds = 120, array $env = []): ProcessResult
    {
        // cwd 显式给一个运行用户肯定能进的目录：php-fpm / runuser 继承的 cwd 可能是 /root，posix_spawn 会直接 Permission denied
        $p = new Process($argv, $this->cwd(), $env === [] ? null : $env + $this->baseEnv(), $stdin, max(1, $timeoutSeconds));
        try {
            $p->run();
        } catch (ProcessTimedOutException) {
            return new ProcessResult(124, $p->getOutput(), $p->getErrorOutput()."\n[timeout after {$timeoutSeconds}s]", true);
        }

        return new ProcessResult($p->getExitCode() ?? -1, $p->getOutput(), $p->getErrorOutput());
    }

    private function cwd(): string
    {
        foreach ([storage_path(), sys_get_temp_dir(), '/tmp'] as $d) {
            if (is_dir($d) && is_executable($d)) {
                return $d;
            }
        }

        return '/';
    }

    /** @return array<string, string> */
    private function baseEnv(): array
    {
        $out = [];
        foreach (['PATH', 'HOME', 'USER', 'LANG', 'LC_ALL'] as $k) {
            $v = getenv($k);
            if ($v !== false) {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
