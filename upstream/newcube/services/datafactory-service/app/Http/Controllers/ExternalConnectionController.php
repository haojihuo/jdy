<?php

namespace App\Http\Controllers;

use App\Services\DataFactory\DatabaseSchemaService;
use App\Services\DataFactory\DynamicMysqlConnection;
use App\Services\DataFactory\ExternalConnectionService;
use App\Support\DataFactoryCompany;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * 远程数据库连接管理（列表/新建/编辑/删除/测试/表与字段元数据）。
 */
class ExternalConnectionController extends Controller
{
    public function __construct(
        private readonly ExternalConnectionService $connections,
        private readonly DatabaseSchemaService $schema,
    ) {}

    public function index(Request $request)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'keyword' => ['nullable', 'string', 'max:128'],
        ]);
        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);

        $rows = $this->connections->list($appId, $companyId, $validated['keyword'] ?? null);

        return response()->json([
            'ok' => true,
            'message' => "\u{8fde}\u{63a5}\u{5217}\u{8868}\u{5df2}\u{83b7}\u{53d6}",
            'data' => $rows,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'connection_name' => ['required', 'string', 'max:128'],
            'host' => ['required', 'string', 'max:255'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'default_database' => ['nullable', 'string', 'max:128'],
            'username' => ['required', 'string', 'max:128'],
            'password' => ['required', 'string', 'max:512'],
            'extra_json' => ['nullable', 'array'],
        ]);
        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);

        try {
            $row = $this->connections->create($appId, $companyId, $validated);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage(), 'data' => null], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => '连接测试失败：'.\App\Support\Jdy2ExternalDbGuard::publicError($e), // jdy2-audit: Z-043 generic error (test)
                'data' => null,
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{8fde}\u{63a5}\u{5df2}\u{521b}\u{5efa}",
            'data' => $row,
        ], 201);
    }

    public function update(Request $request, int $connectionId)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'connection_name' => ['nullable', 'string', 'max:128'],
            'host' => ['nullable', 'string', 'max:255'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'default_database' => ['nullable', 'string', 'max:128'],
            'username' => ['nullable', 'string', 'max:128'],
            'password' => ['nullable', 'string', 'max:512'],
            'extra_json' => ['nullable', 'array'],
        ]);
        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);

        try {
            $row = $this->connections->update($appId, $connectionId, $companyId, $validated);
        } catch (ModelNotFoundException) {
            return response()->json(['ok' => false, 'message' => '连接不存在', 'data' => null], 404);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage(), 'data' => null], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => '连接测试失败：'.\App\Support\Jdy2ExternalDbGuard::publicError($e), // jdy2-audit: Z-043 generic error (test)
                'data' => null,
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{8fde}\u{63a5}\u{5df2}\u{66f4}\u{65b0}",
            'data' => $row,
        ]);
    }

    public function destroy(Request $request, int $connectionId)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);
        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);

        try {
            $this->connections->delete($appId, $connectionId, $companyId);
        } catch (ModelNotFoundException) {
            return response()->json(['ok' => false, 'message' => '连接不存在', 'data' => null], 404);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{8fde}\u{63a5}\u{5df2}\u{5220}\u{9664}",
            'data' => null,
        ]);
    }

    public function test(Request $request)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'connection_id' => ['nullable', 'integer', 'min:1'],
            'host' => ['nullable', 'string', 'max:255'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'database_name' => ['nullable', 'string', 'max:128'],
            'username' => ['nullable', 'string', 'max:128'],
            'password' => ['nullable', 'string', 'max:512'],
        ]);
        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);

        try {
            $this->connections->testPayload($appId, $companyId, $validated);
        } catch (ModelNotFoundException) {
            return response()->json(['ok' => false, 'message' => '连接不存在', 'data' => null], 404);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage(), 'data' => null], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => '连接测试失败：'.\App\Support\Jdy2ExternalDbGuard::publicError($e), // jdy2-audit: Z-043 generic error (test)
                'data' => null,
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{8fde}\u{63a5}\u{6d4b}\u{8bd5}\u{6210}\u{529f}",
            'data' => null,
        ]);
    }

    public function tables(Request $request, int $connectionId)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'database_name' => ['required', 'string', 'max:128'],
        ]);
        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);
        $databaseName = trim($validated['database_name']);

        try {
            $conn = $this->connections->findForApp($appId, $connectionId, $companyId);
            $tables = $this->schema->listTables($conn, $databaseName);
        } catch (ModelNotFoundException) {
            return response()->json(['ok' => false, 'message' => '连接不存在', 'data' => null], 404);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage(), 'data' => null], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => '读取表列表失败：'.\App\Support\Jdy2ExternalDbGuard::publicError($e), // jdy2-audit: Z-043 generic error (tables)
                'data' => null,
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{8868}\u{5217}\u{8868}\u{5df2}\u{83b7}\u{53d6}",
            'data' => [
                'connection_id' => $connectionId,
                'database_name' => $databaseName,
                'tables' => $tables,
            ],
        ]);
    }

    public function fields(Request $request, int $connectionId, string $table)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'database_name' => ['required', 'string', 'max:128'],
        ]);
        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);
        $databaseName = trim($validated['database_name']);
        $tableName = urldecode($table);

        try {
            DynamicMysqlConnection::assertSafeIdentifier($tableName, '表名');
            $conn = $this->connections->findForApp($appId, $connectionId, $companyId);
            $columns = $this->schema->listColumns($conn, $databaseName, $tableName);
            $fields = array_map(function (array $col) {
                return [
                    'column_name' => $col['column_name'],
                    'data_type' => $col['data_type'],
                    'column_type' => $col['column_type'],
                    'field_type' => DatabaseSchemaService::mapMysqlTypeToFieldType(
                        $col['data_type'],
                        $col['column_type'] ?? null,
                    ),
                    'is_nullable' => $col['is_nullable'],
                    'column_comment' => $col['column_comment'],
                    'ordinal_position' => $col['ordinal_position'],
                ];
            }, $columns);
        } catch (ModelNotFoundException) {
            return response()->json(['ok' => false, 'message' => '连接不存在', 'data' => null], 404);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage(), 'data' => null], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => '读取字段失败：'.\App\Support\Jdy2ExternalDbGuard::publicError($e), // jdy2-audit: Z-043 generic error (fields)
                'data' => null,
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{5b57}\u{6bb5}\u{5217}\u{8868}\u{5df2}\u{83b7}\u{53d6}",
            'data' => [
                'connection_id' => $connectionId,
                'database_name' => $databaseName,
                'table_name' => $tableName,
                'fields' => $fields,
            ],
        ]);
    }
}
