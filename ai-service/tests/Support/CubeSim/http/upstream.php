<?php

/**
 * 真 HTTP 走查用的假业务服务（账号、企业、表单、审批）：php -S 127.0.0.1:<端口> upstream.php。状态存在 CUBE_WORLD_FILE。
 * 只给 walk.php 用；/_world 能随意改状态，所以只许听本机。
 */

use Tests\Support\CubeSim\CubeWorld;

require_once __DIR__.'/../CubeWorld.php';

$lock = fopen(getenv('CUBE_WORLD_FILE'), 'c+');
flock($lock, LOCK_EX);
$world = new CubeWorld;
$world->s = json_decode((string) stream_get_contents($lock), true) ?: $world->s;
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$in = (array) json_decode((string) file_get_contents('php://input'), true) + $_GET;

if ($path === '/_world') {
    if (isset($in['s'])) {
        $world->s = $in['s'];
    }
    [$status, $body] = [200, $world->s];
} elseif (str_ends_with($path, '/auth/me')) {
    $id = preg_match('/^Bearer u(\d+)$/', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $m) === 1 ? (int) $m[1] : 0;
    $u = $world->s['users'][$id] ?? null;
    [$status, $body] = $u === null ? [401, ['message' => 'Unauthenticated.']] : [200, ['user_id' => $id, 'company_id' => $u['company'], 'username' => 'u'.$id, 'company_status' => 'active', 'identity' => '']];
} else {
    [$status, $body] = $world->handle($_SERVER['REQUEST_METHOD'], $path, $in, (int) ($_SERVER['HTTP_X_COMPANY_ID'] ?? 0), (int) ($_SERVER['HTTP_X_USER_ID'] ?? 0));
}
ftruncate($lock, 0);
rewind($lock);
fwrite($lock, (string) json_encode($world->s, JSON_UNESCAPED_UNICODE));
fclose($lock);
http_response_code($status);
header('Content-Type: application/json');
echo json_encode($body, JSON_UNESCAPED_UNICODE);
