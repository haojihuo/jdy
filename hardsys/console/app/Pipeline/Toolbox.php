<?php

namespace App\Pipeline;

use App\Sandbox\Process\ProcessResult;
use App\Sandbox\Process\ProcessRunner;
use App\Sandbox\Process\SymfonyProcessRunner;

/**
 * 流水线用到的本机命令（宿主机、jdy2-hs 用户、无网络需求）：php -l / pint / vue-tsc / vite / phpunit / git / cp -al。
 * 全部经 ProcessRunner，单测换假实现。输出统一去色、去绝对路径前缀、截断。
 */
final class Toolbox
{
    public function __construct(private readonly ProcessRunner $proc = new SymfonyProcessRunner) {}

    /**
     * 允不允许在宿主机上执行 AI 生成的代码（审计 Z-024）。phpunit / pint 会以控制面的系统用户加载并执行工作区里的 PHP
     * （测试、业务代码、服务提供者…），等于绕过沙箱。默认关；关闭时 SelfCheck 跳过这两项，php -l 只做语法解析、不执行代码，保留。
     */
    public function hostToolchainEnabled(): bool
    {
        return (bool) config('hardsys.pipeline.host_toolchain', false);
    }

    public function phpLint(string $root, string $rel): ProcessResult
    {
        return $this->proc->run([$this->php(), '-l', $root.'/'.$rel], null, 60, $this->env());
    }

    /** @param list<string> $rels */
    public function pint(string $root, array $rels, bool $fix = false): ProcessResult
    {
        $this->assertHostToolchain('pint');
        $argv = [$this->php(), $this->baseKit().'/vendor/bin/pint', '--no-interaction', '--format=txt', '--config', $this->pintConfig($root)];
        if (! $fix) {
            $argv[] = '--test';
        }
        foreach ($rels as $r) {
            $argv[] = $root.'/'.$r;
        }

        return $this->proc->run($argv, null, $this->buildTimeout(), $this->env(['HOME' => $this->home()]));
    }

    public function vueTsc(string $root): ProcessResult
    {
        $web = $root.'/web';

        return $this->proc->run([$this->pnpm(), '-C', $web, 'exec', 'vue-tsc', '--noEmit', '-p', $web.'/tsconfig.json'], null, $this->buildTimeout(), $this->nodeEnv());
    }

    /** vite build → {root}/public（vite.config 的 outDir ../public；先清旧 assets） */
    public function viteBuild(string $root): ProcessResult
    {
        $web = $root.'/web';
        $assets = $root.'/public/assets';
        if (is_dir($assets)) {
            foreach (glob($assets.'/*') ?: [] as $f) {
                @unlink($f);
            }
        }

        return $this->proc->run([$this->pnpm(), '-C', $web, 'exec', 'vite', 'build', '--logLevel', 'warn'], null, $this->buildTimeout(), $this->nodeEnv());
    }

    public function phpunit(string $root): ProcessResult
    {
        $this->assertHostToolchain('phpunit');

        return $this->proc->run([$this->php(), $root.'/vendor/bin/phpunit', '--no-progress', '--colors=never', '-c', $root.'/phpunit.xml'], null, max(60, (int) config('hardsys.pipeline.test_timeout', 600)), $this->env(['HOME' => $this->home(), 'APP_ENV' => 'testing']));
    }

    public function git(string $root, string ...$args): ProcessResult
    {
        $argv = array_merge([(string) config('hardsys.pipeline.git_bin', 'git'), '-C', $root, '-c', 'user.name=hardsys', '-c', 'user.email=hardsys@jdy2', '-c', 'commit.gpgsign=false', '-c', 'core.autocrlf=false'], $args);

        return $this->proc->run($argv, null, $this->buildTimeout(), $this->env(['HOME' => $this->home(), 'GIT_TERMINAL_PROMPT' => '0']));
    }

