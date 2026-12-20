<?php

namespace App\Support\Jdy2\Sandbox;

use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件（合作伙伴 G 包）：删沙箱租户库（MySQL + Mongo）。单独成类以便测试替换；
 * 调用方（销毁接口）已确认这是登记在册的沙箱、库名是「前缀 + 沙箱 id」。
 */
class SandboxDatabases
{
    public function drop(string $db): void
    {
        DB::connection((string) config('tenant.mysql_template_connection', 'mysql'))->statement('DROP DATABASE IF EXISTS `'.str_replace('`', '', $db).'`');
        $this->dropMongo($db);
    }

    private function dropMongo(string $db): void
    {
        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists('MongoDB\\Driver\\Manager')) {
            return;
        }
        $cfg = (array) config('tenant.mongodb', []);
        $auth = ($cfg['username'] ?? '') !== '' ? rawurlencode((string) $cfg['username']).':'.rawurlencode((string) ($cfg['password'] ?? '')).'@' : '';
        $uri = 'mongodb://'.$auth.($cfg['host'] ?? '127.0.0.1').':'.(int) ($cfg['port'] ?? 27017).($auth !== '' ? '/?authSource='.rawurlencode((string) ($cfg['auth_db'] ?? 'admin')) : '');
        $managerClass = 'MongoDB\\Driver\\Manager';
        $commandClass = 'MongoDB\\Driver\\Command';
        (new $managerClass($uri))->executeCommand($db, new $commandClass(['dropDatabase' => 1]));
    }
}
