<?php

namespace App\Http\Controllers;

use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * jdy2 overlay 新增文件：单据生成（docgen-service）回写了一条记录主表的只读字段以后，
 * 把这条记录名下的审批实例里存的那份单据内容（form_data）的同名字段也改成一样的值。
 *
 *  PATCH /api/v1/internal/docgen/instance-snapshots/fields    Header X-Docgen-Internal-Token
 *    请求体 {company_id, system_id, column_id, record_id, set: {字段 code: 值}}      值只收文本、数字、布尔、null
 *    成功 200 {ok: true, instances: 这条记录名下有几个审批实例, changed: 其中改了几个}
 *    这个系统还没有发起过审批（实例表不在）、这条记录没有走过流程：回 instances = 0，不算错。
 *
 * 为什么要有（依据都在上游 workflow-service，b923c21 之后的版本）：
 *   - 启流时 ApprovalRuntimeService::start 把提交的整份表单内容存进实例表 system_{系统}_approval_instances.form_data
 *     （根键是字段的 code；子表的行在根键和 _subforms 里各存一份），以后只在两种时候改它：
 *     退回后重新提交（resubmit，整份换掉）、当前审批人改了节点上放开的字段（syncFormData，只进行中的实例）。
 *   - 详情接口（mapInstance）把这一份原样给出去；节点配了隐藏字段时页面只用这一份，取不到表单详情时也退回用这一份。
 *   单据生成的回写改的是表单服务里的记录，不经过这两条路，所以这一份里回写的字段一直是启流时的值。
 *
 * 这里做的事很窄，审批引擎一行不改：
 *   - 只动 form_data 里**主表**的键：实例存着 field_map 时，只认里面登记的主表字段的 code（子表、子表的列不认）；
 *     老实例没有 field_map 的，只改根上已经有、而且现在不是数组的键。「兼容外部直接塞进来的」root_values 嵌套里有同名键的一起改。
 *   - 不改 status、current_node_id、任务、审批记录，**不改 updated_at**——(status, updated_at) 是「最近结束的流程」那个入口
 *     （DocgenFinishedInstancesController）翻页用的，动了它已经结束的流程会被当成刚结束的再报一遍。
 *   - 同一条记录的实例全部改（通过了的、进行中的都改；一条记录正常只有一个，撤回重提的会有几个），最多 20 个。
 *   - 写什么由调用方定：docgen-service 只把它刚写进记录的那几个只读字段送过来（值和记录上的一样）。
 *
 * 只认内部口令；企业号是请求参数——调用方是受信的内部服务，这里按企业号切到那家企业的库，
 * 再按「栏目 + 记录号」找实例，别的企业、别的栏目的实例碰不到。
 */
class DocgenInstanceSnapshotController extends Controller
{
    private const MAX_FIELDS = 20;

    private const MAX_INSTANCES = 20;

    public function __construct(private readonly TenantConnectionManager $connections) {}

    public function fields(Request $request): JsonResponse
    {
        if (! config('tenant.enabled')) {
            return response()->json(['code' => 'TENANT_DISABLED', 'message' => 'tenant mode disabled for this service'], 503);
        }
        $v = Validator::make($request->all(), [
            'company_id' => ['required', 'integer', 'min:1'],
            'system_id' => ['required', 'integer', 'min:1'],
            'column_id' => ['required', 'integer', 'min:1'],
            'record_id' => ['required', 'string', 'regex:/^[0-9a-fA-F]{24}$/'],
            'set' => ['required', 'array', 'min:1', 'max:'.self::MAX_FIELDS],
        ]);
        if ($v->fails()) {
            return response()->json(['code' => 'INVALID', 'message' => $v->errors()->first()], 422);
        }
        $set = [];
        foreach ((array) $request->input('set') as $code => $value) {
            if (! is_string($code) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_]{0,63}$/', $code) !== 1 || str_starts_with($code, '_')
                || $code === 'root_values' || ! ($value === null || is_scalar($value)) || (is_string($value) && strlen($value) > 20000)) {
                return response()->json(['code' => 'INVALID', 'message' => 'set must map field codes to scalar values'], 422);
            }
            $set[$code] = $value;
        }

