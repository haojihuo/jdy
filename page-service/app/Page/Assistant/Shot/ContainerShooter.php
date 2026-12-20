<?php

namespace App\Page\Assistant\Shot;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * 真的截图。两种跑法（assistant.shots.driver）：
 *   socket   服务器上用：往 systemd 的套接字写一行「任务号 包号 运行库版本」，那边以截图专用的系统用户在**断网、只读**的容器里
 *            起浏览器（toolchain/shoot/shoot.mjs），把图和检查结果写回任务目录。页面服务自己不碰 podman，也不用 sudo。
 *   process  本机调试用：直接起 node 跑同一个脚本（要本机有浏览器，PAGE_SHOT_CHROME 指路径）。
 * 任务目录：<jobs_dir>/<任务号>/，放 in.json（喂给页面的数据），那边写 shot.png 和 result.json，读完就删。
 * 页面拿到的数据都是这里事先取好喂进去的；容器里没有网，页面的任何请求都出不去，写操作一律回拒绝。
 */
final class ContainerShooter implements Shooter
{
    public function available(): bool
    {
        $driver = (string) config('assistant.shots.driver');
        if ($driver === 'socket') {
            return file_exists((string) config('assistant.shots.socket'));
        }

        return $driver === 'process';
    }

    public function shoot(string $bundleKey, string $runtime, array $fixtures): array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $bundleKey) !== 1 || preg_match('/^[0-9A-Za-z][0-9A-Za-z.\-]{0,39}$/', $runtime) !== 1) {
            throw new ShotFailed('页面的编译结果不对，拍不了');
        }
        $jobs = rtrim((string) config('assistant.shots.jobs_dir'), '/\\');
        $job = bin2hex(random_bytes(12));
        $dir = $jobs.DIRECTORY_SEPARATOR.$job;
        // 任务目录要让截图用户也能写：上一级目录的组是截图用户的组、带 setgid（安装脚本设的），
        // 在里面新建的目录和文件自动跟着这个组。这里不再 chmod 目录——页面服务的用户不在那个组里，
        // 它一 chmod，内核会把 setgid 位去掉，后面写的 in.json 就不是那个组的了。
        $mask = umask(0007);
        try {
            if (! is_dir($jobs)) {
                @mkdir($jobs, 0770, true);
            }
            if (! @mkdir($dir, 0770) && ! is_dir($dir)) {
                throw new ShotFailed('建不了截图的任务目录');
            }
            $json = json_encode($fixtures + [
                'width' => (int) config('assistant.shots.width'),
                'height' => (int) config('assistant.shots.height'),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false || file_put_contents($dir.DIRECTORY_SEPARATOR.'in.json', $json) === false) {
                throw new ShotFailed('写不了截图的任务文件');
            }
            @chmod($dir.DIRECTORY_SEPARATOR.'in.json', 0640);
        } finally {
            umask($mask);
        }

        try {
            $said = (string) config('assistant.shots.driver') === 'socket'
                ? $this->viaSocket($job, $bundleKey, $runtime)
                : $this->viaProcess($dir, $bundleKey, $runtime);

            $result = json_decode((string) @file_get_contents($dir.DIRECTORY_SEPARATOR.'result.json'), true);
            $png = @file_get_contents($dir.DIRECTORY_SEPARATOR.'shot.png');
            if (! is_array($result) || ($result['ok'] ?? false) !== true || ! is_string($png) || strlen($png) < 100) {
                $why = is_array($result) ? (string) ($result['error'] ?? '') : '';
                Log::warning('page.shot.failed', ['said' => mb_substr($said, 0, 300), 'error' => mb_substr($why, 0, 300)]);
                throw new ShotFailed('截图程序没拍成'.($why !== '' ? '：'.mb_substr($why, 0, 120) : ''));
            }

            return [
                'png' => $png,
                'width' => (int) ($result['width'] ?? 0),
                'height' => (int) ($result['height'] ?? 0),
                'findings' => array_values(array_map(fn ($f): string => mb_substr((string) $f, 0, 300), array_slice((array) ($result['findings'] ?? []), 0, 30))),
            ];
        } finally {
            foreach (['in.json', 'result.json', 'shot.png'] as $file) {
                @unlink($dir.DIRECTORY_SEPARATOR.$file);
            }
            @rmdir($dir);
        }
    }

    private function viaSocket(string $job, string $bundleKey, string $runtime): string
    {
        $timeout = (int) config('assistant.shots.timeout');
        $socket = @stream_socket_client('unix://'.config('assistant.shots.socket'), $errno, $error, 5);
        if ($socket === false) {
            throw new ShotFailed('截图程序没起来');
        }
        try {
            stream_set_timeout($socket, $timeout);
            fwrite($socket, "{$job} {$bundleKey} {$runtime}\n");
            $said = '';
            $deadline = microtime(true) + $timeout;
            while (! feof($socket) && microtime(true) < $deadline && strlen($said) < 4096) {
                $chunk = fread($socket, 1024);
                if ($chunk === false || ($chunk === '' && stream_get_meta_data($socket)['timed_out'])) {
                    break;
                }
                $said .= $chunk;
            }
            if (! feof($socket) && ! str_contains($said, "\n")) {
                throw new ShotFailed("截图超过 {$timeout} 秒没拍完");
            }

            return $said;
        } finally {
            fclose($socket);
        }
    }

    private function viaProcess(string $dir, string $bundleKey, string $runtime): string
    {
        $shoot = base_path('toolchain/shoot/shoot.mjs');
        $rt = rtrim((string) config('page.build.toolchain'), '/\\').'/dist/pg/rt/'.$runtime;
        $bundle = rtrim((string) config('page.bundle_dir'), '/\\').DIRECTORY_SEPARATOR.$bundleKey;
        try {
            $process = new Process([(string) config('page.build.node'), $shoot, '--job', $dir, '--rt', $rt, '--bundle', $bundle, '--key', $bundleKey, '--runtime', $runtime]);
            $process->setTimeout((int) config('assistant.shots.timeout'));
            $process->run();

            return $process->getOutput().$process->getErrorOutput();
        } catch (Throwable $e) {
            throw new ShotFailed('截图程序没跑起来：'.mb_substr($e->getMessage(), 0, 120));
        }
    }
}
