<?php

namespace App\Pipeline;

/**
 * 自检（离线六项；第七项「沙箱冒烟」在 Smoke）：
 *   ① locked   ai-locked 文件与 base-kit 逐字节一致（被改即拦）
 *   ② php      生成的 PHP 文件 php -l + pint --test
 *   ③ routes   routes/business.php ↔ hardsys.json 权限点一致；路由指向的控制器方法存在
 *   ④ tsc      vue-tsc --noEmit
 *   ⑤ vite     vite build → public/index.html
 *   ⑥ phpunit  base-kit 自带 tests/Hs + 生成的 tests/Biz 全绿
 * 每项返回 {name, label, ok, ms, detail, files}；detail 是给回修模型看的文本，files 是报错里点到的工作区文件。
 *
 * 审计 Z-024（宿主机执行 AI 生成代码）的缓解：
 *   - HS_HOST_TOOLCHAIN 关闭（默认）时不跑 pint 和 phpunit —— 这两个会在宿主机加载并执行工作区里的 PHP。
 *     ② 只剩 php -l（只解析不执行），⑥ 标「已跳过」并算通过；运行期验证只剩沙箱内冒烟。
 *   - ① locked 没过就不再跑后面几项：vue-tsc / vite 会执行工作区的 vite.config.ts、tsconfig 等锁定文件，
 *     被 AI 改过的锁定文件不能在宿主机上被执行。
 */
final class SelfCheck
{
    public const LABELS = ['locked' => 'ai-locked 未改动', 'php' => 'PHP 语法与风格', 'routes' => '路由 ↔ 权限点', 'tsc' => '类型检查', 'vite' => '前端构建', 'phpunit' => '后端测试', 'smoke' => '沙箱冒烟'];

    public function __construct(private readonly Toolbox $tools, private readonly PipelineFiles $files, private readonly Assembler $assembler) {}

    /**
     * @param  list<string>|null  $only  只跑这些项（回修后复检）
     * @return array{ok: bool, failed: list<string>, checks: list<array{name: string, label: string, ok: bool, ms: int, detail: string, files: list<string>}>}
     */
    public function run(string $root, ?array $only = null, ?callable $onCheck = null): array
    {
        $order = ['locked', 'php', 'routes', 'tsc', 'vite', 'phpunit'];
        $checks = [];
        $phpOk = true;
        foreach ($order as $name) {
            if ($only !== null && ! in_array($name, $only, true)) {
                continue;
            }
            if ($name === 'phpunit' && ! $phpOk) {
                $checks[] = ['name' => 'phpunit', 'label' => self::LABELS['phpunit'], 'ok' => false, 'ms' => 0, 'detail' => 'PHP 语法未通过，跳过测试', 'files' => []];

                continue;
            }
            $t0 = microtime(true);
            $r = match ($name) {
                'locked' => $this->locked($root),
                'php' => $this->php($root),
                'routes' => $this->routes($root),
                'tsc' => $this->tsc($root),
                'vite' => $this->vite($root),
                'phpunit' => $this->phpunit($root),
            };
            $r += ['name' => $name, 'label' => self::LABELS[$name], 'ms' => (int) ((microtime(true) - $t0) * 1000)];
            $r['files'] = array_values(array_unique($r['files'] ?? []));
            if ($name === 'php') {
                $phpOk = $r['ok'];
            }
            $checks[] = $r;
            $onCheck && $onCheck($r);
            if ($name === 'locked' && ! $r['ok']) {
                break;   // 锁定文件被动过：后面的工具会执行它们，到此为止
            }
        }
        $failed = array_values(array_map(fn (array $c): string => $c['name'], array_filter($checks, fn (array $c): bool => ! $c['ok'])));

        return ['ok' => $failed === [], 'failed' => $failed, 'checks' => $checks];
    }

    /** @return array{ok: bool, detail: string, files: list<string>} */
    private function locked(string $root): array
    {
        $kit = $this->assembler->baseKit();
        $bad = [];
        $wsFiles = $this->assembler->files($root);
        foreach ($wsFiles as $rel) {
            if (! $this->files->isLocked($rel)) {
                continue;
            }
            $kitFile = "{$kit}/{$rel}";
            if (! is_file($kitFile)) {
                $bad[] = "{$rel}（base-kit 里没有这个锁定文件，属新增）";
            } elseif (sha1_file($kitFile) !== sha1_file("{$root}/{$rel}")) {
                $bad[] = "{$rel}（内容与 base-kit 不一致）";
            }
        }
        // 反向：base-kit 的锁定文件被删
        foreach (PipelineFiles::listFiles($kit, ['vendor', 'node_modules', '.git', 'build']) as $rel) {
            if ($this->files->isLocked($rel) && ! is_file("{$root}/{$rel}") && ! in_array($rel, ['.env', '.phpunit.result.cache'], true)) {
                $bad[] = "{$rel}（锁定文件被删除）";
            }
        }

        return ['ok' => $bad === [], 'detail' => $bad === [] ? '锁定文件 '.count(array_filter($wsFiles, fn (string $f): bool => $this->files->isLocked($f))).' 个均未改动' : "ai-locked 校验失败（这些文件 AI 不许改，流水线拒绝交付）：\n- ".implode("\n- ", $bad), 'files' => array_map(fn (string $b): string => explode('（', $b)[0], $bad)];
    }

