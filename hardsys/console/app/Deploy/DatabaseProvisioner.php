<?php

namespace App\Deploy;

use App\Models\HsSystem;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * 每套系统一个库 + 一个只对自己库有权的 MySQL 用户（方案 §4.1「自己的库」）。
 * 用的是 jdy2_hsadmin（只对 jdy2\_hs\_% 有 ALL WITH GRANT OPTION + CREATE USER），建不了别的库、碰不到现网库。
 * 密码存在 hs_systems.settings.db_pass_enc（加密），重部署复用；用户的连接来源固定 127.0.0.1（经 socket 代理进来就是它）。
 */
final class DatabaseProvisioner
{
    /** @param array<string, mixed> $cfg config('hardsys.deploy') */
    public function __construct(private readonly array $cfg) {}

    /** @return array{database:string, username:string, password:string} */
    public function ensure(HsSystem $system): array
    {
        $name = $this->dbName($system->slug);
        $user = $name;                       // 用户名同库名，最长 32（MySQL 限制），slug 最长 20 时不会超
        if (strlen($user) > 32) {
            throw new RuntimeException("slug 太长，MySQL 用户名超过 32：{$user}");
        }
        $settings = (array) ($system->settings ?? []);
        if (empty($settings['db_pass_enc'])) {
            $settings['db_pass_enc'] = Crypt::encryptString(Str::random(32));
            $system->settings = $settings;
            $system->save();
        }
        $pass = Crypt::decryptString((string) $settings['db_pass_enc']);

        if ($this->cfg['db_admin_user'] === '') {
            // 本地 / 测试：没有管理账号就不建（sqlite 单测路径）
            return ['database' => $name, 'username' => $user, 'password' => $pass];
        }

        $conn = $this->admin();
        // 账号语句（CREATE USER / ALTER USER / GRANT）里的 'user'@'host' 不是字面量，不能用 ? 占位；
        // 名字已由 dbName() 的 slug 正则保证只含 [a-z0-9_]，host 是配置常量，密码走 PDO::quote。
        $pdo = $conn->getPdo();
        $qName = '`'.str_replace('`', '', $name).'`';
        $qPass = $pdo->quote($pass);
        $conn->statement("CREATE DATABASE IF NOT EXISTS {$qName} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        // MySQL 8：管理账号持有的是通配授权（jdy2\_hs\_% WITH GRANT OPTION），它不能对「具体库名」转授
        // （ERROR 1044），但能对「转义后的模式」转授 —— jdy2\_hs\_safety 里 \_ 是字面下划线，只匹配这一个库。
        // 不 FLUSH PRIVILEGES：账号语句即时生效，而 FLUSH 需要全局 RELOAD 权限，管理账号故意没有。
        $qPattern = '`'.str_replace('_', '\\_', str_replace('`', '', $name)).'`';
        // 连接经 systemd-socket-proxyd 从 127.0.0.1 进来，MySQL 没开 skip_name_resolve 时会把它解析成 localhost，
        // 所以 127.0.0.1 与 localhost 两个 host 都建（都只是本机回环，外部进不来）。
        // 认证插件用 mysql_native_password：沙箱经 unix socket → systemd-socket-proxyd → TCP 连库，客户端以为是「安全通道」
        // 会把明文口令直接发给 caching_sha2_password，而服务端看到的是非 TLS 的 TCP，按 RSA 密文去解 → 1045。
        // native 插件没有这套握手，中继两端一致。（口令本身只在本机回环上走。）
        $plugin = preg_replace('/[^a-z0-9_]/', '', (string) ($this->cfg['db_auth_plugin'] ?? 'mysql_native_password'));
        $with = $plugin !== '' ? "IDENTIFIED WITH {$plugin} BY {$qPass}" : "IDENTIFIED BY {$qPass}";
        foreach ($this->grantHosts() as $host) {
            $acct = $pdo->quote($user).'@'.$pdo->quote($host);
            $conn->statement("CREATE USER IF NOT EXISTS {$acct} {$with}");
            $conn->statement("ALTER USER {$acct} {$with}");
            $conn->statement("GRANT ALL PRIVILEGES ON {$qPattern}.* TO {$acct}");
        }

        return ['database' => $name, 'username' => $user, 'password' => $pass];
    }

    public function dbName(string $slug): string
    {
        if (! preg_match('/^[a-z][a-z0-9-]{1,19}$/', $slug)) {
            throw new RuntimeException("非法 slug：{$slug}");
        }

        return (string) $this->cfg['db_prefix'].str_replace('-', '_', $slug);
    }

    /** @return list<string> */
    private function grantHosts(): array
    {
        $hosts = $this->cfg['db_grant_hosts'] ?? [$this->cfg['db_grant_host'] ?? '127.0.0.1'];

        return array_values(array_unique(array_map('strval', (array) $hosts)));
    }

    private function admin(): Connection
    {
        config(['database.connections.hsadmin' => [
            'driver' => 'mysql',
            'host' => (string) $this->cfg['db_host'],
            'port' => 3306,
            'database' => 'information_schema',
            'username' => (string) $this->cfg['db_admin_user'],
            'password' => (string) $this->cfg['db_admin_pass'],
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ]]);
        DB::purge('hsadmin');

        return DB::connection('hsadmin');
    }
}
