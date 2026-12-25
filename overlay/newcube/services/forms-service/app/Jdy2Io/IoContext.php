<?php

namespace App\Jdy2Io;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MongoDB\Driver\Manager;

/**
 * jdy2 overlay（第四波 Z1）：一次导入 / 导出请求的上下文——谁、哪个企业、哪张表单（最新定义）、数据权限。
 *
 * 只接受网关算好权限的请求（X-Form-Access-Enforce: 1）：导入导出是给页面用的，不给直连的内部调用方用，
 * 不带权限头一律 403，不会像上游实例接口那样「不带头 = 不设限」。
 * 企业、用户只认网关改写过的 X-Company-Id / X-User-Id；X-User-Id 不给缺省值（上游缺省是 5）。
 * 是否「表单管理员」（导出权限用）只认网关算好的 X-Jdy2-Io-Admin（网关不转发客户端自带的同名头）。
 */
final class IoContext
{
    public int $companyId = 0;

    public int $userId = 0;

    /** 请求头里的 X-System-Id（应用隔离模式下定位表名用；旧模式 0） */
    public int $headerSystemId = 0;

    public int $systemId = 0;

    public int $columnId = 0;

    /** 请求里给的定义号（数据管理页当前用的那一版） */
    public int $requestDefinitionId = 0;

    /** 这个栏目最新一版定义（导入写入、字段清单都按它） */
    public int $definitionId = 0;

    public string $nodeType = '';

    public string $formTitle = '';

    public string $dbName = '';

    public string $conn = TenantConnectionManager::MYSQL_CONNECTION;

    /** @var array{data_scope: ?string, created_by_user_ids: ?list<int>, can_create: bool, can_read: bool, can_mutate: bool, is_super_admin: bool} */
    public array $access = [];

    public bool $isAdmin = false;

    public FieldCatalog $catalog;

    public static function fromRequest(Request $request): self
    {
        $ctx = new self;
        $ctx->companyId = (int) $request->headers->get('X-Company-Id', 0);
        $ctx->userId = (int) $request->headers->get('X-User-Id', 0);
        if ($ctx->companyId <= 0 || $ctx->userId <= 0) {
            throw new IoRejected(422, 'MISSING_IDENTITY', '缺少企业或用户信息');
        }
        if ((string) $request->headers->get('X-Form-Access-Enforce', '') !== '1') {
            throw new IoRejected(403, 'FORM_IO_ACCESS_REQUIRED', '导入导出只能经网关调用');
        }
        $ctx->access = self::parseAccess($request);
        $ctx->isAdmin = (string) $request->headers->get('X-Jdy2-Io-Admin', '') === '1';
        $ctx->headerSystemId = (int) $request->headers->get('X-System-Id', 0);
        $ctx->requestDefinitionId = (int) $request->input('definition_id', 0);
        if ($ctx->requestDefinitionId <= 0) {
            throw new IoRejected(422, 'VALIDATION_FAILED', 'definition_id 必填');
        }
        if (! config('tenant.enabled')) {
            throw new IoRejected(503, 'TENANT_DISABLED', 'tenant mode disabled for this service');
        }
        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            throw new IoRejected(503, 'MONGO_UNAVAILABLE', 'mongodb extension not installed or mongodb disabled');
        }
        $ctx->load();
        // 权限头是网关按 system_id + column_id 算的：必须声明且和定义真实所属的栏目一致（不像上游那样不声明就放过）
        if ((int) $request->input('system_id', 0) !== $ctx->systemId || (int) $request->input('column_id', 0) !== $ctx->columnId) {
            throw new IoRejected(403, 'FORM_ACCESS_SCOPE_MISMATCH', '权限与表单不对应');
        }