        $companyId = (int) $request->input('company_id');
        $systemId = (int) $request->input('system_id');
        $columnId = (int) $request->input('column_id');
        $recordId = strtolower((string) $request->input('record_id'));
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $table = ApprovalRuntimeSchema::instancesTable($systemId);

        try {
            $this->connections->configureMysql($companyId);
            if (! Schema::connection($conn)->hasTable($table)) {
                return response()->json(['ok' => true, 'instances' => 0, 'changed' => 0]);
            }
            [$found, $changed] = DB::connection($conn)->transaction(function () use ($conn, $table, $columnId, $recordId, $set): array {
                $rows = DB::connection($conn)->table($table)
                    ->where('form_instance_id', $recordId)->where('column_id', $columnId)
                    ->orderByDesc('id')->limit(self::MAX_INSTANCES)->lockForUpdate()
                    ->get(['id', 'form_data', 'field_map']);
                $changed = 0;
                foreach ($rows as $row) {
                    $data = json_decode((string) ($row->form_data ?? ''), true);
                    if (! is_array($data)) {
                        continue;
                    }
                    $patched = $this->patch($data, $set, json_decode((string) ($row->field_map ?? ''), true));
                    if ($patched === null) {
                        continue;
                    }
                    // 只改这一列：updated_at 不动（见类注释）
                    DB::connection($conn)->table($table)->where('id', (int) $row->id)
                        ->update(['form_data' => json_encode($patched, JSON_UNESCAPED_UNICODE)]);
                    $changed++;
                }

                return [$rows->count(), $changed];
            });
        } catch (Throwable $e) {
            Log::error('docgen.internal.snapshot_failed', ['company_id' => $companyId, 'system_id' => $systemId, 'error' => $e->getMessage()]);

            return response()->json(['code' => 'UPDATE_FAILED', 'message' => 'update failed'], 503);
        } finally {
            DB::purge($conn);
        }

        return response()->json(['ok' => true, 'instances' => $found, 'changed' => $changed]);
    }

    /**
     * 把 set 里认得的键盖到 form_data 上；一处都没变回 null。
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $set
     * @return array<string, mixed>|null
     */
    private function patch(array $data, array $set, mixed $fieldMap): ?array
    {
        $rootCodes = null;
        if (is_array($fieldMap) && is_array($fieldMap['codes'] ?? null) && $fieldMap['codes'] !== []) {
            $subforms = is_array($fieldMap['subforms'] ?? null) ? $fieldMap['subforms'] : [];
            $subformIds = array_flip(array_map('strval', array_values($subforms)));
            $rootCodes = [];
            foreach ($fieldMap['codes'] as $fieldId => $code) {
                $fieldId = (string) $fieldId;
                if (is_string($code) && $code !== '' && ! isset($subforms[$fieldId]) && ! isset($subformIds[$fieldId])) {
                    $rootCodes[$code] = true;
                }
            }
        }

        $dirty = false;
        foreach ($set as $code => $value) {
            $known = $rootCodes !== null
                ? isset($rootCodes[$code])
                : (array_key_exists($code, $data) && ! is_array($data[$code]));
            if (! $known || is_array($data[$code] ?? null)) {
                continue;
            }
            if (! array_key_exists($code, $data) || ! $this->same($data[$code], $value)) {
                $data[$code] = $value;
                $dirty = true;
            }
            if (is_array($data['root_values'] ?? null) && array_key_exists($code, $data['root_values'])
                && ! is_array($data['root_values'][$code]) && ! $this->same($data['root_values'][$code], $value)) {
                $data['root_values'][$code] = $value;
                $dirty = true;
            }
        }

        return $dirty ? $data : null;
    }

    private function same(mixed $a, mixed $b): bool
    {
        return json_encode($a, JSON_UNESCAPED_UNICODE) === json_encode($b, JSON_UNESCAPED_UNICODE);
    }
}
