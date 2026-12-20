<?php

namespace App\Http\Controllers;

use App\Market\MarketInstanceStore;
use App\Market\MarketRejected;
use Illuminate\Database\QueryException;
use App\Support\FormRichTextValues;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * jdy2-market: MG —— 表单数据的应用市场内部口（M3 §3.5 E6「数据迁移」、「示例数据」）。overlay 新增文件，
 * 路由在 MarketFormsServiceProvider 注册。照 DocgenInternalController 的写法（内部口令、防重复占位、直接写企业库），区别：
 *   - 口令是市场专用的 X-Market-Internal-Token（FORMS_MARKET_TOKEN），企业只取 X-Company-Id 可信头，请求体里的 company_id 不用；
 *   - 返回统一 {code, message, data}（契约 §2）。
 *
 *   POST /api/v1/internal/market/instances/bulk-patch
 *        {system_id, definition_id 或 column_id, patches:[{instance_id, set:{field_code: value}}] (≤500), migration_id, idempotency_key}
 *        绕过只读和流程锁改主表字段；每条记录的每个改动字段写一行迁移日志（企业、操作人、调用服务、迁移号、记录、旧值、新值）。
 *        先整批核对（定义、字段、记录都在）再写：有一条记录不在就 404、一个都不写。
 *        200 {migration_id, applied:[id], unchanged:[id], logged_fields, replayed}
 *   POST /api/v1/internal/market/instances/bulk-patch/{migration_id}/revert   {force?: bool}
 *        把这次迁移改过的字段写回迁移前的值（每个字段取最早一条日志的旧值）。现在的值已经不是迁移写进去的值（迁移后有人改过）时
 *        默认不覆盖，列进 conflicts；force=true 才覆盖。重复调用什么都不做。
 *        200 {migration_id, reverted:[{instance_id, fields}], conflicts:[{instance_id, field_code, reason}]}
 *   POST /api/v1/internal/market/instances/demo-seed
 *        {system_id, definition_id 或 column_id, rows:[{data:{code: value}, subforms?:{子表字段id:[{code: value}]}}] (≤500),
 *         tag:'market-demo:<installation_id>', status?: submitted|draft, idempotency_key?}
 *        200 {tag, inserted:[id], count, replayed}
 *   POST /api/v1/internal/market/instances/demo-purge   {tag 和 / 或 instance_ids, system_id?, column_id?}
 *        软删本企业登记过的示例数据（按标签整批，或按记录号逐条）。200 {tag, purged, skipped, not_found}
 *   POST /api/v1/internal/market/instances/query   {system_id, column_id, field_ids?, key_by?, cursor?, limit?, with_subforms?}
 *        分页只读。200 {items:[{id, values | root_values, subform_values?}], next}
 *
 * bulk-patch 也收 kit MigrationPort 的形状：patches[].id / patches[].values，key_by=id 时 values 的键是字段 id（fld_x），
 * 服务端按表单定义换成 root_values 的存储键（一般是 code）；返回里 changed = 实际改了的记录数。
 * demo-seed 的 rows[] 也收 {root_values, subform_values}（kit DemoDataPort::createInstance）。
 *
 * 错误：403 / 404（反代）/ 422 见 MarketInternalToken；422 VALIDATION_FAILED；404 NOT_FOUND {missing}；
 *       409 DUPLICATE（同一个 idempotency_key 的请求还在进行中）；503 UPSTREAM_UNAVAILABLE（企业库 / Mongo 写失败，可重试）。
 */
class MarketInstancesController extends Controller
{
    public const MAX_ROWS = 500;

    public const MAX_FIELDS_PER_ROW = 200;

    private const KEY_RULE = ['string', 'min:8', 'max:120', 'regex:/^[A-Za-z0-9:_\-\.]+$/'];

    private const CODE_RE = '/^[A-Za-z0-9][A-Za-z0-9_]{0,63}$/';

    /**
     * 每次从容器取，不在构造函数里注入：路由会缓存控制器实例（Route::getController），
     * 构造注入的话测试里换掉的 mock、长驻进程里重新绑定的实现都拿不到。
     */
    private function store(): MarketInstanceStore
    {
        return app(MarketInstanceStore::class);
    }

