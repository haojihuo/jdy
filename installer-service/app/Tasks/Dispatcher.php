<?php

namespace App\Tasks;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * 建任务后立即派发（W1，G §5 ②：发布不再等下一分钟的 cron；cron 的 installer:work 只做兜底）。
 *
 * 做法：在后台拉起一个 `installer:work --lane=<通道>`（setsid 脱离 php-fpm 的进程组，fpm 的 request_terminate_timeout
 * 杀请求时不会连带杀掉它；外面再套 timeout，与 cron 包装脚本同一个上限）。名额都被占时新进程立即退出——
 * 正在跑的 worker 排空队列前会再看一眼，照样会接手这条任务。
 * 拉起失败只记日志：任务已经入表，cron 一分钟内兜底。
 *
 * 配置（config installer.dispatch）：enabled（INSTALLER_DISPATCH_ENABLED，默认 true；测试里 false）、
 * php（INSTALLER_PHP_BINARY，默认 /usr/bin/php —— fpm 里的 PHP_BINARY 是 php-fpm，不能用）、log（输出追加到哪个文件）。
 */
class Dispatcher
{
    /** @var list<string> 本请求里已经拉起过的通道（同一请求建多条任务只拉一次） */
    private array $kicked = [];

    public function kick(string $lane): bool
    {
        if (! (bool) config('installer.dispatch.enabled', true) || in_array($lane, $this->kicked, true)) {
            return false;
        }
        $this->kicked[] = $lane;
        $cmd = $this->command($lane);
        try {
            $p = Process::fromShellCommandline($cmd, base_path());
            $p->setTimeout(10);
            $p->run();
            if (! $p->isSuccessful()) {
                Log::warning('installer.dispatch_failed', ['lane' => $lane, 'exit' => $p->getExitCode(), 'stderr' => mb_substr($p->getErrorOutput(), 0, 500)]);

                return false;
            }
        } catch (\Throwable $e) {
            Log::warning('installer.dispatch_failed', ['lane' => $lane, 'error' => $e->getMessage()]);

            return false;
        }

        return true;
    }

    public function command(string $lane): string
    {
        $php = (string) config('installer.dispatch.php', '/usr/bin/php');
        $log = (string) config('installer.dispatch.log', storage_path('logs/installer-dispatch.log'));
        $timeout = max(60, (int) config('installer.worker.max_seconds', 6600) + 300);
        $inner = implode(' ', array_map('escapeshellarg', [$php, '-d', 'memory_limit=1024M', base_path('artisan'), 'installer:work', '--lane='.$lane, '--no-interaction']));
        $wrap = (is_executable('/usr/bin/timeout') ? '/usr/bin/timeout -k 60 '.$timeout.' ' : '');
        $detach = is_executable('/usr/bin/setsid') ? '/usr/bin/setsid ' : 'nohup ';

        return $detach.$wrap.$inner.' >> '.escapeshellarg($log).' 2>&1 < /dev/null &';
    }
}
