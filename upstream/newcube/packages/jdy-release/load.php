<?php

/* 共用包 jdy-release（契约 product/67）的入口：只登记自动加载。写法同 jdy-internal-guard：各服务在 bootstrap/app.php 里 require_once。 */

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Jdy2\\Release\\';
    if (! str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    if (is_file($file)) {
        require_once $file;
    }
});
