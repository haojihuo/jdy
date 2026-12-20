<?php

namespace App\Pipeline;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * 装配：base-kit + 生成物 → 可部署工作区 workspaces/{slug}/src/v{n}（tools/assemble.ps1 的服务器版，以 jdy2-hs 跑）。
 *   prepare()  建目录、拷 base-kit（不含 vendor / node_modules / .env / 前端产物 / .git），写 .gitignore
 *   reset()    从某一步重跑前清掉那一步会重写的业务文件
 *   link()     vendor 硬链接自 base-kit/vendor；web/node_modules 符号链接（只构建用，不进容器）
 *   commit()   git init + add + commit，返回 commit（第一个可回溯的版本）
 * 沙箱把这个目录只读挂成 /app，所以 vendor 必须是真实文件（硬链接），不能是指向 base-kit 的符号链接。
 */
final class Assembler
{
    private const SKIP_TOP = ['vendor', 'node_modules', '.git', '.env', '.phpunit.cache', '.phpunit.result.cache', 'build'];

    private const SKIP_REL = ['public/assets', 'public/index.html', 'web/node_modules', 'web/dist', 'storage/dev.sqlite', 'tests/Biz/.gitkeep'];

    public function __construct(private readonly Toolbox $tools) {}

    public function srcRoot(string $slug): string
    {
        return rtrim((string) config('hardsys.deploy.workspaces_path'), '/')."/{$slug}/src";
    }

    public function root(string $slug, int $version): string
    {
        return $this->srcRoot($slug)."/v{$version}";
    }

    public function relative(string $slug, int $version): string
    {
        return "{$slug}/src/v{$version}";
    }

    public function baseKit(): string
    {
        return rtrim((string) config('hardsys.pipeline.base_kit'), '/');
    }