    // ---------------------------------------------------------------- 数据迁移 ----------------------------------------------------------------

    public function bulkPatch(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'system_id' => ['required', 'integer', 'min:1'],
            'definition_id' => ['nullable', 'integer', 'min:1', 'required_without:column_id'],
            'column_id' => ['nullable', 'integer', 'min:1', 'required_without:definition_id'],
            'patches' => ['required', 'array', 'min:1', 'max:'.self::MAX_ROWS],
            // kit MigrationPort 的形状 {id, values} 也收：id = instance_id，values = set
            'patches.*.instance_id' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{24}$/', 'required_without:patches.*.id'],
            'patches.*.id' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{24}$/'],
            'patches.*.set' => ['nullable', 'array', 'min:1', 'max:'.self::MAX_FIELDS_PER_ROW, 'required_without:patches.*.values'],
            'patches.*.values' => ['nullable', 'array', 'min:1', 'max:'.self::MAX_FIELDS_PER_ROW],
            'key_by' => ['nullable', 'string', 'in:code,id'],
            'migration_id' => ['required', 'string', 'regex:/^[A-Za-z0-9:_\-\.]{1,64}$/'],
            'idempotency_key' => array_merge(['required'], self::KEY_RULE),
        ]);
        if ($v->fails()) {
            return $this->invalid($v->errors()->toArray());
        }
        $byId = $request->input('key_by') === 'id';
        $patches = [];
        foreach ((array) $request->input('patches') as $i => $p) {
            $id = strtolower((string) ($p['instance_id'] ?? $p['id'] ?? ''));
            $set = $p['set'] ?? $p['values'];
            // key_by=id 时键是字段 id，换成存储键之后再查（idsToKeys）
            if (array_is_list($set) || (! $byId && $this->badCodes(array_keys($set)) !== [])) {
                return $this->invalid(["patches.$i.set" => ['set 要是「字段 code => 值」的对象，code 只能是字母、数字、下划线']]);
            }
            if (isset($patches[$id])) {
                return $this->invalid(["patches.$i.instance_id" => ['同一条记录在一批里只能出现一次']]);
            }
            $patches[$id] = $set;
        }

        $company = $this->company($request);
        $systemId = (int) $request->input('system_id');
        $migrationId = (string) $request->input('migration_id');
        $key = (string) $request->input('idempotency_key');

        $claim = $this->claim($company, 'bulk_patch', $key);
        if ($claim instanceof JsonResponse) {
            return $claim;
        }

        $applied = [];
        try {
            $scope = $this->store()->scope($company, $systemId, $this->optInt($request, 'definition_id'), $this->optInt($request, 'column_id'));
            if ($byId) {
                // key_by=id：键是字段 id（fld_x），换成 root_values 里实际的存储键（一般是 code）
                $patches = $this->idsToKeys($patches, $scope['ids']);
            }
            $unknown = [];
            foreach ($patches as $set) {
                foreach (array_keys($set) as $code) {
                    if (! isset($scope['fields'][$code])) {
                        $unknown[$code] = true;
                    }
                }
            }
            if ($unknown !== []) {
                throw new MarketRejected(422, 'VALIDATION_FAILED', '字段不在表单主表里', ['errors' => ['set' => array_keys($unknown)]]);
            }
            // 安全整改 S05-03：富文本字段先过白名单
            $patches = array_map(static fn (array $set): array => FormRichTextValues::clean($scope['schema'] ?? [], [$set, null])[0], $patches);
            $current = $this->store()->readRoots($company, $systemId, $scope['column_id'], array_keys($patches));
            $missing = array_values(array_diff(array_keys($patches), array_keys($current)));
            if ($missing !== []) {
                throw new MarketRejected(404, 'NOT_FOUND', '记录不在这个栏目里或已删除', ['missing' => $missing]);
            }

            $unchanged = [];
            $logged = 0;
            foreach ($patches as $id => $set) {
                $before = $current[$id];
                $rows = [];
                $write = [];
                foreach ($set as $code => $value) {
                    $had = array_key_exists($code, $before);
                    if ($had ? $this->same($before[$code], $value) : $value === null) {
                        continue;
                    }
                    $write[$code] = $value;
                    $rows[] = [
                        'company_id' => $company, 'migration_id' => $migrationId, 'idem_key' => $key,
                        'system_id' => $systemId, 'column_id' => $scope['column_id'], 'definition_id' => $scope['definition_id'],
                        'instance_id' => $id, 'field_code' => (string) $code, 'had_old' => $had,
                        'old_value' => $had ? $this->json($before[$code]) : null, 'new_value' => $this->json($value),
                        'operator_id' => $this->user($request), 'service_name' => $this->service($request),
                        'state' => 'applied', 'created_at' => now(), 'updated_at' => now(),
                    ];
                }
                if ($write === []) {
                    $unchanged[] = $id;

                    continue;
                }
                // 先记日志再写：写到一半进程死掉，日志里也有这条（回滚写回旧值总是安全的）；写失败就把这几行撤掉
                $firstLogId = (int) DB::table('market_instance_patch_logs')->insertGetId(array_shift($rows));
                if ($rows !== []) {
                    DB::table('market_instance_patch_logs')->insert($rows);
                }
                try {
                    $this->store()->writeRoots($company, $systemId, $scope['column_id'], $id, $write);
                } catch (\Throwable $e) {
                    DB::table('market_instance_patch_logs')->where('company_id', $company)->where('id', '>=', $firstLogId)
                        ->where('migration_id', $migrationId)->where('instance_id', $id)->delete();
                    throw $e;
                }
                $applied[] = $id;
                $logged += count($write);
            }

            $data = ['migration_id' => $migrationId, 'applied' => $applied, 'unchanged' => $unchanged, 'changed' => count($applied), 'logged_fields' => $logged];
            $this->finish($claim, $data);

            return $this->ok($data + ['replayed' => false]);
        } catch (\Throwable $e) {
            // 没做完：撤掉占位，同一个键可以再来（已写的记录再来时值相同，归到 unchanged，不会重复记日志）
            $this->release($claim);

            return $this->failure($e, 'bulk_patch', $company, ['applied' => $applied]);
        }
    }

    public function revert(Request $request, string $migrationId): JsonResponse
    {
        if (preg_match('/^[A-Za-z0-9:_\-\.]{1,64}$/', $migrationId) !== 1) {
            return $this->invalid(['migration_id' => ['format']]);
        }
        $company = $this->company($request);
        $force = filter_var($request->input('force', false), FILTER_VALIDATE_BOOL);

        $logs = DB::table('market_instance_patch_logs')
            ->where('company_id', $company)->where('migration_id', $migrationId)->where('state', 'applied')
            ->orderBy('id')->get();
        // (系统, 栏目) => 记录 => 字段 => {old, had_old, new, ids}；old 取最早一行，new 取最晚一行
        $plan = [];
        foreach ($logs as $l) {
            $g = $l->system_id.':'.$l->column_id;
            $slot = &$plan[$g][$l->instance_id][$l->field_code];
            if ($slot === null) {
                $slot = ['old' => $l->old_value, 'had_old' => (bool) $l->had_old, 'ids' => []];
            }
            $slot['new'] = $l->new_value;
            $slot['ids'][] = (int) $l->id;
            unset($slot);
        }

        $reverted = [];
        $conflicts = [];
        try {
            foreach ($plan as $g => $instances) {
                [$systemId, $columnId] = array_map('intval', explode(':', (string) $g));
                $current = $this->store()->readRoots($company, $systemId, $columnId, array_map('strval', array_keys($instances)));
                foreach ($instances as $id => $fields) {
                    $id = (string) $id;
                    if (! isset($current[$id])) {
                        foreach (array_keys($fields) as $code) {
                            $conflicts[] = ['instance_id' => $id, 'field_code' => (string) $code, 'reason' => 'instance_gone'];
                        }

                        continue;
                    }
                    $set = [];
                    $doneIds = [];
                    foreach ($fields as $code => $f) {
                        $now = $current[$id][$code] ?? null;
                        if (! $force && ! $this->same($now, json_decode((string) $f['new'], true))) {
                            $conflicts[] = ['instance_id' => $id, 'field_code' => (string) $code, 'reason' => 'changed_after_migration'];

                            continue;
                        }
                        $set[(string) $code] = $f['had_old'] ? json_decode((string) $f['old'], true) : null;
                        array_push($doneIds, ...$f['ids']);
                    }
                    if ($set === []) {
                        continue;
                    }
                    $this->store()->writeRoots($company, $systemId, $columnId, $id, $set);
                    DB::table('market_instance_patch_logs')->where('company_id', $company)->whereIn('id', $doneIds)
                        ->update(['state' => 'reverted', 'reverted_at' => now(), 'updated_at' => now()]);
                    $reverted[] = ['instance_id' => $id, 'fields' => array_keys($set)];
                }
            }
        } catch (\Throwable $e) {
            return $this->failure($e, 'bulk_patch_revert', $company, ['reverted' => $reverted]);
        }

        return $this->ok(['migration_id' => $migrationId, 'reverted' => $reverted, 'conflicts' => $conflicts]);
    }

    /**
     * 分页读一个栏目的记录（kit MigrationPort::listInstances / DemoDataPort::listInstances 的原始数据，只读）。
     *   {system_id, column_id, field_ids?: [字段 id 或 code], key_by?: id|code（缺省 code）, cursor?, limit?: 1..500（缺省 200）, with_subforms?: bool}
     *   给了 field_ids：每条返回 values（只含这些字段，键按 key_by；记录上没有的字段不出现）；
     *   没给：每条返回原样的 root_values（键是存储键），with_subforms=true 时再带 subform_values {子表字段 id: [行值]}。
     *   200 {items:[{id, values? | root_values, subform_values?}], next}   next 是下一页游标，没有了是 null
     */
    public function query(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'system_id' => ['required', 'integer', 'min:1'],
            'column_id' => ['required', 'integer', 'min:1'],
            'field_ids' => ['nullable', 'array', 'max:'.self::MAX_FIELDS_PER_ROW],
            'field_ids.*' => ['string', 'max:100'],
            'key_by' => ['nullable', 'string', 'in:code,id'],
            'cursor' => ['nullable', 'string', 'regex:/^\d{1,19}$/'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_ROWS],
            'with_subforms' => ['nullable', 'boolean'],
        ]);
        if ($v->fails()) {
            return $this->invalid($v->errors()->toArray());
        }
        $company = $this->company($request);
        $systemId = (int) $request->input('system_id');
        $columnId = (int) $request->input('column_id');
        $fieldIds = $request->input('field_ids');
        $byId = $request->input('key_by') === 'id';
        try {
            $pick = null;   // 请求里的字段名 => 存储键
            if (is_array($fieldIds)) {
                $pick = [];
                $idMap = $byId ? $this->store()->scope($company, $systemId, null, $columnId)['ids'] : [];
                foreach ($fieldIds as $f) {
                    $pick[(string) $f] = $byId ? ($idMap[(string) $f] ?? null) : (string) $f;
                }
            }
            $page = $this->store()->listPage($company, $systemId, $columnId, (int) ($request->input('cursor') ?? 0),
                (int) ($request->input('limit') ?? 200), $pick === null && filter_var($request->input('with_subforms', false), FILTER_VALIDATE_BOOL));
            if ($pick !== null) {
                $page['items'] = array_map(function (array $it) use ($pick): array {
                    $vals = [];
                    foreach ($pick as $name => $key) {
                        if ($key !== null && array_key_exists($key, $it['root_values'])) {
                            $vals[$name] = $it['root_values'][$key];
                        }
                    }

                    return ['id' => $it['id'], 'values' => $vals];
                }, $page['items']);
            }
        } catch (\Throwable $e) {
            return $this->failure($e, 'query', $company, []);
        }

        return $this->ok($page);
    }

    /**
     * @param  array<string, array<string, mixed>>  $patches  记录 => 字段 id => 值
     * @param  array<string, string>  $ids  字段 id => 存储键
     * @return array<string, array<string, mixed>>
     *
     * @throws MarketRejected
     */
    private function idsToKeys(array $patches, array $ids): array
    {
        $out = [];
        $unknown = [];
        foreach ($patches as $inst => $set) {
            foreach ($set as $fid => $value) {
                if (! isset($ids[$fid])) {
                    $unknown[$fid] = true;

                    continue;
                }
                // 存储键要拼进 Mongo 点路径：带点或以 $ 开头的不收（没有 code 的老字段才会用字段 id 当键）
                if (str_contains($ids[$fid], '.') || str_starts_with($ids[$fid], '$')) {
                    $unknown[$fid] = true;

                    continue;
                }
                $out[$inst][$ids[$fid]] = $value;
            }
        }
        if ($unknown !== []) {
            throw new MarketRejected(422, 'VALIDATION_FAILED', '字段 id 不在表单主表里', ['errors' => ['values' => array_keys($unknown)]]);
        }

        return $out;
    }

    // ---------------------------------------------------------------- 示例数据 ----------------------------------------------------------------

    public function demoSeed(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'system_id' => ['required', 'integer', 'min:1'],
            'definition_id' => ['nullable', 'integer', 'min:1', 'required_without:column_id'],
            'column_id' => ['nullable', 'integer', 'min:1', 'required_without:definition_id'],
            'rows' => ['required', 'array', 'min:1', 'max:'.self::MAX_ROWS],
            // kit DemoDataPort::createInstance 的形状 {root_values, subform_values} 也收
            'rows.*.data' => ['nullable', 'array', 'max:'.self::MAX_FIELDS_PER_ROW, 'required_without:rows.*.root_values'],
            'rows.*.root_values' => ['nullable', 'array', 'max:'.self::MAX_FIELDS_PER_ROW],
            'rows.*.subforms' => ['nullable', 'array'],
            'rows.*.subform_values' => ['nullable', 'array'],
            'tag' => ['required', 'string', 'regex:/^market-demo:[A-Za-z0-9_\-]{1,64}$/'],
            'status' => ['nullable', 'string', 'in:submitted,draft'],
            'idempotency_key' => array_merge(['nullable'], self::KEY_RULE),
        ]);
        if ($v->fails()) {
            return $this->invalid($v->errors()->toArray());
        }
        $rows = [];
        foreach ((array) $request->input('rows') as $i => $r) {
            $data = $r['data'] ?? $r['root_values'] ?? [];
            $subforms = $r['subforms'] ?? $r['subform_values'] ?? [];
            if (($data !== [] && array_is_list($data)) || $this->badCodes(array_keys($data)) !== []) {
                return $this->invalid(["rows.$i.data" => ['data 要是「字段 code => 值」的对象']]);
            }
            if (! is_array($subforms) || ($subforms !== [] && array_is_list($subforms))) {
                return $this->invalid(["rows.$i.subforms" => ['subforms 要是「子表字段 id => 行列表」的对象']]);
            }
            foreach ($subforms as $sid => $lines) {
                if (! is_array($lines) || ! array_is_list($lines)) {
                    return $this->invalid(["rows.$i.subforms.$sid" => ['子表要是行的列表']]);
                }
                foreach ($lines as $line) {
                    if (! is_array($line) || ($line !== [] && array_is_list($line)) || $this->badCodes(array_keys($line)) !== []) {
                        return $this->invalid(["rows.$i.subforms.$sid" => ['每一行要是「列 code => 值」的对象']]);
                    }
                }
            }
            $rows[] = ['data' => $data, 'subforms' => $subforms];
        }

        $company = $this->company($request);
        $systemId = (int) $request->input('system_id');
        $tag = (string) $request->input('tag');
        $key = $request->input('idempotency_key');
        $claim = null;
        if (is_string($key) && $key !== '') {
            $claim = $this->claim($company, 'demo_seed', $key);
            if ($claim instanceof JsonResponse) {
                return $claim;
            }
        }

        $inserted = [];
        try {
            $scope = $this->store()->scope($company, $systemId, $this->optInt($request, 'definition_id'), $this->optInt($request, 'column_id'));
            foreach ($rows as $i => $r) {
                $unknown = array_values(array_diff(array_keys($r['data']), array_keys($scope['fields'])));
                $unknownSub = array_values(array_diff(array_map('strval', array_keys($r['subforms'])), array_keys($scope['subforms'])));
                if ($unknown !== [] || $unknownSub !== []) {
                    throw new MarketRejected(422, 'VALIDATION_FAILED', '字段不在表单里', ['errors' => ["rows.$i" => array_merge($unknown, $unknownSub)]]);
                }
                [$rows[$i]['data'], $rows[$i]['subforms']] = FormRichTextValues::clean($scope['schema'] ?? [], [$r['data'], $r['subforms']]);
            }
            $this->store()->insertDemo(
                $company, $systemId, $scope, $this->user($request), (string) ($request->input('status') ?: 'submitted'), $tag, $rows,
                function (string $id) use ($company, $tag, $systemId, $scope, &$inserted): void {
                    // 每写一条当场登记：后面哪条失败了，已经写进去的也能被 demo-purge 清掉
                    DB::table('market_demo_instances')->insert([
                        'company_id' => $company, 'tag' => $tag, 'system_id' => $systemId, 'column_id' => $scope['column_id'],
                        'definition_id' => $scope['definition_id'], 'instance_id' => $id, 'state' => 'active',
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $inserted[] = $id;
                },
            );
            $data = ['tag' => $tag, 'inserted' => array_values(array_unique($inserted)), 'count' => count(array_unique($inserted))];
            $this->finish($claim, $data);

            return $this->ok($data + ['replayed' => false]);
        } catch (\Throwable $e) {
            $this->release($claim);

            return $this->failure($e, 'demo_seed', $company, ['tag' => $tag, 'inserted' => $inserted]);
        }
    }

    public function demoPurge(Request $request): JsonResponse
    {
        // 按标签整批清（卸载）；或按记录号逐条删（kit DemoDataPort::deleteInstance，安装回滚）——两种都只删本企业登记过的示例数据
        $v = Validator::make($request->all(), [
            'tag' => ['nullable', 'string', 'regex:/^market-demo:[A-Za-z0-9_\-]{1,64}$/', 'required_without:instance_ids'],
            'instance_ids' => ['nullable', 'array', 'min:1', 'max:'.self::MAX_ROWS, 'required_without:tag'],
            'instance_ids.*' => ['string', 'regex:/^[0-9a-fA-F]{24}$/'],
            'system_id' => ['nullable', 'integer', 'min:1'],
            'column_id' => ['nullable', 'integer', 'min:1'],
        ]);
        if ($v->fails()) {
            return $this->invalid($v->errors()->toArray());
        }
        $company = $this->company($request);
        $tag = $request->filled('tag') ? (string) $request->input('tag') : null;
        $q = DB::table('market_demo_instances')->where('company_id', $company)->where('state', 'active');
        if ($tag !== null) {
            $q->where('tag', $tag);
        }
        if ($request->filled('instance_ids')) {
            $q->whereIn('instance_id', array_map('strtolower', (array) $request->input('instance_ids')));
        }
        foreach (['system_id', 'column_id'] as $k) {
            if ($request->filled($k)) {
                $q->where($k, (int) $request->input($k));
            }
        }
        $groups = [];
        foreach ($q->get(['id', 'system_id', 'tag', 'instance_id']) as $r) {
            $groups[(int) $r->system_id."\n".$r->tag][(string) $r->instance_id][] = (int) $r->id;
        }

        $purged = 0;
        $skipped = [];
        try {
            foreach ($groups as $g => $byId) {
                [$systemId, $groupTag] = explode("\n", (string) $g, 2);
                $systemId = (int) $systemId;
                $done = $this->store()->softDeleteDemo($company, $systemId, array_map('strval', array_keys($byId)), $groupTag);
                $ids = [];
                foreach ($done as $id) {
                    array_push($ids, ...($byId[$id] ?? []));
                }
                if ($ids !== []) {
                    DB::table('market_demo_instances')->where('company_id', $company)->whereIn('id', $ids)
                        ->update(['state' => 'purged', 'updated_at' => now()]);
                }
                $purged += count($done);
                foreach (array_diff(array_map('strval', array_keys($byId)), $done) as $id) {
                    $skipped[] = $id;   // 主单上的标签对不上：不删，留着人工看
                }
            }
        } catch (\Throwable $e) {
            return $this->failure($e, 'demo_purge', $company, ['tag' => $tag, 'purged' => $purged]);
        }
        $notMine = [];
        if ($request->filled('instance_ids')) {
            // 不是本企业登记的示例数据（企业自己的记录、别家企业的、已经清过的）：不删，原样列出
            $known = DB::table('market_demo_instances')->where('company_id', $company)->whereIn('instance_id', array_map('strtolower', (array) $request->input('instance_ids')))
                ->pluck('instance_id')->map(fn ($v) => (string) $v)->all();
            $notMine = array_values(array_diff(array_map('strtolower', (array) $request->input('instance_ids')), $known));
        }

        return $this->ok(['tag' => $tag, 'purged' => $purged, 'skipped' => $skipped, 'not_found' => $notMine]);
    }

    // ---------------------------------------------------------------- 工具 ----------------------------------------------------------------

    /**
     * 防重复占位（照 docgen_idempotency 的做法）：唯一索引保证同一个键只有一个请求往下走。
     *
     * @return int|JsonResponse 占位行 id；或者直接要回给调用方的响应（重放 / 进行中）
     */
    private function claim(int $company, string $op, string $key): int|JsonResponse
    {
        try {
            return (int) DB::table('market_instance_ops')->insertGetId([
                'company_id' => $company, 'op' => $op, 'idem_key' => $key, 'state' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            $row = DB::table('market_instance_ops')->where('company_id', $company)->where('op', $op)->where('idem_key', $key)->first();
            if ($row === null) {
                throw $e;
            }
            if ((string) $row->state === 'done') {
                $data = json_decode((string) $row->result, true);

                return $this->ok((is_array($data) ? $data : []) + ['replayed' => true]);
            }

            return response()->json(['code' => 'DUPLICATE', 'message' => 'a request with this idempotency_key is in progress', 'data' => ['state' => 'in_progress']], 409);
        }
    }

    private function finish(?int $claim, array $data): void
    {
        if ($claim !== null) {
            DB::table('market_instance_ops')->where('id', $claim)->update(['state' => 'done', 'result' => $this->json($data), 'updated_at' => now()]);
        }
    }

    private function release(int|JsonResponse|null $claim): void
    {
        if (is_int($claim)) {
            DB::table('market_instance_ops')->where('id', $claim)->where('state', 'pending')->delete();
        }
    }

    private function failure(\Throwable $e, string $op, int $company, array $partial): JsonResponse
    {
        if ($e instanceof MarketRejected) {
            return response()->json(['code' => $e->errorCode, 'message' => $e->getMessage(), 'data' => ($e->data ?? []) + $partial], $e->status, [], JSON_UNESCAPED_UNICODE);
        }
        Log::error('jdy2.market.forms.'.$op.'_failed', ['company_id' => $company, 'error' => $e->getMessage()]);

        return response()->json(['code' => 'UPSTREAM_UNAVAILABLE', 'message' => 'forms-service write failed, retry later', 'data' => ['service' => 'forms-service'] + $partial], 503);
    }

    /** @param list<int|string> $codes */
    private function badCodes(array $codes): array
    {
        return array_values(array_filter($codes, fn ($c) => ! is_string($c) || preg_match(self::CODE_RE, $c) !== 1));
    }

    private function same(mixed $a, mixed $b): bool
    {
        return $this->json($a) === $this->json($b);
    }

    private function json(mixed $v): string
    {
        if (is_array($v)) {
            $v = $this->sortKeys($v);
        }

        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    private function sortKeys(array $v): array
    {
        if (! array_is_list($v)) {
            ksort($v);
        }
        foreach ($v as $k => $x) {
            if (is_array($x)) {
                $v[$k] = $this->sortKeys($x);
            }
        }

        return $v;
    }

    private function optInt(Request $request, string $key): ?int
    {
        $v = $request->input($key);

        return $v === null || $v === '' ? null : (int) $v;
    }

    private function company(Request $request): int
    {
        return (int) $request->attributes->get('market_company_id');
    }

    private function user(Request $request): int
    {
        return (int) $request->attributes->get('market_user_id', 0);
    }

    private function service(Request $request): string
    {
        return (string) $request->attributes->get('market_service_name', '');
    }

    private function invalid(array $errors): JsonResponse
    {
        return response()->json(['code' => 'VALIDATION_FAILED', 'message' => 'validation failed', 'data' => ['errors' => $errors]], 422, [], JSON_UNESCAPED_UNICODE);
    }

    private function ok(array $data): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data], 200, [], JSON_UNESCAPED_UNICODE);
    }
}
