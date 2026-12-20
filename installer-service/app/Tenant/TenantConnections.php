<?php

namespace App\Tenant;

use App\Support\InstallerException;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Store\DocumentStore;
use Jdy2\TenantKit\Store\MongoDocumentStore;
use Jdy2\TenantKit\Store\TableNames;
use PDO;

/**
 * 租户库连接（账号 jdy2_installer_rw）。
 * 正式企业库：账号本身只有 SELECT —— 读出 / 快照 / 冲突检测只读；**回写生产不走这里**（见 HttpProductionWriter）。
 * 沙箱库：克隆前由授权助手授读写，克隆器直接写（P5 §3.3）。
 */
class TenantConnections
{
    /** @var array<int, Db> */
    private array $dbs = [];

    public function db(int $companyId): Db
    {
        if ($companyId <= 0) {
            throw new InstallerException('VALIDATION_FAILED', '企业编号不对', 422);
        }
        if (! isset($this->dbs[$companyId])) {
            $c = config('installer.tenant');
            $name = $c['prefix'].$companyId;
            try {
                $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], $c['port'], $name), (string) $c['username'], (string) $c['password'], [PDO::ATTR_TIMEOUT => 10]);
            } catch (\PDOException $e) {
                throw new InstallerException('UPSTREAM_UNAVAILABLE', '连不上租户库 '.$name.'：'.$e->getMessage(), 503, ['service' => 'mysql']);
            }
            $this->dbs[$companyId] = new Db($pdo, $name);
        }

        return $this->dbs[$companyId];
    }

    public function docs(int $companyId): DocumentStore
    {
        if (! extension_loaded('mongodb')) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', 'PHP 没有 mongodb 扩展，读不了表单定义正文', 503, ['service' => 'mongodb']);
        }

        return MongoDocumentStore::connect((string) config('installer.tenant.mongodb_uri'), config('installer.tenant.prefix').$companyId);
    }

    public function names(): TableNames
    {
        return new TableNames((bool) config('installer.tenant.forms_per_app'), (bool) config('installer.tenant.print_per_app'));
    }

    /** 授权后要重新连（旧连接的权限缓存在会话里） */
    public function forget(int $companyId): void
    {
        unset($this->dbs[$companyId]);
    }
}
