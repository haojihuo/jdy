<?php
// 端到端冒烟：连的是 /tmp/jdy2-fix-C 里临时起的一次性 MySQL（只有套接字）和 mongod（37017），不是线上的库
require __DIR__.'/lib.php';
function bootE2e(string $base) {
    $app = boot($base);
    config([
        'database.default' => 'mysql',
        'database.connections.mysql.host' => '',
        'database.connections.mysql.unix_socket' => '/tmp/jdy2-fix-C/my/run/s.sock',
        'database.connections.mysql.username' => 'root',
        'database.connections.mysql.password' => '',
        'database.connections.mysql.database' => 'smoke',
        'tenant.enabled' => true,
        'tenant.mongodb_enabled' => true,
        'tenant.mongodb.host' => '127.0.0.1',
        'tenant.mongodb.port' => 37017,
        'tenant.mongodb.username' => null,
        'tenant.mongodb.password' => null,
    ]);
    Illuminate\Support\Facades\DB::purge('mysql');
    return $app;
}
