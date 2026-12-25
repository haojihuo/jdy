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

    /**
     * 拆完回查：还剩哪种库。空数组 = 都没了。查询本身失败会抛出，调用方不能当成「没了」。
     *
     * @return list<string>
     */
    public function remaining(string $db): array
    {
        $left = [];
        $rows = DB::connection((string) config('tenant.mysql_template_connection', 'mysql'))
            ->select('SELECT SCHEMA_NAME AS n FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$db]);
        if ($rows !== []) {
            $left[] = 'mysql';
        }
        $manager = $this->mongo();
        if ($manager !== null) {
            $commandClass = 'MongoDB\\Driver\\Command';
            // 直接看这个库里有没有集合：账号没有列库权限时，listDatabases 会漏报，误当成「没了」
            if ($manager->executeCommand($db, new $commandClass(['listCollections' => 1, 'nameOnly' => true]))->toArray() !== []) {
                $left[] = 'mongodb';
            }
        }

        return $left;
    }

    private function dropMongo(string $db): void
    {
        $manager = $this->mongo();
        if ($manager === null) {
            return;
        }
        $commandClass = 'MongoDB\\Driver\\Command';
        $manager->executeCommand($db, new $commandClass(['dropDatabase' => 1]));
    }

    public function mongo(): ?object
    {
        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists('MongoDB\\Driver\\Manager')) {
            return null;
        }
        $cfg = (array) config('tenant.mongodb', []);
        $auth = ($cfg['username'] ?? '') !== '' ? rawurlencode((string) $cfg['username']).':'.rawurlencode((string) ($cfg['password'] ?? '')).'@' : '';
        $uri = 'mongodb://'.$auth.($cfg['host'] ?? '127.0.0.1').':'.(int) ($cfg['port'] ?? 27017).($auth !== '' ? '/?authSource='.rawurlencode((string) ($cfg['auth_db'] ?? 'admin')) : '');
        $managerClass = 'MongoDB\\Driver\\Manager';

        return new $managerClass($uri);
    }
}