    /** @return array{ok: bool, detail: string, files: list<string>} */
    private function php(string $root): array
    {
        $targets = $this->generatedPhp($root);
        $errors = [];
        foreach ($targets as $rel) {
            $r = $this->tools->phpLint($root, $rel);
            if (! $r->ok()) {
                $errors[] = Toolbox::trim($r->out()."\n".$r->err(), $root, 10);
            }
        }
        if ($errors !== []) {
            return ['ok' => false, 'detail' => "php -l 失败：\n".implode("\n", $errors), 'files' => Toolbox::filesIn(implode("\n", $errors), $root)];
        }
        if ($targets !== [] && ! $this->tools->hostToolchainEnabled()) {
            return ['ok' => true, 'detail' => count($targets).' 个 PHP 文件语法通过（宿主机工具链已关闭，未做 pint 风格检查）', 'files' => []];
        }
        if ($targets !== []) {
            $pint = $this->tools->pint($root, $targets, false);
            if (! $pint->ok()) {
                // 风格问题直接 pint --fix 修掉，不浪费模型调用；修不掉再报
                $fix = $this->tools->pint($root, $targets, true);
                $again = $this->tools->pint($root, $targets, false);
                if (! $again->ok()) {
                    $out = Toolbox::trim($again->out()."\n".$again->err()."\n".$fix->err(), $root);

                    return ['ok' => false, 'detail' => "pint 风格检查未通过（自动修复后仍有问题）：\n{$out}", 'files' => Toolbox::filesIn($out, $root)];
                }
            }
        }

        return ['ok' => true, 'detail' => count($targets).' 个 PHP 文件语法与风格通过', 'files' => []];
    }

    /** @return array{ok: bool, detail: string, files: list<string>} */
    private function routes(string $root): array
    {
        $problems = [];
        $routesSrc = PipelineFiles::read($root, 'routes/business.php');
        $manifestRaw = PipelineFiles::read($root, 'hardsys.json');
        $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
        if ($routesSrc === null) {
            $problems[] = 'routes/business.php 不存在';
        }
        if (! is_array($manifest)) {
            $problems[] = 'hardsys.json 不存在或不是合法 JSON';
        }
        if ($problems !== []) {
            return ['ok' => false, 'detail' => implode("\n", $problems), 'files' => ['routes/business.php', 'hardsys.json']];
        }
        $declared = [];
        foreach ((array) ($manifest['permissions'] ?? []) as $p) {
            if (is_array($p) && is_string($p['key'] ?? null)) {
                $declared[$p['key']] = true;
            }
        }
        $used = [];
        $files = ['routes/business.php'];
        preg_match_all('/hs\.can:([a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+)/', (string) $routesSrc, $m);
        foreach ($m[1] as $k) {
            $used[$k][] = 'routes/business.php';
        }
        // 路由 → 控制器方法
        preg_match_all('/\[\s*([A-Za-z0-9_]+)::class\s*,\s*\'([A-Za-z0-9_]+)\'\s*\]/', (string) $routesSrc, $rm, PREG_SET_ORDER);
        $ctrlSrc = [];
        foreach ($rm as [$all, $ctrl, $action]) {
            $rel = "app/Http/Controllers/Biz/{$ctrl}.php";
            $ctrlSrc[$rel] ??= PipelineFiles::read($root, $rel);
            if ($ctrlSrc[$rel] === null) {
                $problems[] = "路由指向的控制器不存在：{$rel}";
                $files[] = $rel;

                continue;
            }
            if (! preg_match('/function\s+'.preg_quote($action, '/').'\s*\(/', $ctrlSrc[$rel])) {
                $problems[] = "{$ctrl} 缺方法 {$action}（routes/business.php 引用了它）";
                $files[] = $rel;
            }
        }
        // 控制器里引用的权限点
        foreach (glob($root.'/app/Http/Controllers/Biz/*.php') ?: [] as $abs) {
            $rel = 'app/Http/Controllers/Biz/'.basename($abs);
            $src = $ctrlSrc[$rel] ?? (string) file_get_contents($abs);
            preg_match_all('/Hs::(?:authorize|can|scope)\(\s*\'([a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+)\'/', $src, $m1);
            preg_match_all('/Hs::(?:scopeQuery|canAccess)\([^;]*?,\s*\'([a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+)\'/', $src, $m2);
            foreach (array_merge($m1[1], $m2[1]) as $k) {
                $used[$k][] = $rel;
            }
        }
        // 前端 v-can / store.can
        foreach (PipelineFiles::listFiles($root.'/web/src/pages') as $f) {
            $src = (string) file_get_contents($root.'/web/src/pages/'.$f);
            preg_match_all('/(?:v-can=|\.can\()\s*[\'"]\'?([a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+)/', $src, $m3);
            foreach ($m3[1] as $k) {
                $used[$k][] = 'web/src/pages/'.$f;
            }
        }
        foreach ($used as $k => $where) {
            if (! isset($declared[$k])) {
                $problems[] = "权限点 {$k} 被引用（".implode(', ', array_unique($where)).'）但 hardsys.json 没有声明';
                array_push($files, ...$where);
            }
        }
        $unused = array_diff(array_keys($declared), array_keys($used));
        $detail = $problems === []
            ? count($declared).' 个权限点与路由 / 控制器一致'.($unused !== [] ? '（声明了但没人用：'.implode(', ', $unused).'）' : '')
            : "路由 ↔ 权限点不一致：\n- ".implode("\n- ", $problems);

        return ['ok' => $problems === [], 'detail' => $detail, 'files' => $problems === [] ? [] : $files];
    }

