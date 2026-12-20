<?php

namespace Tests\Support;

use App\Tenant\TenantConnections;
use Jdy2\TenantKit\Store\ArrayDocumentStore;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Store\DocumentStore;
use Jdy2\TenantKit\Tests\Support\SqliteTenant;
use PDO;

/** 每个企业一个 SQLite 内存库 + 内存文档库（替代 MySQL / Mongo） */
final class FakeTenants extends TenantConnections
{
    /** @var array<int, Db> */
    public array $dbsById = [];

    /** @var array<int, ArrayDocumentStore> */
    public array $docsById = [];

    public function db(int $companyId): Db
    {
        if (! isset($this->dbsById[$companyId])) {
            $db = new Db(new PDO('sqlite::memory:'));
            SqliteTenant::create($db);
            $this->dbsById[$companyId] = $db;
        }

        return $this->dbsById[$companyId];
    }

    public function docs(int $companyId): DocumentStore
    {
        return $this->docsById[$companyId] ??= new ArrayDocumentStore();
    }

    public function forget(int $companyId): void {}
}
