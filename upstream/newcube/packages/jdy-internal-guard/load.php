<?php

/*
 * 共用包 jdy-internal-guard 的入口：只登记自动加载。
 *
 * 各服务在 bootstrap/app.php 里 require 这个文件（每次启动都会执行；不能放 bootstrap/providers.php，
 * 那个文件在开了配置缓存时不执行，会找不到类），再在 bootstrap/providers.php 里登记 Provider。
 * 这样不用改 composer.json，也不用重新生成自动加载文件。
 */

declare(strict_types=1);

if (! class_exists(\Jdy2\InternalGuard\InternalGuard::class)) {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Jdy2\\InternalGuard\\';
        if (! str_starts_with($class, $prefix)) {
            return;
        }
        $file = __DIR__.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}