        return $ctx;
    }

    /** 和上游 FormInstancesController::parseAccessFromRequest 同一个口径 */
    private static function parseAccess(Request $request): array
    {
        $rawIds = trim((string) $request->headers->get('X-Form-Created-By-In', ''));
        if (strtolower($rawIds) === 'null' || $rawIds === '*') {
            $ids = null;
        } elseif ($rawIds === '') {
            $ids = [];
        } else {
            $ids = array_values(array_unique(array_filter(
                array_map(static fn ($v) => (int) trim($v), explode(',', $rawIds)),
                static fn (int $id) => $id > 0
            )));
        }

        return [
            'data_scope' => ($s = trim((string) $request->headers->get('X-Form-Data-Scope', ''))) !== '' ? $s : null,
            'created_by_user_ids' => $ids,
            'can_create' => (string) $request->headers->get('X-Form-Can-Create', '0') === '1',
            'can_read' => (string) $request->headers->get('X-Form-Can-Read', '0') === '1',
            'can_mutate' => (string) $request->headers->get('X-Form-Can-Mutate', '0') === '1',
            'is_super_admin' => (string) $request->headers->get('X-Form-Is-Super-Admin', '0') === '1',
        ];
    }

    private function load(): void
    {
        $connections = app(TenantConnectionManager::class);
        $names = app(AppObjectNames::class);
        $connections->configureMysql($this->companyId);
        $this->dbName = $connections->tenantMysqlDatabaseName($this->companyId);

        $defTable = $names->formDefinitions($this->headerSystemId);
        if (! Schema::connection($this->conn)->hasTable($defTable)) {
            throw new IoRejected(422, 'DEFINITION_NOT_FOUND', 'definition_id not found');
        }
        $def = DB::connection($this->conn)->table($defTable)->where('id', $this->requestDefinitionId)->first();
        if ($def === null || (int) ($def->system_id ?? 0) <= 0 || (int) ($def->column_id ?? 0) <= 0) {
            throw new IoRejected(422, 'DEFINITION_NOT_FOUND', 'definition_id not found');
        }
        $this->systemId = (int) $def->system_id;
        $this->columnId = (int) $def->column_id;

        $latest = DB::connection($this->conn)->table($defTable)
            ->where('system_id', $this->systemId)->where('column_id', $this->columnId)
            ->orderByDesc('id')->first();
        $latest ??= $def;
        $this->definitionId = (int) $latest->id;

        $schema = [];
        $oid = (string) ($latest->mongo_object_id ?? '');
        if (strlen($oid) === 24 && ctype_xdigit($oid)) {
            $doc = app(TenantMongoWriter::class)->findOneById($this->dbName, $names->mongoFormSchemas($this->headerSystemId), $oid);
            $schema = is_array($doc['schema'] ?? null) ? $doc['schema'] : [];
        }
        $fieldSchema = is_array($schema['fieldSchema'] ?? null) ? $schema['fieldSchema'] : [];
        $this->catalog = new FieldCatalog($fieldSchema, $this->isAdmin);
        if (\App\Jdy2Counter\CounterBook::mode($this->companyId) !== 'off') { // jdy2-counter: 被加减的数不从表格收
            $this->catalog->computed = array_map(static fn (object $f): string => (string) $f->field, \App\Jdy2Counter\CounterGuard::controlled($this->conn, $this->systemId, $this->columnId));
        }

        $columnName = '';
        $colTable = $names->columns($this->headerSystemId);
        if (Schema::connection($this->conn)->hasTable($colTable)) {
            $col = DB::connection($this->conn)->table($colTable)->where('id', $this->columnId)->first();
            if ($col === null || ! empty($col->deleted_at)) {
                throw new IoRejected(404, 'COLUMN_NOT_FOUND', '表单栏目不存在或已删除');
            }
            $this->nodeType = (string) ($col->node_type ?? '');
            $columnName = trim((string) ($col->name ?? ''));
        }
        $title = is_array($schema['formSchema'] ?? null) ? trim((string) ($schema['formSchema']['title'] ?? '')) : '';
        $this->formTitle = $columnName !== '' ? $columnName : ($title !== '' ? $title : trim((string) ($latest->title ?? '表单')));
    }

    public function isFlowForm(): bool
    {
        return $this->nodeType === 'flow_form';
    }

    /** 这条记录（按创建人）在当前用户的数据范围里吗 */
    public function inScope(int $createdBy): bool
    {
        $ids = $this->access['created_by_user_ids'] ?? null;
        if ($ids === null) {
            return true;
        }

        return in_array($createdBy, $ids, true);
    }

    /** 能导出吗：能看列表，且（设置为管理员可导出时）是管理员 */
    public function canExport(string $scope): bool
    {
        if (! ($this->access['can_read'] ?? false)) {
            return false;
        }

        return $scope === 'readers' || $this->isAdmin;
    }

    public function canImport(): bool
    {
        return ($this->access['can_create'] ?? false) && ! $this->isFlowForm();
    }

    public function indexTable(): string
    {
        return app(AppObjectNames::class)->formInstancesIndex($this->headerSystemId);
    }

    public function instancesColl(): string
    {
        return app(AppObjectNames::class)->mongoFormInstances($this->headerSystemId);
    }

    /** 重新连上本企业的库（上游 store / updateInstance 用完会 purge 连接） */
    public function reconnect(): void
    {
        app(TenantConnectionManager::class)->configureMysql($this->companyId);
    }
}
