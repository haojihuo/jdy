<?php

namespace App\Proto;

use App\Sandbox\Process\ProcessRunner;
use App\Sandbox\Process\SymfonyProcessRunner;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * 原型工作区与构建（宿主机 pnpm，不进容器：构建没有网络需求，依赖是 base-kit/web 装好的 node_modules）。
 *
 *   workspaces/{slug}/proto/
 *     v{n}/web/      ← base-kit/web 的拷贝（不含 node_modules、public）+ 模型写的页面；node_modules → base-kit/web/node_modules 的符号链接
 *     v{n}/dist/     ← vite build 产物（index.html + assets/）
 *     v{n}/shots/    ← 截图
 *     current        → v{n}/dist（nginx alias 读这个）
 */
final class ProtoBuilder
{
    public function __construct(private readonly ProcessRunner $proc = new SymfonyProcessRunner) {}

    public function root(string $slug): string
    {
        return rtrim((string) config('hardsys.deploy.workspaces_path'), '/')."/{$slug}/proto";
    }

    public function versionDir(string $slug, int $version): string
    {
        return $this->root($slug)."/v{$version}";
    }

    public function webDir(string $slug, int $version): string
    {
        return $this->versionDir($slug, $version).'/web';
    }

    public function distDir(string $slug, int $version): string
    {
        return $this->versionDir($slug, $version).'/dist';
    }

    public function shotsDir(string $slug, int $version): string
    {
        return $this->versionDir($slug, $version).'/shots';
    }

    /** 建 v{n}/web：拷 base-kit/web（排除 node_modules / public / dist），链上 node_modules；已存在就先清掉。 */
    public function prepare(string $slug, int $version): string
    {
        $kit = rtrim((string) config('hardsys.proto.base_kit_web'), '/');
        if (! is_dir($kit.'/src') || ! is_file($kit.'/package.json')) {
            throw new RuntimeException("base-kit web 不存在：{$kit}");
        }
        $web = $this->webDir($slug, $version);
        if (is_dir($web)) {
            $this->rmrf($web);
        }
        foreach ([$this->versionDir($slug, $version), $web, $this->shotsDir($slug, $version)] as $d) {
            if (! is_dir($d) && ! @mkdir($d, 0775, true) && ! is_dir($d)) {
                throw new RuntimeException("建目录失败：{$d}");
            }
        }
        $this->copyTree($kit, $web, ['node_modules', 'public', 'dist', '.vite']);
        $nm = $kit.'/node_modules';
        if (is_dir($nm) && ! @symlink($nm, $web.'/node_modules')) {
            throw new RuntimeException('链接 node_modules 失败');
        }
        // 让 nginx（别的用户）能读 dist：目录 a+rx
        $this->chmodTree($this->root($slug), 0755, 0644, false);

        return $web;
    }

    /**
     * vue-tsc + vite build。vite 不做类型检查，所以两步都跑：
     * 返回 ['ok'=>vite 是否出了 dist, 'typecheck'=>vue-tsc 是否干净, 'stage'=>'typecheck'|'build', 'ms', 'output'=>截断的报错]。
     * ok && !typecheck 表示「能跑但有类型错」——调用方决定是回修还是降级放行。
     */
    public function build(string $slug, int $version): array
    {
        $web = $this->webDir($slug, $version);
        $dist = $this->distDir($slug, $version);
        $pnpm = (string) config('hardsys.proto.pnpm_bin', 'pnpm');
        $timeout = max(60, (int) config('hardsys.proto.build_timeout', 300));
        $env = ['HOME' => $this->home(), 'NODE_ENV' => 'production', 'CI' => '1', 'NO_COLOR' => '1'];
        $t0 = microtime(true);

        $tsc = $this->proc->run([$pnpm, '-C', $web, 'exec', 'vue-tsc', '--noEmit', '-p', $web.'/tsconfig.json'], null, $timeout, $env);
        $tscOk = $tsc->ok();
        $tscOut = $tscOk ? '' : $this->trimOutput($tsc->out()."\n".$tsc->err(), $web);

        $vite = $this->proc->run([$pnpm, '-C', $web, 'exec', 'vite', 'build', '--outDir', $dist, '--emptyOutDir', '--logLevel', 'warn'], null, $timeout, $env);
        $ms = (int) ((microtime(true) - $t0) * 1000);
        if (! $vite->ok() || ! is_file($dist.'/index.html')) {
            return ['ok' => false, 'typecheck' => $tscOk, 'ms' => $ms, 'stage' => 'build', 'output' => $this->trimOutput($vite->out()."\n".$vite->err(), $web)];
        }
        $this->chmodTree($dist, 0755, 0644, true);

        return ['ok' => true, 'typecheck' => $tscOk, 'ms' => $ms, 'stage' => $tscOk ? 'build' : 'typecheck', 'output' => $tscOut];
    }

