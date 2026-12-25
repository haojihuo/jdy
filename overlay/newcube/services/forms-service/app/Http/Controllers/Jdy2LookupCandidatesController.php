<?php

namespace App\Http\Controllers;

use App\Infrastructure\Mongo\MongoBsonJson;
use App\Jdy2\InstanceWriteState;
use App\Jdy2Lookup\LookupFilter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Exception\Exception as MongoException;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;

/**
 * jdy2 overlay 新增文件：「按规则表匹配」时，规则表很大，按条件到库里找可能对得上的记录。只认内部口令（RequireDocgenToken）。
 *
 * POST /api/v1/internal/docgen/lookup-candidates
 *   { company_id, system_id, definition_id, max, scan_max, seconds, queries: [[{code,id,given:[…],blank_any}]] }
 *   → { state: ok|too_many|too_big, total, items: [{id, created_at, root_values}] }
 *
 * 先在 MySQL 索引表按「系统 + 栏目」取编号（idx_fii_sys），再按主键分批到 Mongo 里筛；
 * 哪些记录算数和列表接口一样（没删的、写完的、同一个栏目的，含重新发布以前的），草稿不算。
 */
class Jdy2LookupCandidatesController extends Controller
{
    private const CHUNK = 5000;

    public function __invoke(Request $request, TenantConnectionManager $connections, AppObjectNames $names): JsonResponse
    {
        // 读原始内容：框架会把参数两头的空白（连全角空格）去掉、空的改成 null，要比的值就变了
        $v = Validator::make((array) json_decode($request->getContent(), true), [
            'company_id' => 'required|integer|min:1', 'system_id' => 'required|integer|min:1', 'definition_id' => 'required|integer|min:1',
            'max' => 'required|integer|min:1|max:2000', 'scan_max' => 'required|integer|min:1|max:200000', 'seconds' => 'required|integer|min:1|max:15',
            'queries' => 'required|array|min:1|max:200',
            'queries.*' => 'present|array|max:10',
            'queries.*.*.code' => 'required|string|max:200', 'queries.*.*.id' => 'required|string|max:200',
            'queries.*.*.given' => 'present|array|max:5000', 'queries.*.*.given.*' => 'string',
            'queries.*.*.blank_any' => 'required|boolean',
        ]);
        if ($v->fails()) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => $v->errors()->first()], 422);
        }
        $in = $v->validated();
        $companyId = (int) $in['company_id'];
        $systemId = (int) $in['system_id'];
        $deadline = microtime(true) + (int) $in['seconds'];

        $connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        try {
            $defs = $names->formDefinitions($systemId);
            $def = Schema::connection($conn)->hasTable($defs) ? DB::connection($conn)->table($defs)->where('id', (int) $in['definition_id'])->first(['system_id', 'column_id']) : null;
            if ($def === null || (int) $def->system_id !== $systemId || (int) $def->column_id <= 0) {
                return response()->json(['code' => 'NOT_FOUND', 'message' => 'definition not found'], 404);
            }
            $rows = DB::connection($conn)->table($names->formInstancesIndex($systemId))
                ->where('system_id', $systemId)->where('column_id', (int) $def->column_id)
                ->whereNotIn('status', ['deleted', 'draft', InstanceWriteState::WRITING])
                ->orderByDesc('created_at')->limit((int) $in['scan_max'] + 1)
                ->get(['mongo_instance_id', 'created_at']);
        } finally {
            DB::purge($conn);
        }
        $total = $rows->count();
        if ($total > (int) $in['scan_max']) {
            return response()->json(['state' => 'too_big', 'total' => $total, 'items' => []]);
        }

        $filter = LookupFilter::build(array_values(array_map('array_values', $in['queries'])));
        $manager = new Manager($connections->buildMongoDsn());
        $ns = $connections->tenantMysqlDatabaseName($companyId).'.'.$names->mongoFormInstances($systemId);
        $items = [];
        foreach ($rows->chunk(self::CHUNK) as $chunk) {
            $created = [];
            $ids = [];
            foreach ($chunk as $r) {
                $hex = (string) $r->mongo_instance_id;
                if (strlen($hex) === 24 && ctype_xdigit($hex)) {
                    $created[$hex] = $r->created_at === null ? '' : Carbon::parse((string) $r->created_at)->format('c');
                    $ids[] = new ObjectId($hex);
                }
            }
            $left = (int) (($deadline - microtime(true)) * 1000);
            if ($left < 50) {
                return $this->slow();
            }
            try {
                $cursor = $manager->executeQuery($ns, new Query(
                    ['_id' => ['$in' => $ids]] + ($filter === [] ? [] : ['$and' => [$filter]]),
                    ['projection' => ['root_values' => 1], 'limit' => (int) $in['max'] + 1 - count($items), 'maxTimeMS' => $left],
                ));
                foreach ($cursor as $doc) {
                    $doc = MongoBsonJson::normalize((array) $doc);
                    $id = (string) $doc['_id'];
                    $items[] = ['id' => $id, 'created_at' => $created[$id] ?? '', 'root_values' => is_array($doc['root_values'] ?? null) ? $doc['root_values'] : []];
                }
            } catch (MongoException $e) {
                if ((int) $e->getCode() === 50) {   // MaxTimeMSExpired
                    return $this->slow();
                }
                throw $e;
            }
            if (count($items) > (int) $in['max']) {
                return response()->json(['state' => 'too_many', 'total' => $total, 'items' => []]);
            }
        }

        return response()->json(['state' => 'ok', 'total' => $total, 'items' => $items]);
    }

    private function slow(): JsonResponse
    {
        return response()->json(['code' => 'LOOKUP_TIMEOUT', 'message' => 'lookup took too long'], 503);
    }
}
