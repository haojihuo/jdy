<?php

/**
 * MK 测试引导：phpunit.xml 只收 tests/Unit（不改它），市场测试这样跑：
 *   vendor/bin/phpunit --bootstrap tests/Market/bootstrap.php tests/Market
 * vendor 来自 installer-service（cp -a，不软链）；kit 的 src / tests 以 prepend 方式注册，保证用的是本目录的代码。
 */
$candidates = [__DIR__.'/../../vendor/autoload.php', (string) getenv('KIT_VENDOR_AUTOLOAD')];
$loader = null;
foreach ($candidates as $c) {
    if ($c !== '' && is_file($c)) {
        $loader = require $c;
        break;
    }
}
if ($loader === null) {
    fwrite(STDERR, "找不到 vendor/autoload.php（设 KIT_VENDOR_AUTOLOAD）\n");
    exit(2);
}
// installer-service 的 vendor 可能是 classmap-authoritative（PSR-4 追加无效），这里自己注册一个前置加载器
spl_autoload_register(static function (string $class): void {
    foreach (['Jdy2\\TenantKit\\Tests\\' => __DIR__.'/../', 'Jdy2\\TenantKit\\' => __DIR__.'/../../src/'] as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $f = $dir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($f)) {
                require $f;
            }

            return;
        }
    }
}, true, true);