    /** @return array{ok: bool, detail: string, files: list<string>} */
    private function tsc(string $root): array
    {
        $r = $this->tools->vueTsc($root);
        if ($r->ok()) {
            return ['ok' => true, 'detail' => 'vue-tsc 通过', 'files' => []];
        }
        $out = Toolbox::trim($r->out()."\n".$r->err(), $root.'/web');

        return ['ok' => false, 'detail' => "vue-tsc 报错（src/hs/* 是壳文件不可改，报错指向它们时改你这边的用法）：\n{$out}", 'files' => Toolbox::filesIn($out, $root)];
    }

    /** @return array{ok: bool, detail: string, files: list<string>} */
    private function vite(string $root): array
    {
        $r = $this->tools->viteBuild($root);
        if ($r->ok() && is_file($root.'/public/index.html')) {
            return ['ok' => true, 'detail' => 'vite build 通过', 'files' => []];
        }
        $out = Toolbox::trim($r->out()."\n".$r->err(), $root.'/web');

        return ['ok' => false, 'detail' => "vite build 失败：\n".($out !== '' ? $out : '没有产出 public/index.html'), 'files' => Toolbox::filesIn($out, $root)];
    }

    /** @return array{ok: bool, detail: string, files: list<string>} */
    private function phpunit(string $root): array
    {
        if (! $this->tools->hostToolchainEnabled()) {
            return ['ok' => true, 'skipped' => true, 'detail' => '已跳过：宿主机工具链关闭（HS_HOST_TOOLCHAIN=false），不在宿主机执行生成的测试；运行期验证以沙箱冒烟为准', 'files' => []];
        }
        $r = $this->tools->phpunit($root);
        if ($r->ok()) {
            preg_match('/OK \((\d+) tests?, (\d+) assertions?\)/', $r->out(), $m);

            return ['ok' => true, 'detail' => isset($m[1]) ? "phpunit 通过：{$m[1]} 个测试 {$m[2]} 个断言" : 'phpunit 通过', 'files' => []];
        }
        $out = Toolbox::trim($r->out()."\n".$r->err(), $root, 120, 12000);
        $files = Toolbox::filesIn($out, $root);
        // 失败的测试文件本身也要给模型（断言期望写错和实现写错一样常见）
        preg_match_all('/Tests\\\\Biz\\\\([A-Za-z0-9_]+)::/', $out, $tm);
        foreach (array_unique($tm[1]) as $t) {
            $files[] = "tests/Biz/{$t}.php";
        }

        return ['ok' => false, 'detail' => "phpunit 失败（tests/Hs 是 base-kit 自带的，失败说明业务代码破坏了壳的约定；tests/Biz 是你写的）：\n{$out}", 'files' => $files];
    }

    /** 生成的 PHP 文件（不含 base-kit 自带） @return list<string> */
    private function generatedPhp(string $root): array
    {
        $out = [];
        foreach (PipelineFiles::listFiles($root, ['vendor', 'node_modules', '.git', 'web', 'public', 'storage', 'bootstrap']) as $rel) {
            if (str_ends_with($rel, '.php') && ! $this->files->isLocked($rel) && $this->files->matchesAny($rel, $this->files->allowedGlobs())) {
                $out[] = $rel;
            }
        }

        return $out;
    }
}