    /** current → v{n}/dist（先建临时链接再 rename，nginx 读到的永远是完整的一版） */
    public function publish(string $slug, int $version): string
    {
        $root = $this->root($slug);
        $tmp = $root.'/.current.'.getmypid();
        @unlink($tmp);
        // 相对链接（目录整体搬家不断）；Windows 上 PHP 对相对目标判不出是目录，只能用绝对路径
        $win = DIRECTORY_SEPARATOR === '\\';
        if (! @symlink($win ? (realpath($this->distDir($slug, $version)) ?: $this->distDir($slug, $version)) : "v{$version}/dist", $tmp)) {
            throw new RuntimeException('建 current 链接失败');
        }
        $current = $root.'/current';
        if (! @rename($tmp, $current)) {
            // Linux 上 rename 覆盖旧链接是原子的；Windows 不能覆盖目录链接，只能先删再换
            if (! $win || (! @unlink($current) && ! @rmdir($current)) || ! @rename($tmp, $current)) {
                @unlink($tmp);
                throw new RuntimeException('切换 current 失败');
            }
        }

        return "{$slug}/proto/v{$version}/dist";
    }

    /** 把 vue-tsc / vite 的报错压成模型能用的文本：去掉绝对路径前缀、只留前 60 行 */
    private function trimOutput(string $raw, string $web): string
    {
        $raw = str_replace([$web.'/', $web], '', $raw);
        $raw = preg_replace('/\e\[[0-9;]*m/', '', $raw) ?? $raw;
        $lines = array_values(array_filter(array_map('rtrim', explode("\n", trim($raw))), fn (string $l): bool => $l !== ''));

        return mb_substr(implode("\n", array_slice($lines, 0, 60)), 0, 6000);
    }

    /** 报错文本里提到的文件（相对 web 根） @return list<string> */
    public static function filesInErrors(string $output): array
    {
        preg_match_all('#(src/[A-Za-z0-9_\-/.]+\.(?:vue|ts))#', $output, $m);

        return array_values(array_unique($m[1]));
    }

    private function home(): string
    {
        $h = getenv('HOME');
        if ($h !== false && $h !== '' && is_dir($h)) {
            return $h;
        }
        $pw = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;

        return is_array($pw) && is_dir($pw['dir']) ? $pw['dir'] : sys_get_temp_dir();
    }

    /** @param list<string> $excludeTop 顶层排除的目录名 */
    private function copyTree(string $from, string $to, array $excludeTop): void
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $path => $info) {
            $rel = str_replace('\\', '/', substr((string) $path, strlen($from) + 1));
            $top = explode('/', $rel, 2)[0];
            if (in_array($top, $excludeTop, true)) {
                continue;
            }
            $dest = $to.'/'.$rel;
            if ($info->isDir()) {
                if (! is_dir($dest) && ! @mkdir($dest, 0775, true) && ! is_dir($dest)) {
                    throw new RuntimeException("建目录失败：{$dest}");
                }
            } elseif ($info->isLink()) {
                continue;
            } elseif (! @copy((string) $path, $dest)) {
                throw new RuntimeException("拷贝失败：{$rel}");
            }
        }
    }

    private function chmodTree(string $dir, int $dirMode, int $fileMode, bool $recursive): void
    {
        if (! is_dir($dir)) {
            return;
        }
        @chmod($dir, $dirMode);
        if (! $recursive) {
            // 只放开到 proto 根的祖先链（workspaces/{slug} 可能是 770，nginx 要能穿过去）
            $p = dirname($dir);
            $ws = rtrim((string) config('hardsys.deploy.workspaces_path'), '/');
            while (str_starts_with($p, $ws) && strlen($p) > strlen($ws)) {
                @chmod($p, 0751);
                $p = dirname($p);
            }

            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $path => $info) {
            @chmod((string) $path, $info->isDir() ? $dirMode : $fileMode);
        }
    }

    private function rmrf(string $dir): void
    {
        if (is_link($dir)) {
            @unlink($dir);

            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $path => $info) {
            if ($info->isLink() || $info->isFile()) {
                @unlink((string) $path) || @rmdir((string) $path); // Windows 的目录链接要 rmdir
            } else {
                @rmdir((string) $path);
            }
        }
        @rmdir($dir);
    }
}
