<?php

/*
 * php -S 路由器（ai-locked）。沙箱内：PHP_CLI_SERVER_WORKERS=4 php -S 0.0.0.0:8080 server.php
 *
 *  - 网关把 /hs/{slug}/... 原样转过来；HS_BASE_PATH=/hs/{slug}。
 *  - 静态文件：去掉前缀后落在 public/ 下的文件直接吐（限制在 public/ 内，不跟随 ..）。
 *  - 其它交给 Laravel；通过设置 SCRIPT_NAME=/hs/{slug}/index.php 让 Laravel 自己算出 baseUrl，
 *    这样 $request->path() 不带前缀、$request->getRequestUri() 仍是网关签名时的完整 URI。
 */
$base = rtrim((string) getenv('HS_BASE_PATH'), '/');
$uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$public = __DIR__.'/public';

$rel = $uri;
if ($base !== '' && str_starts_with($uri, $base.'/')) {
    $rel = substr($uri, strlen($base));
} elseif ($base !== '' && $uri === $base) {
    header('Location: '.$base.'/', true, 302);
    exit;
}

if ($rel !== '/' && $rel !== '' && ! str_contains($rel, '..')) {
    $file = realpath($public.$rel);
    if ($file !== false && is_file($file) && str_starts_with($file, realpath($public).DIRECTORY_SEPARATOR) && ! str_ends_with($file, '.php')) {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $types = [
            'js' => 'text/javascript', 'mjs' => 'text/javascript', 'css' => 'text/css', 'html' => 'text/html; charset=utf-8',
            'json' => 'application/json', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2',
            'ttf' => 'font/ttf', 'map' => 'application/json', 'txt' => 'text/plain; charset=utf-8',
        ];
        header('Content-Type: '.($types[$ext] ?? 'application/octet-stream'));
        header('X-Content-Type-Options: nosniff');
        // 带 hash 的构建产物长缓存，index.html 不缓存
        $hashed = str_starts_with($rel, '/assets/') && preg_match('/-[A-Za-z0-9_-]{8,}\.[a-z0-9]+$/', basename($file));
        header('Cache-Control: '.($hashed ? 'public, max-age=31536000, immutable' : 'no-store'));
        header('Content-Length: '.filesize($file));
        readfile($file);
        exit;
    }
}

$_SERVER['SCRIPT_NAME'] = $base.'/index.php';
$_SERVER['PHP_SELF'] = $base.'/index.php';
$_SERVER['SCRIPT_FILENAME'] = $public.'/index.php';
require $public.'/index.php';