    /** 硬链接整棵树（同一文件系统）；失败回落到普通拷贝 */
    public function hardlinkTree(string $from, string $to): ProcessResult
    {
        $cp = (string) config('hardsys.pipeline.cp_bin', 'cp');
        $r = $this->proc->run([$cp, '-al', $from, $to], null, $this->buildTimeout(), $this->env());
        if ($r->ok()) {
            return $r;
        }

        // 回落到真实拷贝。用「拷目录内容」的写法（from/. → to）：硬链接半途失败时 to 已经建出来了，
        // 再 cp -a from to 会拷成 to/vendor 嵌套一层。base-kit/vendor 归 root 只读后（10-hardsys.sh，审计 Z-024），
        // 内核的 protected_hardlinks 不让 jdy2-hs 给别人的只读文件建硬链接，就会走到这里——各版本工作区各有一份自己的 vendor。
        return $this->proc->run([$cp, '-a', $from.'/.', $to], null, $this->buildTimeout(), $this->env());
    }

    /** 把工具输出压成模型能用的文本：去绝对路径前缀、去 ANSI、只留前 N 行 */
    public static function trim(string $raw, string $root, int $lines = 80, int $chars = 8000): string
    {
        $raw = str_replace([$root.'/', $root], '', $raw);
        $raw = preg_replace('/\e\[[0-9;]*m/', '', $raw) ?? $raw;
        $ls = array_values(array_filter(array_map('rtrim', preg_split('/\R/', trim($raw)) ?: []), fn (string $l): bool => $l !== ''));

        return mb_substr(implode("\n", array_slice($ls, 0, $lines)), 0, $chars);
    }

    /** 输出里提到的工作区文件（相对 root） @return list<string> */
    public static function filesIn(string $output, string $root): array
    {
        $output = str_replace($root.'/', '', $output);
        preg_match_all('#((?:app|database|routes|tests|web/src)/[A-Za-z0-9_\-/.]+\.(?:php|vue|ts))#', $output, $m);
        $out = array_values(array_unique($m[1]));
        // vue-tsc 的路径相对 web 根：src/pages/x.vue → web/src/pages/x.vue
        preg_match_all('#(?<![\w/])(src/[A-Za-z0-9_\-/.]+\.(?:vue|ts))#', $output, $m2);
        foreach ($m2[1] as $f) {
            $out[] = 'web/'.$f;
        }

        return array_values(array_unique($out));
    }

    /** 兜底：就算调用方忘了看开关，也不会在宿主机上把生成的代码跑起来 */
    private function assertHostToolchain(string $tool): void
    {
        if (! $this->hostToolchainEnabled()) {
            throw new \RuntimeException("宿主机工具链已关闭（HS_HOST_TOOLCHAIN=false），不执行 {$tool}");
        }
    }

    private function pintConfig(string $root): string
    {
        $cfg = $root.'/pint.json';
        if (! is_file($cfg)) {
            @file_put_contents($cfg, json_encode(['preset' => 'laravel', 'exclude' => ['vendor', 'web', 'public', 'storage', 'bootstrap']], JSON_PRETTY_PRINT));
        }

        return $cfg;
    }

    private function php(): string
    {
        return (string) config('hardsys.pipeline.php_bin', 'php');
    }

    private function pnpm(): string
    {
        return (string) config('hardsys.proto.pnpm_bin', 'pnpm');
    }

    private function baseKit(): string
    {
        return rtrim((string) config('hardsys.pipeline.base_kit'), '/');
    }

    private function buildTimeout(): int
    {
        return max(60, (int) config('hardsys.pipeline.build_timeout', 600));
    }

    /** @param array<string, string> $extra  @return array<string, string> */
    private function env(array $extra = []): array
    {
        return ['NO_COLOR' => '1', 'CI' => '1'] + $extra;
    }

    /** @return array<string, string> */
    private function nodeEnv(): array
    {
        return $this->env(['HOME' => $this->home(), 'NODE_ENV' => 'production']);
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
}