    /** 建 v{n}：已存在就先清掉（全新开始） */
    public function prepare(string $slug, int $version): string
    {
        $kit = $this->baseKit();
        foreach (['artisan', 'composer.json', 'ai-locked.json', 'app/Hs/Hs.php', 'web/package.json', 'bootstrap/cache/packages.php'] as $f) {
            if (! is_file("{$kit}/{$f}")) {
                throw new RuntimeException("base-kit 不完整，缺 {$f}：{$kit}");
            }
        }
        $root = $this->root($slug, $version);
        if (is_dir($root)) {
            $this->rmrf($root);
        }
        if (! @mkdir($root, 0775, true) && ! is_dir($root)) {
            throw new RuntimeException("建目录失败：{$root}");
        }
        $this->copyTree($kit, $root);
        foreach (['storage/logs', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/app', 'tests/Biz', 'app/Models', 'app/Http/Controllers/Biz', 'database/migrations', 'web/src/pages', 'web/src/components', 'public'] as $d) {
            if (! is_dir("{$root}/{$d}") && ! @mkdir("{$root}/{$d}", 0775, true) && ! is_dir("{$root}/{$d}")) {
                throw new RuntimeException("建目录失败：{$root}/{$d}");
            }
        }
        file_put_contents($root.'/.gitignore', implode("\n", ['/vendor', '/node_modules', '/web/node_modules', '/web/dist', '/.env', '/.phpunit.cache', '/.phpunit.result.cache', '/public/assets', '/public/index.html', '/storage/logs/*', '!/storage/logs/.gitignore', '/storage/framework/cache/data/*', '/storage/framework/sessions/*', '/storage/framework/views/*', '/storage/*.key', ''])."\n");
        // nginx / 容器（uid 10001 = jdy2-hs）要能读：目录 a+rx
        $this->chmodAncestors($root);

        return $root;
    }

    /** 重跑前清理：backend 清后端业务文件，frontend 清页面；其它步不清 */
    public function reset(string $root, string $step): void
    {
        $dirs = match ($step) {
            'backend' => ['app/Models', 'app/Http/Controllers/Biz', 'app/Http/Requests', 'app/Domain', 'database/seeders', 'tests/Biz'],
            'frontend' => ['web/src/pages', 'web/src/components'],
            default => [],
        };
        foreach ($dirs as $d) {
            if (is_dir("{$root}/{$d}")) {
                $this->rmrf("{$root}/{$d}");
            }
            @mkdir("{$root}/{$d}", 0775, true);
        }
        if ($step === 'backend') {
            foreach (glob($root.'/database/migrations/2*_*.php') ?: [] as $f) {
                @unlink($f);
            }
            @unlink($root.'/routes/business.php');
        }
        if ($step === 'frontend') {
            // base-kit 自带的 Forbidden / Home 页要留着（路由引用 Forbidden.vue）
            foreach (['Forbidden.vue', 'Home.vue'] as $f) {
                if (is_file($this->baseKit()."/web/src/pages/{$f}")) {
                    @copy($this->baseKit()."/web/src/pages/{$f}", "{$root}/web/src/pages/{$f}");
                }
            }
        }
    }

    /** vendor 硬链接 + web/node_modules 符号链接 */
    public function link(string $root): void
    {
        $kit = $this->baseKit();
        if (! is_file($kit.'/vendor/autoload.php')) {
            throw new RuntimeException('base-kit/vendor 没装（10-hardsys.sh 应以 jdy2-hs 跑 composer install）');
        }
        if (! is_dir($root.'/vendor')) {
            $r = $this->tools->hardlinkTree($kit.'/vendor', $root.'/vendor');
            if (! $r->ok() || ! is_file($root.'/vendor/autoload.php')) {
                throw new RuntimeException('vendor 硬链接失败：'.mb_substr($r->err() ?: $r->out(), 0, 300));
            }
        }
        $nm = $kit.'/web/node_modules';
        $link = $root.'/web/node_modules';
        if (is_link($link) && ! file_exists($link)) {
            @unlink($link) || @rmdir($link);   // 悬空链接（base-kit 换了位置）→ 重链
        }
        if (is_dir($nm) && ! is_link($link) && ! file_exists($link) && ! @symlink($nm, $link)) {
            throw new RuntimeException('链接 web/node_modules 失败');
        }
    }

    /** git init（幂等）+ add + commit；返回 commit hash */
    public function commit(string $root, string $message): string
    {
        if (! is_dir($root.'/.git')) {
            $r = $this->tools->git($root, 'init', '-q', '-b', 'main');
            if (! $r->ok()) {
                throw new RuntimeException('git init 失败：'.mb_substr($r->err() ?: $r->out(), 0, 300));
            }
        }
        $r = $this->tools->git($root, 'add', '-A');
        if (! $r->ok()) {
            throw new RuntimeException('git add 失败：'.mb_substr($r->err() ?: $r->out(), 0, 300));
        }
        $r = $this->tools->git($root, 'commit', '-q', '--allow-empty', '-m', $message);
        if (! $r->ok()) {
            throw new RuntimeException('git commit 失败：'.mb_substr($r->err() ?: $r->out(), 0, 300));
        }
        $r = $this->tools->git($root, 'rev-parse', 'HEAD');
        $hash = trim($r->out());
        if (! $r->ok() || ! preg_match('/^[0-9a-f]{7,40}$/', $hash)) {
            throw new RuntimeException('git rev-parse 失败：'.mb_substr($r->err() ?: $r->out(), 0, 300));
        }

        return $hash;
    }

    /** 让容器 / nginx 能读：整棵树目录 755 文件 644（storage 775，容器里是 tmpfs 盖住的，无所谓） */
    public function chmodForDeploy(string $root): void
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $path => $info) {
            if ($info->isLink()) {
                continue;
            }
            $rel = substr((string) $path, strlen($root) + 1);
            if (str_starts_with(str_replace('\\', '/', $rel), 'vendor/')) {
                continue;   // 硬链接共享 inode，改权限会连带 base-kit
            }
            @chmod((string) $path, $info->isDir() ? 0755 : 0644);
        }
        @chmod($root, 0755);
    }

    /** 工作区里的生成物清单（排除 vendor / node_modules / .git / public 产物） @return list<string> */
    public function files(string $root): array
    {
        return array_values(array_filter(PipelineFiles::listFiles($root, ['vendor', 'node_modules', '.git']), fn (string $f): bool => ! str_starts_with($f, 'web/node_modules/') && ! str_starts_with($f, 'public/assets/')));
    }

    private function copyTree(string $from, string $to): void
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $path => $info) {
            $rel = str_replace('\\', '/', substr((string) $path, strlen($from) + 1));
            $top = explode('/', $rel, 2)[0];
            if (in_array($top, self::SKIP_TOP, true) || in_array($rel, self::SKIP_REL, true) || $info->isLink()) {
                continue;
            }
            foreach (self::SKIP_REL as $skip) {
                if (str_starts_with($rel, $skip.'/')) {
                    continue 2;
                }
            }
            $dest = $to.'/'.$rel;
            if ($info->isDir()) {
                if (! is_dir($dest) && ! @mkdir($dest, 0775, true) && ! is_dir($dest)) {
                    throw new RuntimeException("建目录失败：{$dest}");
                }
            } elseif (! @copy((string) $path, $dest)) {
                throw new RuntimeException("拷贝失败：{$rel}");
            }
        }
    }

    private function chmodAncestors(string $root): void
    {
        $ws = rtrim((string) config('hardsys.deploy.workspaces_path'), '/');
        $p = $root;
        while (str_starts_with($p, $ws) && strlen($p) > strlen($ws)) {
            @chmod($p, 0755);
            $p = dirname($p);
        }
    }

    private function rmrf(string $dir): void
    {
        if (is_link($dir)) {
            @unlink($dir);

            return;
        }
        if (! is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $path => $info) {
            if ($info->isLink() || $info->isFile()) {
                @unlink((string) $path) || @rmdir((string) $path);
            } else {
                @rmdir((string) $path);
            }
        }
        @rmdir($dir);
    }
}
