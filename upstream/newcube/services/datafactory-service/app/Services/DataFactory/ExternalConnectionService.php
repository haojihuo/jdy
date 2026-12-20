<?php

namespace App\Services\DataFactory;

use App\Models\DfExternalConnection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * 远程数据库连接 CRUD（多租户：app_id + company_id）。
 */
final class ExternalConnectionService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(int $appId, ?int $companyId, ?string $keyword = null): array
    {
        $q = DfExternalConnection::query()
            ->where('app_id', $appId)
            ->where('status', 1)
            ->orderByDesc('id');
        if ($companyId !== null) {
            $q->where(function ($w) use ($companyId) {
                $w->where('company_id', $companyId); // jdy2-audit: Z-081 strict company
            });
        }
        if ($keyword !== null && trim($keyword) !== '') {
            $kw = '%'.trim($keyword).'%';
            $q->where(function ($w) use ($kw) {
                $w->where('connection_name', 'like', $kw)
                    ->orWhere('host', 'like', $kw);
            });
        }

        return $q->get()->map(fn (DfExternalConnection $c) => $this->toApi($c))->values()->all();
    }

    public function findForApp(int $appId, int $connectionId, ?int $companyId): DfExternalConnection
    {
        $q = DfExternalConnection::query()
            ->where('id', $connectionId)
            ->where('app_id', $appId);
        if ($companyId !== null) {
            $q->where(function ($w) use ($companyId) {
                $w->where('company_id', $companyId); // jdy2-audit: Z-081 strict company
            });
        }
        $row = $q->first();
        if (! $row) {
            throw (new ModelNotFoundException())->setModel(DfExternalConnection::class, [$connectionId]);
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(int $appId, ?int $companyId, array $input): array
    {
        $name = trim((string) ($input['connection_name'] ?? ''));
        $host = trim((string) ($input['host'] ?? ''));
        $user = trim((string) ($input['username'] ?? ''));
        $password = (string) ($input['password'] ?? '');
        $port = (int) ($input['port'] ?? 3306);
        $defaultDb = isset($input['default_database']) ? trim((string) $input['default_database']) : null;
        if ($defaultDb === '') {
            $defaultDb = null;
        }

        if ($name === '' || $host === '' || $user === '') {
            throw new \InvalidArgumentException('请填写连接名称、主机与用户名');
        }
        if ($defaultDb !== null) {
            DynamicMysqlConnection::assertSafeIdentifier($defaultDb, '默认数据库名');
        }

        $probe = new DfExternalConnection([
            'host' => $host,
            'port' => $port > 0 ? $port : 3306,
            'default_database' => $defaultDb,
            'username' => $user,
            'password_encrypted' => DynamicMysqlConnection::encryptPassword($password),
        ]);
        DynamicMysqlConnection::test($probe, $defaultDb);

        $row = DfExternalConnection::query()->create([
            'tenant_id' => null,
            'company_id' => $companyId,
            'app_id' => $appId,
            'connection_name' => $name,
            'db_type' => 'mysql',
            'host' => $host,
            'port' => $port > 0 ? $port : 3306,
            'default_database' => $defaultDb,
            'username' => $user,
            'password_encrypted' => DynamicMysqlConnection::encryptPassword($password),
            'extra_json' => is_array($input['extra_json'] ?? null) ? $input['extra_json'] : null,
            'status' => 1,
        ]);

        return $this->toApi($row);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(int $appId, int $connectionId, ?int $companyId, array $input): array
    {
        $row = $this->findForApp($appId, $connectionId, $companyId);

        $name = trim((string) ($input['connection_name'] ?? $row->connection_name));
        $host = trim((string) ($input['host'] ?? $row->host));
        $user = trim((string) ($input['username'] ?? $row->username));
        $port = (int) ($input['port'] ?? $row->port);
        $defaultDb = array_key_exists('default_database', $input)
            ? trim((string) $input['default_database'])
            : $row->default_database;
        if ($defaultDb === '') {
            $defaultDb = null;
        }

        $passwordPlain = null;
        if (array_key_exists('password', $input) && (string) $input['password'] !== '') {
            $passwordPlain = (string) $input['password'];
        }

        if ($defaultDb !== null) {
            DynamicMysqlConnection::assertSafeIdentifier($defaultDb, '默认数据库名');
        }

        \App\Support\Jdy2ExternalDbGuard::assertPasswordResubmitted($row, $host, $port > 0 ? $port : 3306, $user, $passwordPlain); // jdy2-audit: Z-042 resubmit password

        $probe = clone $row;
        $probe->host = $host;
        $probe->port = $port > 0 ? $port : 3306;
        $probe->default_database = $defaultDb;
        $probe->username = $user;
        if ($passwordPlain !== null) {
            $probe->password_encrypted = DynamicMysqlConnection::encryptPassword($passwordPlain);
        }
        DynamicMysqlConnection::test($probe, $defaultDb);

        $updates = [
            'connection_name' => $name,
            'host' => $host,
            'port' => $port > 0 ? $port : 3306,
            'default_database' => $defaultDb,
            'username' => $user,
        ];
        if ($passwordPlain !== null) {
            $updates['password_encrypted'] = DynamicMysqlConnection::encryptPassword($passwordPlain);
        }
        if (array_key_exists('extra_json', $input) && is_array($input['extra_json'])) {
            $updates['extra_json'] = $input['extra_json'];
        }
        $row->update($updates);

        return $this->toApi($row->fresh());
    }

    public function delete(int $appId, int $connectionId, ?int $companyId): void
    {
        $row = $this->findForApp($appId, $connectionId, $companyId);
        $row->update(['status' => 0]);
    }

    /**
     * 测试未保存的连接参数或已保存连接。
     *
     * @param  array<string, mixed>  $input
     */
    public function testPayload(int $appId, ?int $companyId, array $input): void
    {
        if (! empty($input['connection_id'])) {
            $conn = $this->findForApp($appId, (int) $input['connection_id'], $companyId);
            $db = isset($input['database_name']) ? trim((string) $input['database_name']) : $conn->default_database;
            DynamicMysqlConnection::test($conn, $db ?: null);

            return;
        }

        $host = trim((string) ($input['host'] ?? ''));
        $user = trim((string) ($input['username'] ?? ''));
        $password = (string) ($input['password'] ?? '');
        $port = (int) ($input['port'] ?? 3306);
        $db = isset($input['database_name']) ? trim((string) $input['database_name']) : null;
        if ($db === '') {
            $db = null;
        }

        $probe = new DfExternalConnection([
            'host' => $host,
            'port' => $port > 0 ? $port : 3306,
            'default_database' => $db,
            'username' => $user,
            'password_encrypted' => DynamicMysqlConnection::encryptPassword($password),
        ]);
        DynamicMysqlConnection::test($probe, $db);
    }

    /**
     * @return array<string, mixed>
     */
    private function toApi(DfExternalConnection $c): array
    {
        return [
            'id' => $c->id,
            'connection_name' => $c->connection_name,
            'db_type' => $c->db_type,
            'host' => $c->host,
            'port' => (int) $c->port,
            'default_database' => $c->default_database,
            'username' => $c->username,
            'has_password' => (string) ($c->password_encrypted ?? '') !== '',
            'status' => (int) $c->status,
            'updated_at' => optional($c->updated_at)->toDateTimeString(),
        ];
    }
}
