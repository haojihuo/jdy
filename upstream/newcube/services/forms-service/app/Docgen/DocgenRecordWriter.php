<?php

namespace App\Docgen;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Manager;

/**
 * jdy2 overlay 新增文件：单据生成（docgen-service）往已有记录上写值的地方。只给内部入口用。
 *
 * 两件事：
 *   - 回写主表的只读字段（writeRootFields）；
 *   - 「跟随来源」：按「来源标识列」找到子表里的行，只改这一行的某几列（patchRows）。
 *     行存在 Mongo 的行集合里，一行一个文档（上游 FormInstanceService::updateSubformLine 改的也是它）；
 *     这里按列用点路径改，不整行替换，手填的列不会被带着盖掉。
 *
 * 为什么不走上游的 FormInstanceService::updateInstance：
 *   - 它先判断锁定（流程表单提交后对谁都是锁的），回写要写的恰恰是这种单据；
 *   - 它把只读字段的值剔掉，回写要写的恰恰是只读字段；
 *   - 它把 root_values 整份读出来、合并、整份写回，同一时刻别人改的别的字段会被盖掉；
 *   - 它可能启动审批、同步审批快照、推消息，回写都不该做。
 * 所以这里自己做：切到企业的库 → 确认记录在这个栏目里 → 确认字段能写 → 只改这几个键 → 更新修改时间。
 *
 * 只用上游的公开方法（TenantConnectionManager、AppObjectNames、TenantMongoWriter），不改上游文件。
 * 「字段是不是只读」上游写在 FormReadonlyValueGuard 的私有方法里（isEffectivelyReadonly、hasSubformAncestor、isFormulaField），
 * 这里照着写了一份；上游改了判断规则不会自动跟上，apply-overlay.sh 里有一条检查盯着那三个方法有没有变。
 *
 * 能回写的字段（四条都要满足）：
 *   - 主表字段（不在子表里）；
 *   - 只读：字段自己只读，或者它所在的容器（标签页）只读——页面保存时服务端不收只读字段的值，
 *     所以用户编辑单据不会把回写的值盖回去；
 *   - 不是公式字段（公式字段的值页面每次重算，写了也留不住）；
 *   - 类型是单行文本、多行文本、数字、下拉、单选、日期时间之一。
 */
class DocgenRecordWriter
{
    public const WRITABLE_TYPES = ['input_text', 'textarea', 'number', 'select', 'radio', 'date_time'];

    /** 一次最多写几个字段 */
    public const MAX_FIELDS = 20;

    /** 子表里能由程序改的列的类型（比主表多成员、部门四种：它们是从来源单据原样带过来的） */
    public const ROW_TYPES = [
        'input_text', 'textarea', 'number', 'select', 'radio', 'date_time',
        'member_picker', 'member_multi', 'department_picker', 'department_multi',
    ];

    /** 一次最多改几行、一行最多改几列、一张子表最多读几行 */
    public const MAX_ROWS = 60;

    public const MAX_ROW_COLUMNS = 30;

    private const MAX_LINES = 2000;

    private const TEXTAREA_MAX = 5000;

