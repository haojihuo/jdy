<?php
/**
 * S2 区块库命令行自检（S1 应用未就绪时使用）。
 * 用法：php run.php --autoload=<含 laravel/framework 的 vendor/autoload.php> [--gallery=<输出目录>] [--cache=<编译缓存目录>]
 */
$opt = getopt('', ['autoload:', 'gallery::', 'cache::', 'dump::', 's1::']);
require $opt['autoload'];
foreach (['SiteRenderHelper', 'RichTextFilter', 'MiniRenderer', 'SchemaCheck', 'SectionsSuite', 'Gallery'] as $c) {
    require_once __DIR__ . "/$c.php";
}
use Tests\Feature\SectionsKit\{SectionsSuite, Gallery, MiniRenderer};

// --s1=<site-service 根目录>：用 S1 正式的 RenderHelper 当 $h（联调；不需要数据库）
if (!empty($opt['s1'])) {
    $root = rtrim($opt['s1'], '/');
    spl_autoload_register(function ($c) use ($root) {
        if (str_starts_with($c, 'App\\')) {
            $f = $root . '/app/' . str_replace('\\', '/', substr($c, 4)) . '.php';
            if (is_file($f)) {
                require $f;
            }
        }
    });
    MiniRenderer::$helperFactory = function (array $site) {
        $pages = ['home' => ''];
        $walk = function ($items) use (&$walk, &$pages) {
            foreach ($items as $n) {
                if (!empty($n['page']) && $n['page'] !== 'home') { $pages[$n['page']] = $n['page']; }
                $walk($n['children'] ?? []);
            }
        };
        $walk($site['nav'] ?? []);
        foreach (['cases', 'news', 'contact', 'about', 'services', 'disclosure', 'jobs'] as $k) { $pages[$k] ??= $k; }
        return new \App\Site\Render\RenderHelper('./', $pages, [], (array) ($site['api'] ?? []));
    };
    echo "helper                App\\Site\\Render\\RenderHelper (S1)" . PHP_EOL;
}

$res = realpath(__DIR__ . '/../../../resources');
$suite = new SectionsSuite($res, $opt['cache'] ?? sys_get_temp_dir() . '/s2-blade-cache');
$fail = 0;
$report = function (string $name, array $errs, string $extra = '') use (&$fail) {
    echo str_pad($name, 22) . (count($errs) ? 'FAIL ' . count($errs) : 'OK') . ($extra ? "  ($extra)" : '') . PHP_EOL;
    foreach (array_slice($errs, 0, 40) as $e) {
        echo '   - ' . $e . PHP_EOL;
    }
    $fail += count($errs);
};
$report('structure', $suite->checkStructure(), count($suite->r->sectionTypes()) . ' sections');
$report('templates', $suite->checkTemplates());
$report('fixtures/schema', $suite->checkFixtures());
[$n, $errs] = $suite->renderMatrix();
$report('render matrix', $errs, "$n renders");
[$n, $errs] = $suite->xss();
$report('xss', $errs, "$n cases");
if (!empty($opt['gallery'])) {
    $files = (new Gallery($suite))->build($opt['gallery']);
    echo 'gallery               ' . count($files) . ' files -> ' . $opt['gallery'] . PHP_EOL;
}
exit($fail ? 1 : 0);
