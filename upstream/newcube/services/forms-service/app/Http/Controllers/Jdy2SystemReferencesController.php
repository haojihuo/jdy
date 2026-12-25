<?php

namespace App\Http\Controllers;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 系统关闭与删除（契约 product/60 §3.3）：本企业别的系统里，哪些表单引用了这个系统的表单。只读，只看每张表单最新的一版。
 * GET /api/v1/internal/jdy2/system-references?system_id=  头 X-Company-Id
 */
class Jdy2SystemReferencesController extends Controller
{
    private const KEYS = ['sourceSystemId', 'source_system_id', 'targetSystemId', 'target_system_id', 'systemAppId', 'systemId', 'system_id'];

    public function __invoke(Request $request, TenantConnectionManager $tenants, AppObjectNames $names, TenantMongoWriter $mongo): JsonResponse
    {
        $company = (int) $request->header('X-Company-Id');
        $system = (int) $request->query('system_id');
        if ($company <= 0 || $system <= 0) {
            return response()->json(['message' => 'company and system_id required'], 422);
        }
        $tenants->configureMysql($company);
        $db = DB::connection(TenantConnectionManager::MYSQL_CONNECTION);
        $columns = $db->table('system_columns as c')->join('system_apps as a', 'a.id', '=', 'c.system_app_id')->where('a.id', '!=', $system)
            ->whereNull('c.deleted_at')->whereIn('c.node_type', ['form', 'flow_form'])->get(['c.id', 'c.name', 'a.id as system_id', 'a.name as system_name'])->groupBy('system_id');
        $items = [];
        foreach ($columns as $sid => $cols) {
            $defs = $names->formDefinitions((int) $sid);
            $latest = $db->table($defs)->where('system_id', $sid)->whereIn('column_id', $cols->pluck('id'))->selectRaw('MAX(id) as id')->groupBy('column_id')->pluck('id');
            $ids = $db->table($defs)->whereIn('id', $latest)->pluck('mongo_object_id', 'column_id');
            foreach ($ids->chunk(50) as $chunk) {
                $docs = $mongo->findManyByIds($tenants->tenantMysqlDatabaseName($company), $names->mongoFormSchemas((int) $sid), array_map('strval', $chunk->values()->all()));
                foreach ($chunk as $column => $oid) {
                    if (isset($docs[(string) $oid]) && self::points($docs[(string) $oid]['schema']['fieldSchema'] ?? [], $system)) {
                        $c = $cols->firstWhere('id', $column);
                        $items[] = $c->system_name.' / '.$c->name;
                    }
                }
            }
        }

        return response()->json(['count' => count($items), 'items' => array_slice($items, 0, 20)], 200, [], JSON_UNESCAPED_UNICODE);
    }

    private static function points(mixed $node, int $system): bool
    {
        if (! is_array($node)) {
            return false;
        }
        foreach ($node as $k => $v) {
            if (is_array($v) ? self::points($v, $system) : (in_array($k, self::KEYS, true) && is_numeric($v) && (int) $v === $system)) {
                return true;
            }
        }

        return false;
    }
}