    private const STATUS_DELETED = 'deleted';

    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly TenantMongoWriter $mongo,
        private readonly AppObjectNames $names,
    ) {}

    /**
     * 回写一条记录主表的只读字段。只改 $set 里的键，别的字段、子表、状态都不动。
     *
     * @param  array<string, mixed>  $set  字段 code => 值；null 或空串 = 清空
     * @return array{changed: list<string>, unchanged: list<string>}  真的改了的、本来就是这个值的字段 code
     *
     * @throws DocgenWriteRejected
     */
    public function writeRootFields(int $companyId, int $systemId, int $columnId, int $definitionId, string $recordId, array $set): array
    {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }
        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed or mongodb disabled');
        }
        if ($companyId <= 0 || $systemId <= 0 || $columnId <= 0 || $definitionId <= 0) {
            throw new DocgenWriteRejected(DocgenWriteRejected::DEFINITION, '企业、系统、栏目、表单定义的编号都要给');
        }
        if (strlen($recordId) !== 24 || ! ctype_xdigit($recordId)) {
            throw new DocgenWriteRejected(DocgenWriteRejected::NOT_FOUND, '记录号不对');
        }
        if ($set === [] || count($set) > self::MAX_FIELDS) {
            throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, '一次要写 1 到 '.self::MAX_FIELDS.' 个字段');
        }
        foreach (array_keys($set) as $code) {
            // code 要拼进 Mongo 的点路径（root_values.<code>）：带点、带 $ 的一律不收
            if (! is_string($code) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_]{0,63}$/', $code) !== 1) {
                throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, '字段标识只能是字母、数字、下划线');
            }
        }
        if (($frozen = \App\Release\CompanyFrozen::why($companyId)) !== null) { // jdy2-freeze: writeback
            throw new DocgenWriteRejected(DocgenWriteRejected::NOT_FOUND, $frozen);
        }
        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        try {
            if (($shut = \App\Support\Jdy2\SystemState::why($conn, $systemId)) !== null) { // jdy2-close: writeback
                throw new DocgenWriteRejected(DocgenWriteRejected::NOT_FOUND, $shut);
            }
            // 定义必须就是这个栏目的（同一个栏目每次保存设计器都是新的定义号，记录按栏目归属）
            $def = DB::connection($conn)->table($this->names->formDefinitions($systemId))->where('id', $definitionId)->first();
            if ($def === null || (int) ($def->system_id ?? 0) !== $systemId || (int) ($def->column_id ?? 0) !== $columnId) {
                throw new DocgenWriteRejected(DocgenWriteRejected::DEFINITION, '表单定义不是这个栏目的');
            }

            $indexTable = $this->names->formInstancesIndex($systemId);
            if (! Schema::connection($conn)->hasTable($indexTable)) {
                throw new DocgenWriteRejected(DocgenWriteRejected::NOT_FOUND, '记录不存在');
            }
            $idx = DB::connection($conn)->table($indexTable)
                ->where('system_id', $systemId)->where('column_id', $columnId)
                ->where('mongo_instance_id', $recordId)->first();
            if ($idx === null || (string) ($idx->status ?? '') === self::STATUS_DELETED) {
                throw new DocgenWriteRejected(DocgenWriteRejected::NOT_FOUND, '记录不存在或已删除');
            }

            $instancesColl = $this->names->mongoFormInstances($systemId);
            $main = $this->mongo->findOneById($dbName, $instancesColl, $recordId);
            if ($main === null
                || (int) ($main['system_id'] ?? 0) !== $systemId
                || (int) ($main['column_id'] ?? 0) !== $columnId
                || (string) ($main['status'] ?? '') === self::STATUS_DELETED) {
                throw new DocgenWriteRejected(DocgenWriteRejected::NOT_FOUND, '记录不存在或已删除');
            }

            $counterGuard = \App\Jdy2Counter\CounterGuard::of($companyId, $conn, $systemId, $columnId); // jdy2-counter: 由系统加减的数不能回写
            foreach (array_keys($set) as $code) {
                if ($counterGuard->owns($code)) {
                    throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, "「{$counterGuard->label($code)}」由自动加减规则计算，不能由程序回写");
                }
            }
            $byCode = $this->writableByCode($this->fieldSchema($dbName, $systemId, (string) ($def->mongo_object_id ?? '')));
            $values = [];
            foreach ($set as $code => $value) {
                $field = $byCode[$code] ?? null;
                if ($field === null) {
                    throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, "字段 {$code} 不在表单里，或者不是主表字段");
                }
                if ($field['problem'] !== null) {
                    throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, "「{$field['label']}」{$field['problem']}");
                }
                $values[$code] = $this->normalize($field['field'], $field['label'], $value);
            }

            $existing = isset($main['root_values']) && is_array($main['root_values']) ? $main['root_values'] : [];
            $changed = [];
            $unchanged = [];
            foreach ($values as $code => $value) {
                if (array_key_exists($code, $existing) && $this->same($existing[$code], $value)) {
                    $unchanged[] = $code;
                } elseif (! array_key_exists($code, $existing) && $value === null) {
                    $unchanged[] = $code;
                } else {
                    $changed[] = $code;
                }
            }
            if ($changed === []) {
                return ['changed' => [], 'unchanged' => $unchanged];
            }

            if ($existing === [] || array_is_list($existing)) {
                // 主表一个值都没有时 root_values 可能存成了空数组，往数组里按键写不进去：整个换成只有这几个键的对象
                $update = ['root_values' => array_intersect_key($values, array_flip($changed))];
            } else {
                // 点路径：只改这几个键，同一时刻别人改的别的字段不受影响
                $update = [];
                foreach ($changed as $code) {
                    $update['root_values.'.$code] = $values[$code];
                }
            }
            $touch = fn () => DB::connection($conn)->table($indexTable)->where('id', (int) $idx->id)->update(['updated_at' => \App\Jdy2\GuardedInstanceWrite::nextUpdatedAt($conn)]); // jdy2-auto: guarded write
            $bump = fn () => \App\Jdy2\InstanceWriteState::bump($conn, $indexTable, $idx); // jdy2-rowver
            // jdy2-counter: 回写可能改到规则用的数量或条件：和页面保存一样补差额
            if (! \App\Jdy2Counter\CounterWrites::run($companyId, $conn, $dbName, $instancesColl, $recordId, 0, $main, (string) ($main['status'] ?? ''), array_merge($existing, $values),
                fn (): array => $this->allLines($dbName, $systemId, $recordId), $update, ['table' => $indexTable, 'id' => (int) $idx->id], $touch, bump: $bump)) {
                $bump();
                $this->mongo->updateById($dbName, $instancesColl, $recordId, $update);
                $touch();
            }

            return ['changed' => $changed, 'unchanged' => $unchanged];
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * 「跟随来源」：在一条记录的一张子表里，按「来源标识列」（一个选择数据列，里面存着来源单据的记录号）找到行，
     * 只改这些行的指定几列。别的列、别的行、主表、状态都不动；不加行、不删行。
     *
     * 一条来源单据在子表里可以有不止一行（有人把同一张单据挑了两次）：都改。一行都没找到不算错，回 matched = 0。
     *
     * @param  string  $subformId  子表字段的 id
     * @param  string  $keyCode  来源标识列的 code
     * @param  list<array{key: string, set: array<string, mixed>}>  $rows  key = 来源单据的记录号；set = 列 code => 值（null、空串 = 清空）
     * @return array{rows: list<array{key: string, matched: int, changed: list<string>}>, lines: list<array<string, mixed>>}
     *                                                                                                                         lines = 改完以后这张子表全部行的值（按行号排），调用方拿它重算汇总数
     *
     * @throws DocgenWriteRejected
     */
    public function patchRows(int $companyId, int $systemId, int $columnId, int $definitionId, string $recordId, string $subformId, string $keyCode, array $rows): array
    {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }
        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed or mongodb disabled');
        }
        if ($companyId <= 0 || $systemId <= 0 || $columnId <= 0 || $definitionId <= 0) {
            throw new DocgenWriteRejected(DocgenWriteRejected::DEFINITION, '企业、系统、栏目、表单定义的编号都要给');
        }
        if (strlen($recordId) !== 24 || ! ctype_xdigit($recordId)) {
            throw new DocgenWriteRejected(DocgenWriteRejected::NOT_FOUND, '记录号不对');
        }
        if ($subformId === '' || strlen($subformId) > 100 || preg_match('/^[A-Za-z0-9][A-Za-z0-9_]{0,63}$/', $keyCode) !== 1) {
            throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, '子表或来源标识列不对');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, '一次最多改 '.self::MAX_ROWS.' 行');
        }
        foreach ($rows as $row) {
            $key = is_array($row) ? ($row['key'] ?? null) : null;
            $set = is_array($row) ? ($row['set'] ?? null) : null;
            if (! is_string($key) || strlen($key) !== 24 || ! ctype_xdigit($key) || ! is_array($set) || count($set) > self::MAX_ROW_COLUMNS
                || ($set !== [] && array_is_list($set))) {
                throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, '要改的行写得不对');
            }
            foreach (array_keys($set) as $code) {
                // code 要拼进 Mongo 的点路径（values.<code>）：带点、带 $ 的一律不收
                if (! is_string($code) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_]{0,63}$/', $code) !== 1) {
                    throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, '列标识只能是字母、数字、下划线');
                }
            }
        }
        if (($frozen = \App\Release\CompanyFrozen::why($companyId)) !== null) { // jdy2-freeze: writeback
            throw new DocgenWriteRejected(DocgenWriteRejected::NOT_FOUND, $frozen);
        }
        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        try {
            if (($shut = \App\Support\Jdy2\SystemState::why($conn, $systemId)) !== null) { // jdy2-close: writeback
                throw new DocgenWriteRejected(DocgenWriteRejected::NOT_FOUND, $shut);
            }
            $def = DB::connection($conn)->table($this->names->formDefinitions($systemId))->where('id', $definitionId)->first();
            if ($def === null || (int) ($def->system_id ?? 0) !== $systemId || (int) ($def->column_id ?? 0) !== $columnId) {
                throw new DocgenWriteRejected(DocgenWriteRejected::DEFINITION, '表单定义不是这个栏目的');
            }
            $indexTable = $this->names->formInstancesIndex($systemId);
            if (! Schema::connection($conn)->hasTable($indexTable)) {
                throw new DocgenWriteRejected(DocgenWriteRejected::NOT_FOUND, '记录不存在');
            }
            $idx = DB::connection($conn)->table($indexTable)
                ->where('system_id', $systemId)->where('column_id', $columnId)
                ->where('mongo_instance_id', $recordId)->first();
            if ($idx === null || (string) ($idx->status ?? '') === self::STATUS_DELETED) {
                throw new DocgenWriteRejected(DocgenWriteRejected::NOT_FOUND, '记录不存在或已删除');
            }
            $main = $this->mongo->findOneById($dbName, $this->names->mongoFormInstances($systemId), $recordId);
            if ($main === null
                || (int) ($main['system_id'] ?? 0) !== $systemId
                || (int) ($main['column_id'] ?? 0) !== $columnId
                || (string) ($main['status'] ?? '') === self::STATUS_DELETED) {
                throw new DocgenWriteRejected(DocgenWriteRejected::NOT_FOUND, '记录不存在或已删除');
            }

            $columns = $this->subformColumns($this->fieldSchema($dbName, $systemId, (string) ($def->mongo_object_id ?? '')), $subformId);
            $keyColumn = $columns[$keyCode] ?? null;
            if ($keyColumn === null || (string) ($keyColumn['field']['type'] ?? '') !== 'select_data') {
                throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, '来源标识列不在这张子表里，或者不是「选择数据」列');
            }
            $wanted = [];
            foreach ($rows as $row) {
                $values = [];
                foreach ($row['set'] as $code => $value) {
                    $column = $columns[$code] ?? null;
                    if ($column === null || $code === $keyCode) {
                        throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, "列 {$code} 不在这张子表里，或者是来源标识列");
                    }
                    if ($column['problem'] !== null) {
                        throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, "「{$column['label']}」{$column['problem']}");
                    }
                    $values[$code] = $this->normalizeCell($column['field'], $column['label'], $value);
                }
                $wanted[strtolower($row['key'])] = $values;
            }

            $linesColl = $this->names->mongoFormInstanceLines($systemId);
            $lines = $this->mongo->findLimitedSorted(
                $dbName, $linesColl,
                ['instance_id' => new ObjectId($recordId), 'subform_field_id' => $subformId],
                ['line_no' => 1], self::MAX_LINES + 1,
            );
            if (count($lines) > self::MAX_LINES) {
                throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, '这张子表的行太多（超过 '.self::MAX_LINES.' 行），不能由程序更新');
            }

            $result = [];
            foreach (array_keys($wanted) as $key) {
                $result[$key] = ['key' => $key, 'matched' => 0, 'changed' => []];
            }
            $writes = [];
            foreach ($lines as $i => $line) {
                $lineId = isset($line['_id']) ? (string) $line['_id'] : '';
                $values = isset($line['values']) && is_array($line['values']) ? $line['values'] : [];
                $key = $this->sourceKeyOf($values[$keyCode] ?? null);
                if ($key === null || ! isset($wanted[$key]) || strlen($lineId) !== 24) {
                    continue;
                }
                $result[$key]['matched']++;
                $update = [];
                foreach ($wanted[$key] as $code => $value) {
                    $had = array_key_exists($code, $values);
                    if (($had && $this->sameCell($values[$code], $value)) || (! $had && $value === null)) {
                        continue;
                    }
                    $update['values.'.$code] = $value;
                    $values[$code] = $value;
                    if (! in_array($code, $result[$key]['changed'], true)) {
                        $result[$key]['changed'][] = $code;
                    }
                }
                if ($update !== []) {
                    $writes[$lineId] = $update;
                    $lines[$i]['values'] = $values;
                }
            }
            if ($writes !== []) {
                $save = function () use ($dbName, $linesColl, $writes): void {
                    foreach ($writes as $lineId => $update) {
                        $this->mongo->updateById($dbName, $linesColl, (string) $lineId, $update);
                    }
                };
                $touch = fn () => DB::connection($conn)->table($indexTable)->where('id', (int) $idx->id)->update(['updated_at' => \App\Jdy2\GuardedInstanceWrite::nextUpdatedAt($conn)]); // jdy2-auto: guarded write
                $bump = fn () => \App\Jdy2\InstanceWriteState::bump($conn, $indexTable, $idx); // jdy2-rowver
                // jdy2-counter: 改的列可能是规则用的数量：和页面保存一样补差额
                $after = array_map(static fn (array $l): array => (array) ($l['values'] ?? []), array_values($lines));
                if (! \App\Jdy2Counter\CounterWrites::run($companyId, $conn, $dbName, $this->names->mongoFormInstances($systemId), $recordId, 0, $main, (string) ($main['status'] ?? ''), (array) ($main['root_values'] ?? []),
                    fn (): array => [$subformId => $after] + $this->allLines($dbName, $systemId, $recordId), [], ['table' => $indexTable, 'id' => (int) $idx->id], $touch, $save, bump: $bump)) {
                    $bump();
                    // jdy2-rowver: 有人正在整张换明细：现在写会落在马上要删掉的旧行上。拦下，调用方稍后重试
                    [$dsn, $coll, $token] = [$this->connections->buildMongoDsn(), $this->names->mongoFormInstances($systemId), bin2hex(random_bytes(8))];
                    if (! \App\Jdy2\GuardedInstanceWrite::write($dsn, $dbName, $coll, $recordId, $main, \App\Jdy2\FieldBase::rowMark($token), \App\Jdy2\FieldBase::rowWhere($main))) {
                        throw new \RuntimeException('这张单正在被修改，请稍后重试');
                    }
                    $save();
                    \App\Jdy2\FieldBase::linesDone($dsn, $dbName, $coll, $recordId, $token);
                    $touch();
                }
            }

            return [
                'rows' => array_values($result),
                'lines' => array_map(
                    static fn (array $line): array => isset($line['values']) && is_array($line['values']) ? $line['values'] : [],
                    array_values($lines),
                ),
            ];
        } finally {
            DB::purge($conn);
        }
    }

    /** jdy2-counter: 全部明细，按行号排 @return array<string, list<array<string, mixed>>> */
    private function allLines(string $dbName, int $systemId, string $recordId): array
    {
        $out = [];
        foreach ($this->mongo->findLimitedSorted($dbName, $this->names->mongoFormInstanceLines($systemId), ['instance_id' => new ObjectId($recordId)], ['subform_field_id' => 1, 'line_no' => 1],
            max(1, (int) config('forms.instance_list_max_lines', 20000))) as $l) {
            $out[(string) ($l['subform_field_id'] ?? '')][] = (array) ($l['values'] ?? []);
        }

        return $out;
    }

    /**
     * 一张子表的列按 code 排好，每列带上「能不能由程序改」的结论。子表字段不在定义里就拒绝。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @return array<string, array{field: array<string, mixed>, label: string, problem: string|null}>
     *
     * @throws DocgenWriteRejected
     */
    private function subformColumns(array $fieldSchema, string $subformId): array
    {
        $subform = null;
        foreach ($fieldSchema as $field) {
            if (is_array($field) && trim((string) ($field['id'] ?? '')) === $subformId) {
                $subform = $field;
            }
        }
        if ($subform === null || (string) ($subform['type'] ?? '') !== 'subform') {
            throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, '这张表单里没有这张子表');
        }
        $out = [];
        foreach ($fieldSchema as $field) {
            if (! is_array($field) || trim((string) ($field['parentId'] ?? '')) !== $subformId) {
                continue;
            }
            $code = trim((string) ($field['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $label = trim((string) ($field['label'] ?? '')) ?: $code;
            $problem = null;
            $type = (string) ($field['type'] ?? '');
            if (! in_array($type, self::ROW_TYPES, true)) {
                // 「选择数据」列也在这里：它只当来源标识列用（认行），不由程序改
                $problem = '这种列不能由程序更新';
            } elseif ($this->isFormulaField($field)) {
                $problem = '是公式列，不能由程序更新';
            }
            $out[$code] = isset($out[$code])
                ? ['field' => $field, 'label' => $label, 'problem' => '的存储标识和别的列重复，不能由程序更新']
                : ['field' => $field, 'label' => $label, 'problem' => $problem];
        }

        return $out;
    }

    /** 「选择数据」列里存的来源单据记录号（单选存一个对象；多选的不认） */
    private function sourceKeyOf(mixed $value): ?string
    {
        if (is_string($value) && $value !== '' && $value[0] === '{') {
            $value = json_decode($value, true);
        }
        if (! is_array($value) || array_is_list($value)) {
            return null;
        }
        $id = $value['mongoInstanceId'] ?? null;

        return is_string($id) && strlen($id) === 24 && ctype_xdigit($id) ? strtolower($id) : null;
    }

    /**
     * 子表里一格的值：文本、数字、选项、日期照主表字段的规矩整理；成员、部门是从来源单据原样带过来的对象，只查样子。
     *
     * @param  array<string, mixed>  $field
     *
     * @throws DocgenWriteRejected
     */
    private function normalizeCell(array $field, string $label, mixed $value): mixed
    {
        $type = (string) ($field['type'] ?? '');
        if (in_array($type, self::WRITABLE_TYPES, true)) {
            return $this->normalize($field, $label, $value);
        }
        if ($value === null || $value === [] || $value === '') {
            return null;
        }
        $bad = new DocgenWriteRejected(DocgenWriteRejected::VALUE, "「{$label}」的内容不是成员 / 部门的样子");
        $one = static function (mixed $ref) use ($bad): array {
            if (! is_array($ref) || $ref === [] || array_is_list($ref) || count($ref) > 12 || ! isset($ref['id']) || ! is_scalar($ref['id'])) {
                throw $bad;
            }
            foreach ($ref as $k => $v) {
                if (! is_string($k) || strlen($k) > 40 || ! (is_scalar($v) || $v === null) || (is_string($v) && mb_strlen($v) > 200)) {
                    throw $bad;
                }
            }

            return $ref;
        };
        if ($type === 'member_picker' || $type === 'department_picker') {
            return $one($value);
        }
        if (! is_array($value) || ! array_is_list($value) || count($value) > 200) {
            throw $bad;
        }

        return array_map($one, $value);
    }

    private function sameCell(mixed $a, mixed $b): bool
    {
        if (! is_array($a) && ! is_array($b)) {
            return $this->same($a, $b);
        }

        return is_array($a) && is_array($b) && json_encode($this->sorted($a)) === json_encode($this->sorted($b));
    }

    private function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn ($v) => is_array($v) ? $this->sorted($v) : (is_int($v) || is_float($v) ? (string) $v : $v), $value);
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws DocgenWriteRejected
     */
    private function fieldSchema(string $dbName, int $systemId, string $mongoObjectId): array
    {
        $doc = $mongoObjectId === '' ? null : $this->mongo->findOneById($dbName, $this->names->mongoFormSchemas($systemId), $mongoObjectId);
        $fields = is_array($doc) && is_array($doc['schema'] ?? null) ? ($doc['schema']['fieldSchema'] ?? null) : null;
        if (! is_array($fields) || $fields === []) {
            throw new DocgenWriteRejected(DocgenWriteRejected::DEFINITION, '读不到表单定义的字段');
        }

        return $fields;
    }

    /**
     * 主表字段按 code 排好，每个带上「能不能回写」的结论。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @return array<string, array{field: array<string, mixed>, label: string, problem: string|null}>
     */
    private function writableByCode(array $fieldSchema): array
    {
        $byId = [];
        foreach ($fieldSchema as $field) {
            if (is_array($field)) {
                $id = trim((string) ($field['id'] ?? ''));
                if ($id !== '') {
                    $byId[$id] = $field;
                }
            }
        }
        $out = [];
        foreach ($byId as $id => $field) {
            $code = trim((string) ($field['code'] ?? ''));
            if ($code === '' || $this->hasSubformAncestor($field, $byId)) {
                continue;
            }
            $label = trim((string) ($field['label'] ?? '')) ?: $code;
            $problem = null;
            if (! in_array((string) ($field['type'] ?? ''), self::WRITABLE_TYPES, true)) {
                $problem = '这种字段不能由程序回写';
            } elseif (! $this->isEffectivelyReadonly($field, $byId)) {
                $problem = '不是只读字段，不能由程序回写';
            } elseif ($this->isFormulaField($field)) {
                $problem = '是公式字段，不能由程序回写';
            }
            // 两个字段的 code 一样（上游 FieldCodeGuard 不让存，老定义里万一有）：都不让写
            $out[$code] = isset($out[$code])
                ? ['field' => $field, 'label' => $label, 'problem' => '的存储标识和别的字段重复，不能由程序回写']
                : ['field' => $field, 'label' => $label, 'problem' => $problem];
        }

        return $out;
    }

    /**
     * 把要写的值整理成这种字段存的样子；对不上就拒绝。null、空串 = 清空。
     *
     * @param  array<string, mixed>  $field
     *
     * @throws DocgenWriteRejected
     */
    private function normalize(array $field, string $label, mixed $value): mixed
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        $bad = static fn (string $why): DocgenWriteRejected => new DocgenWriteRejected(DocgenWriteRejected::VALUE, "「{$label}」{$why}");
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $type = (string) ($field['type'] ?? '');

        if ($type === 'number') {
            if (is_int($value) || (is_float($value) && is_finite($value))) {
                return $value;
            }
            if (! is_string($value) || preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/', trim($value)) !== 1) {
                throw $bad('要填数字');
            }
            $text = trim($value);

            return preg_match('/^[+-]?\d{1,15}$/', $text) === 1 ? (int) $text : (float) $text;
        }

        if (is_bool($value) || ! is_scalar($value)) {
            throw $bad('要填一段文字');
        }
        $text = is_float($value) ? rtrim(rtrim(sprintf('%.10F', $value), '0'), '.') : (string) $value;

        if ($type === 'input_text') {
            // 和上游 FormSubmittedValueChecker::textMaxLength 一个算法：没配按 50，不是数字或不大于 0 就是不限
            $raw = $settings['maxLength'] ?? 50;
            $raw = is_string($raw) ? trim($raw) : $raw;
            $max = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : null;
            if ($max !== null && $this->utf16Length($text) > $max) {
                throw $bad("不能超过 {$max} 个字符");
            }

            return $text;
        }
        if ($type === 'textarea') {
            if ($this->utf16Length($text) > self::TEXTAREA_MAX) {
                throw $bad('不能超过 '.self::TEXTAREA_MAX.' 个字符');
            }

            return $text;
        }
        if ($type === 'select' || $type === 'radio') {
            $allowed = [];
            foreach (is_array($settings['options'] ?? null) ? $settings['options'] : [] as $option) {
                if (is_array($option) && array_key_exists('value', $option) && is_scalar($option['value'])) {
                    $allowed[] = (string) $option['value'];
                }
            }
            $retired = array_map('strval', array_filter(is_array($settings['retiredOptionValues'] ?? null) ? $settings['retiredOptionValues'] : [], 'is_scalar'));
            if (($allowed !== [] && ! in_array($text, $allowed, true)) || in_array($text, $retired, true)) {
                throw $bad('没有「'.mb_substr($text, 0, 20).'」这个选项');
            }

            return $text;
        }
        if ($type === 'date_time') {
            // 存的是照字段格式写好的文字（YYYY-MM-DD、YYYY-MM-DD HH:mm 这一类）
            $format = is_string($settings['format'] ?? null) ? trim($settings['format']) : '';
            $pattern = $format === ''
                ? '\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}(?::\d{2})?)?'
                : strtr(preg_quote($format, '/'), ['YYYY' => '\d{4}', 'MM' => '\d{2}', 'DD' => '\d{2}', 'HH' => '\d{2}', 'mm' => '\d{2}', 'ss' => '\d{2}']);
            if (preg_match('/^'.$pattern.'$/', $text) !== 1) {
                throw $bad('的日期写法和字段的格式对不上');
            }
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $text, $m) === 1 && ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw $bad('不是一个存在的日期');
            }

            return $text;
        }

        throw new DocgenWriteRejected(DocgenWriteRejected::FIELD, "「{$label}」这种字段不能由程序回写");
    }

    private function same(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b || ($a === '' && $b === null);
        }
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return (float) $a === (float) $b;
        }

        return is_scalar($a) && is_scalar($b) && gettype($a) === gettype($b) && $a === $b;
    }

    private function utf16Length(string $value): int
    {
        return intdiv(strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')), 2);
    }

    // ---- 下面三个照上游 FormReadonlyValueGuard 的同名私有方法写的，判断要和它一致 ----

    /**
     * 字段自身只读，或沿 parentId 上溯任一容器只读。
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, array<string, mixed>>  $byId
     */
    private function isEffectivelyReadonly(array $field, array $byId): bool
    {
        $guard = 0;
        $current = $field;
        while ($guard < 32) {
            if (($current['readonly'] ?? false) === true) {
                return true;
            }
            $parentId = trim((string) ($current['parentId'] ?? ''));
            if ($parentId === '' || ! isset($byId[$parentId])) {
                return false;
            }
            $current = $byId[$parentId];
            $guard++;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, array<string, mixed>>  $byId
     */
    private function hasSubformAncestor(array $field, array $byId): bool
    {
        $guard = 0;
        $parentId = trim((string) ($field['parentId'] ?? ''));
        while ($parentId !== '' && isset($byId[$parentId]) && $guard < 32) {
            $parent = $byId[$parentId];
            if ((string) ($parent['type'] ?? '') === 'subform') {
                return true;
            }
            $parentId = trim((string) ($parent['parentId'] ?? ''));
            $guard++;
        }

        return false;
    }

    /** @param  array<string, mixed>  $field */
    private function isFormulaField(array $field): bool
    {
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];

        return trim((string) ($settings['formulaText'] ?? '')) !== '';
    }
}
