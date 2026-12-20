<?php

namespace App\Jdy2Rules;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Jdy2\NamedLock;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;

/**
 * jdy2 overlay（第四波 Z2）：表单校验规则引擎。签名按契约 product/26 §2，Z1 导入直接调用。
 *
 * 企业：签名里没有 company_id（契约如此），默认取当前请求头 X-Company-Id；命令行 / 测试 / 不在请求里时用 forCompany() 指定。
 * 规则与最新定义在一个实例里按 (system_id, column_id) 缓存，服务容器里是 scoped（每个请求一份），Z1 逐行调用不会重复查库。
 *
 * 六种规则：unique / range / pattern / required_if / ref_precondition / lock，配置格式见 RuleConfigValidator。
 * 按 sort 顺序全部校验，错误一次全返回；字段已被删掉的规则自动跳过（配置页标红）。
 */
final class FormRuleEngine
{
    private ?int $companyId = null;

    /** @var array<string, list<array<string, mixed>>> */
    private array $rulesCache = [];

    /** @var array<string, RuleSchema|null> */
    private array $schemaCache = [];

    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly TenantMongoWriter $mongo,
        private readonly AppObjectNames $names,
        private readonly RuleRepository $repo,
    ) {}

    /** 指定企业（不在 HTTP 请求里调用时必须先调它）。返回自身，方便链式。 */
    public function forCompany(int $companyId): self
    {
        if ($this->companyId !== $companyId) {
            $this->companyId = $companyId;
            $this->rulesCache = [];
            $this->schemaCache = [];
            $this->rawSchemaCache = [];
        }

        return $this;
    }

    public static function enabled(): bool
    {
        return (bool) config('jdy2_form_rules.enabled', true);
    }

    private function company(): int
    {
        if ($this->companyId === null || $this->companyId <= 0) {
            $cid = 0;
            if (app()->bound('request')) {
                $cid = (int) request()->headers->get('X-Company-Id', 0);
            }
            if ($cid <= 0) {
                throw new \RuntimeException('FormRuleEngine: company_id unknown, call forCompany() first');
            }
            $this->companyId = $cid;
        }

        return $this->companyId;
    }

    /** 清掉缓存（规则被改之后同一请求内再校验时用） */
    public function forget(int $systemId, int $columnId): void
    {
        $k = $systemId.':'.$columnId;
        unset($this->rulesCache[$k], $this->schemaCache[$k], $this->rawSchemaCache[$k]);
    }

    // ------------------------------------------------------------------ 契约接口

    /**
     * @param  array  $fieldSchema  最新定义的 fieldSchema（扁平数组）
     * @param  array  $rootValues  将要写入的主表值（code => 值，已做数字归一；编辑时是合并后的完整值）
     * @param  array|null  $before  编辑/合并时的旧主表值；新增为 null
     * @param  string  $mode  create|update|import|delete
     * @param  string|null  $instanceId  编辑时排除自身做唯一判断
     * @param  RuleViewer|null  $viewer  替谁校验（决定碰到他看不到的记录时怎么说）；null = 内部调用，照实说
     * @return array<int, array{field: ?string, rule_id: string, message: string}> 空数组 = 通过
     */
    public function validate(int $systemId, int $columnId, array $fieldSchema, array $rootValues,
        ?array $before, string $mode, ?string $instanceId, int $userId, bool $isSuperAdmin, ?RuleViewer $viewer = null): array
    {
        if (! self::enabled() || $systemId <= 0 || $columnId <= 0) {
            return [];
        }
        $rules = $this->rules($systemId, $columnId);
        if ($rules === []) {
            return [];
        }

        return $this->evaluate($rules, $systemId, $columnId, new RuleSchema($fieldSchema), $rootValues, $before, $mode, $instanceId, $isSuperAdmin, $viewer);
    }

    /** 唯一规则涉及的字段组（Z1 用作默认查重字段） @return array<int, string[]> */
    public function uniqueFieldGroups(int $systemId, int $columnId): array
    {
        if (! self::enabled()) {
            return [];
        }
        $out = [];
        foreach ($this->rules($systemId, $columnId) as $rule) {
            if ($rule['type'] === 'unique') {
                $out[] = array_values((array) ($rule['config']['fields'] ?? []));
            }
        }

        return $out;
    }

    /**
     * 唯一规则加锁：按「企业 + 表单 + 规则 + 规范化后的值」拿 MySQL 命名锁，在锁内执行 $fn。
     * 拿不到锁抛 RuleLockBusy（中间件转成 409 FORM_RULE_BUSY）。没有唯一规则、值为空时不加锁直接执行。
     */
    public function withUniqueLocks(int $systemId, int $columnId, array $rootValues, callable $fn): mixed
    {
        $names = [];
        if (self::enabled()) {
            $company = $this->company();
            foreach ($this->rules($systemId, $columnId) as $rule) {
                if ($rule['type'] !== 'unique') {
                    continue;
                }
                $key = $this->uniqueKey((array) ($rule['config']['fields'] ?? []), $rootValues);
                if ($key !== null) {
                    $names[] = NamedLock::name('jdy2rule', (string) $company, (string) $systemId, (string) $columnId, $rule['id'], $key);
                }
            }
        }
        $names = array_values(array_unique($names));
        sort($names);
        $held = [];
        $wait = max(1, (int) config('jdy2_form_rules.unique_lock_wait_seconds', 5));
        try {
            foreach ($names as $n) {
                if (! NamedLock::acquire($n, $wait)) {
                    throw new RuleLockBusy('form rule lock busy');
                }
                $held[] = $n;
            }

            return $fn();
        } finally {
            foreach (array_reverse($held) as $n) {
                NamedLock::release($n);
            }
        }
    }

    // ------------------------------------------------------------------ 给控制器 / 中间件用

    /** 已保存规则（按 sort），带 broken_fields（被删字段）；不过滤启停 */
    public function rulesWithStatus(int $systemId, int $columnId): array
    {
        $schema = $this->latestSchema($systemId, $columnId);
        $out = [];
        foreach ($this->repo->list($this->company(), $systemId, $columnId) as $rule) {
            $broken = $schema === null ? [] : array_values(array_filter(
                RuleConfigValidator::referencedFields($rule),
                static fn (string $code) => ! $schema->has($code)
            ));
            $rule['broken_fields'] = $broken;
            $rule['effective'] = $rule['enabled'] && $broken === [];
            $out[] = $rule;
        }

        return $out;
    }

    /** 生效中的规则：启用且引用字段都还在 */
    public function rules(int $systemId, int $columnId): array
    {
        $key = $systemId.':'.$columnId;
        if (! array_key_exists($key, $this->rulesCache)) {
            $this->rulesCache[$key] = array_values(array_filter(
                $this->rulesWithStatus($systemId, $columnId),
                static fn (array $r) => $r['effective']
            ));
        }

        return $this->rulesCache[$key];
    }

    /** 某表单最新定义的主表字段；没有定义返回 null */
    public function latestSchema(int $systemId, int $columnId): ?RuleSchema
    {
        $key = $systemId.':'.$columnId;
        if (! array_key_exists($key, $this->schemaCache)) {
            $fs = $this->latestFieldSchema($systemId, $columnId);
            $this->schemaCache[$key] = $fs === null ? null : new RuleSchema($fs);
        }

        return $this->schemaCache[$key];
    }

    /** @var array<string, array|null> */
    private array $rawSchemaCache = [];

    /** @return array<int, array<string, mixed>>|null 最新定义的 fieldSchema（同一实例内缓存）；没有定义返回 null */
    public function latestFieldSchema(int $systemId, int $columnId): ?array
    {
        $key = $systemId.':'.$columnId;
        if (! array_key_exists($key, $this->rawSchemaCache)) {
            $this->rawSchemaCache[$key] = $this->loadLatestFieldSchema($systemId, $columnId);
        }

        return $this->rawSchemaCache[$key];
    }

    private function loadLatestFieldSchema(int $systemId, int $columnId): ?array
    {
        $company = $this->company();
        $conn = RuleRepository::tenantConn($this->connections, $company);
        try {
            $def = DB::connection($conn)->table($this->names->formDefinitions($systemId))
                ->where('system_id', $systemId)->where('column_id', $columnId)
                ->orderByDesc('id')->first(['id', 'mongo_object_id']);
        } catch (\Throwable $e) {
            Log::warning('jdy2.form_rules.definition_lookup_failed', ['error' => $e->getMessage()]);

            return null;
        }
        $oid = $def !== null ? (string) ($def->mongo_object_id ?? '') : '';
        if ($oid === '' || strlen($oid) !== 24 || ! ctype_xdigit($oid)) {
            return null;
        }
        $doc = $this->mongo->findOneById($this->connections->tenantMysqlDatabaseName($company), $this->names->mongoFormSchemas($systemId), $oid);
        $fs = is_array($doc) ? ($doc['schema']['fieldSchema'] ?? null) : null;

        return is_array($fs) ? array_values($fs) : [];
    }

    /**
     * 按给定的规则列表执行（试算时可以传尚未保存的规则）。
     *
     * @param  list<array<string, mixed>>  $rules
     */
    public function evaluate(array $rules, int $systemId, int $columnId, RuleSchema $schema, array $values,
        ?array $before, string $mode, ?string $instanceId, bool $isSuperAdmin, ?RuleViewer $viewer = null, bool $alreadyFailed = false): array
    {
        $errors = [];
        $unseenDuplicate = false;
        foreach ($rules as $rule) {
            if (! ($rule['enabled'] ?? true)) {
                continue;
            }
            $type = (string) ($rule['type'] ?? '');
            $applyOn = (array) ($rule['apply_on'] ?? []);
            if ($mode === 'delete') {
                if ($type !== 'lock' || ! ($rule['config']['lock_delete'] ?? false)) {
                    continue;
                }
            } elseif ($type === 'lock') {
                if ($before === null || ! in_array($mode, ['update', 'import'], true)) {
                    continue;
                }
            } elseif (! in_array($mode, $applyOn, true)) {
                continue;
            }
            try {
                $found = match ($type) {
                    'unique' => $this->checkUnique($rule, $systemId, $columnId, $schema, $values, $before, $instanceId, $viewer, $unseenDuplicate),
                    'range' => $this->checkRange($rule, $schema, $values),
                    'pattern' => $this->checkPattern($rule, $schema, $values),
                    'required_if' => $this->checkRequiredIf($rule, $schema, $values),
                    'ref_precondition' => $this->checkRef($rule, $schema, $values, $before, $viewer),
                    'lock' => $this->checkLock($rule, $schema, $values, (array) $before, $mode, $isSuperAdmin),
                    default => [],
                };
            } catch (\Throwable $e) {
                // 规则本身出错（库不可用等）：拒绝提交，不静默放过
                Log::error('jdy2.form_rules.evaluate_failed', ['rule_id' => $rule['id'] ?? '', 'type' => $type, 'error' => $e->getMessage()]);
                $found = [[null, '数据校验暂时不可用，请稍后重试']];
            }
            $custom = trim((string) ($rule['message'] ?? ''));
            if ($found === [[null, self::TOO_MANY_UNSEEN]]) {
                $custom = ''; // 规则自己的提示语说的是「重复」，次数用完时不能用它
            }
            foreach ($found as [$field, $msg]) {
                $errors[] = ['field' => $field, 'rule_id' => (string) ($rule['id'] ?? ''), 'message' => $custom !== '' ? $custom : $msg];
            }
        }
        // 和看不到的记录重复：别的都没问题时才说（否则故意填错一处就能不留记录地反复试），而且只说重复
        if ($unseenDuplicate && $viewer !== null && ! $viewer->preview && $errors === [] && ! $alreadyFailed) {
            $viewer->hit($systemId, $columnId);
            $errors[] = ['field' => null, 'rule_id' => '', 'message' => $viewer->exhausted($systemId, $columnId) ? self::TOO_MANY_UNSEEN : self::UNSEEN_DUPLICATE];
        }

        return $errors;
    }

    public const UNSEEN_DUPLICATE = '和已有的数据重复，不能保存。在你能看到的数据里找不到的话，请联系管理员核对';

    public const TOO_MANY_UNSEEN = '重复的次数太多，请过一段时间再提交，或联系管理员处理';

    // ------------------------------------------------------------------ 各类型

    private function q(RuleSchema $s, string $code): string
    {
        return '「'.$s->label($code).'」';
    }

    /** 规范化后的组合键；任一字段为空返回 null（空值不参与唯一） */
    private function uniqueKey(array $fields, array $values): ?string
    {
        $parts = [];
        foreach ($fields as $f) {
            $v = $values[$f] ?? null;
            if (ValueTools::isEmpty($v)) {
                return null;
            }
            $s = ValueTools::scalar($v);
            if ($s === null) {
                return null;
            }
            $parts[] = $s;
        }

        return $parts === [] ? null : implode("\u{1F}", $parts);
    }

    private function checkUnique(array $rule, int $systemId, int $columnId, RuleSchema $schema, array $values, ?array $before, ?string $instanceId, ?RuleViewer $viewer, bool &$unseen): array
    {
        $fields = array_values((array) ($rule['config']['fields'] ?? []));
        $key = $this->uniqueKey($fields, $values);
        if ($key === null) {
            return [];
        }
        // 编辑时这几个字段没变，就不再查（历史重复数据不该挡住改别的字段）
        if ($before !== null && $this->uniqueKey($fields, $before) === $key) {
            return [];
        }
        $statuses = ['submitted'];
        if ($rule['config']['include_drafts'] ?? false) {
            $statuses[] = 'draft';
        }
        $filter = ['system_id' => $systemId, 'column_id' => $columnId, 'status' => ['$in' => $statuses]];
        if ($instanceId !== null && strlen($instanceId) === 24 && ctype_xdigit($instanceId)) {
            $filter['_id'] = ['$ne' => new ObjectId($instanceId)];
        }
        foreach ($fields as $f) {
            $path = 'root_values.'.$f;
            $v = $values[$f];
            $n = ValueTools::toNumber($v);
            if ($schema->isNumber($f) && $n !== null) {
                $alts = [$n, ValueTools::numberString($n)];
                if (floor($n) === $n && abs($n) < PHP_INT_MAX) {
                    $alts[] = (int) $n;
                }
                $filter[$path] = ['$in' => $alts];
            } else {
                $filter[$path] = new Regex(self::looseRegex((string) ValueTools::scalar($v)), 's');
            }
        }
        $company = $this->company();
        $restricted = $viewer !== null && $viewer->restricted();
        if ($restricted && ! $viewer->preview) {
            // 次数用完之后不再比对：撞没撞上回答都一样，再试也试不出东西
            if ($viewer->exhausted($systemId, $columnId)) {
                return [[null, self::TOO_MANY_UNSEEN]];
            }
            $viewer->probed = true;
        }
        $limit = (int) config('jdy2_form_rules.unique_candidate_limit', 200);
        $rows = $this->mongo->findLimitedSorted(
            $this->connections->tenantMysqlDatabaseName($company),
            $this->names->mongoFormInstances($systemId),
            $filter,
            ['_id' => 1],
            $limit
        );
        foreach ($rows as $row) {
            $rv = is_array($row['root_values'] ?? null) ? $row['root_values'] : [];
            if ($this->uniqueKey($fields, $rv) === $key) {
                if ($restricted && ! $viewer->sees((int) ($row['created_by'] ?? 0))) {
                    $unseen = true;

                    continue;
                }
                $labels = implode('+', array_map(fn ($f) => $this->q($schema, $f), $fields));

                return [[$fields[0], $labels.(count($fields) > 1 ? '的组合' : '').'已存在相同的值，不能重复']];
            }
        }

        return [];
    }

    /**
     * 「规范化后相等」的粗筛正则：两端允许空白，每个字符允许半角 / 全角、大写 / 小写。
     * 输入是 normalizeText 之后的串（已转半角、小写）；正则里只放字面字符，不含任何用户控制的元字符。
     */
    public static function looseRegex(string $normalized): string
    {
        $ws = '[\s　 ]*';
        $out = '^'.$ws;
        foreach (mb_str_split($normalized, 1, 'UTF-8') as $ch) {
            $cp = mb_ord($ch, 'UTF-8');
            if ($ch === ' ') {
                $out .= '[ 　]';
            } elseif ($cp >= 0x21 && $cp <= 0x7E) {
                $alts = [$ch, mb_chr($cp + 0xFEE0, 'UTF-8')];
                if (ctype_alpha($ch)) {
                    $up = strtoupper($ch);
                    $alts[] = $up;
                    $alts[] = mb_chr(ord($up) + 0xFEE0, 'UTF-8');
                }
                $out .= '['.implode('', array_map(static fn ($a) => preg_match('/^[\\\\\]\[\^\-]$/', $a) ? '\\'.$a : $a, $alts)).']';
            } else {
                $out .= preg_quote($ch, '/');
            }
        }

        return $out.$ws.'$';
    }

    private function bound(array $b, array $values): mixed
    {
        if (($b['kind'] ?? '') === 'field') {
            $v = $values[(string) ($b['field'] ?? '')] ?? null;

            return ValueTools::isEmpty($v) ? null : $v;
        }

        return $b['value'] ?? null;
    }

    private function boundText(array $b, RuleSchema $schema): string
    {
        return ($b['kind'] ?? '') === 'field' ? $this->q($schema, (string) $b['field']) : (string) ($b['value'] ?? '');
    }

    private function checkRange(array $rule, RuleSchema $schema, array $values): array
    {
        $c = (array) $rule['config'];
        $f = (string) ($c['field'] ?? '');
        $v = $values[$f] ?? null;
        if ($f === '' || ValueTools::isEmpty($v)) {
            return [];
        }
        $isDate = $schema->isDate($f);
        $cmp = static function (mixed $a, mixed $b) use ($isDate): ?int {
            if ($isDate) {
                $ta = ValueTools::toTimestamp($a);
                $tb = ValueTools::toTimestamp($b);

                return $ta === null || $tb === null ? null : $ta <=> $tb;
            }
            $na = ValueTools::toNumber($a);
            $nb = ValueTools::toNumber($b);

            return $na === null || $nb === null ? null : $na <=> $nb;
        };
        $label = $this->q($schema, $f);
        $minB = is_array($c['min'] ?? null) ? $c['min'] : null;
        $maxB = is_array($c['max'] ?? null) ? $c['max'] : null;
        $min = $minB !== null ? $this->bound($minB, $values) : null;
        $max = $maxB !== null ? $this->bound($maxB, $values) : null;
        if ($cmp($v, $v) === null) {
            return [[$f, $label.($isDate ? '不是合法日期' : '不是合法数字')]];
        }
        $range = ($min !== null && $max !== null)
            ? '应在 '.$this->boundText($minB, $schema).' 到 '.$this->boundText($maxB, $schema).' 之间'
            : null;
        if ($min !== null && ($r = $cmp($v, $min)) !== null && $r < 0) {
            return [[$f, $label.($range ?? ($isDate ? '不能早于 ' : '不能小于 ').$this->boundText($minB, $schema))]];
        }
        if ($max !== null && ($r = $cmp($v, $max)) !== null && $r > 0) {
            return [[$f, $label.($range ?? ($isDate ? '不能晚于 ' : '不能大于 ').$this->boundText($maxB, $schema))]];
        }

        return [];
    }

    private function checkPattern(array $rule, RuleSchema $schema, array $values): array
    {
        $c = (array) $rule['config'];
        $f = (string) ($c['field'] ?? '');
        $v = $values[$f] ?? null;
        if ($f === '' || ValueTools::isEmpty($v)) {
            return [];
        }
        $text = is_scalar($v) ? (string) $v : '';
        $preset = (string) ($c['preset'] ?? '');
        $ok = $text !== '' && PatternChecks::matches($preset, $text, isset($c['regex']) ? (string) $c['regex'] : null, (bool) ($c['ignore_case'] ?? false));
        if ($ok) {
            return [];
        }
        $what = PatternChecks::PRESET_LABELS[$preset] ?? '要求的格式';

        return [[$f, $this->q($schema, $f).'格式不正确'.($preset === 'custom' ? '' : '，应为有效的'.$what)]];
    }

    private function opText(string $op, mixed $value): string
    {
        $v = is_array($value) ? implode('、', array_map('strval', $value)) : (string) $value;

        return match ($op) {
            'eq' => '为「'.$v.'」',
            'ne' => '不为「'.$v.'」',
            'in' => '为「'.$v.'」之一',
            'not_in' => '不为「'.$v.'」中任何一个',
            'empty' => '为空',
            'not_empty' => '不为空',
            'gt' => '大于 '.$v,
            'lt' => '小于 '.$v,
            default => '满足条件',
        };
    }

    private function checkRequiredIf(array $rule, RuleSchema $schema, array $values): array
    {
        $c = (array) $rule['config'];
        $w = (array) ($c['when'] ?? []);
        $wf = (string) ($w['field'] ?? '');
        if ($wf === '' || ! ValueTools::test($values[$wf] ?? null, (string) ($w['op'] ?? ''), $w['value'] ?? null)) {
            return [];
        }
        $out = [];
        foreach ((array) ($c['fields'] ?? []) as $f) {
            if (ValueTools::isEmpty($values[$f] ?? null)) {
                $out[] = [$f, $this->q($schema, $f).'为必填项（'.$this->q($schema, $wf).$this->opText((string) $w['op'], $w['value'] ?? null).'时）'];
            }
        }

        return $out;
    }

    /** @return list<string> 选择数据字段里存的被关联实例 id */
    private static function refIds(mixed $v): array
    {
        $items = is_array($v) && array_is_list($v) ? $v : [$v];
        $ids = [];
        foreach ($items as $it) {
            $id = null;
            if (is_array($it)) {
                $id = $it['mongoInstanceId'] ?? $it['mongo_instance_id'] ?? $it['instanceId'] ?? $it['id'] ?? null;
            } elseif (is_string($it)) {
                $id = $it;
            }
            if (is_string($id) && strlen($id) === 24 && ctype_xdigit($id)) {
                $ids[] = strtolower($id);
            }
        }

        return array_values(array_unique($ids));
    }

    private function checkRef(array $rule, RuleSchema $schema, array $values, ?array $before = null, ?RuleViewer $viewer = null): array
    {
        $c = (array) $rule['config'];
        $f = (string) ($c['field'] ?? '');
        $v = $values[$f] ?? null;
        if ($f === '' || ValueTools::isEmpty($v)) {
            return [];
        }
        $srcSystem = (int) ($c['source_system_id'] ?? 0);
        $srcColumn = (int) ($c['source_column_id'] ?? 0);
        $target = (string) ($c['target_field'] ?? '');
        $ids = self::refIds($v);
        $label = $this->q($schema, $f);
        if ($ids === []) {
            return [[$f, $label.'关联的记录无法识别']];
        }
        $company = $this->company();
        // 这次新选的记录要在本人能看到的范围里；看不到的、不存在的、已删除的回答完全一样，试不出别人的数据。
        // 原来就选着的不重新核对：记录可能是别人建的，他只是来改别的字段。
        $changed = $viewer === null ? [] : array_values(array_diff($ids, self::refIds($before[$f] ?? null)));
        $seenBy = null;
        if ($changed !== []) {
            try {
                $seenBy = app(\App\Jdy2\ColumnAccess::class)->of($viewer->companyId, $viewer->userId, $srcSystem, $srcColumn);
            } catch (\Throwable $e) {
                Log::warning('jdy2.form_rules.ref_access_failed', ['error' => $e->getMessage()]);

                return [[$f, $label.'暂时无法核对关联记录的权限，请稍后再试']];
            }
        }
        $docs = $this->mongo->findManyByIds($this->connections->tenantMysqlDatabaseName($company), $this->names->mongoFormInstances($srcSystem), $ids);
        $targetLabel = trim((string) ($c['target_label'] ?? '')) ?: $target;
        foreach ($ids as $id) {
            $doc = $docs[$id] ?? null;
            if ($seenBy !== null && in_array($id, $changed, true)) {
                $visible = $seenBy['can_read'] && is_array($doc)
                    && ! in_array((string) ($doc['status'] ?? ''), ['deleted', 'draft'], true)
                    && (int) ($doc['system_id'] ?? 0) === $srcSystem && (int) ($doc['column_id'] ?? 0) === $srcColumn
                    && ($seenBy['created_by'] === null || in_array((int) ($doc['created_by'] ?? 0), $seenBy['created_by'], true));
                if (! $visible) {
                    return [[$f, self::refNotVisible($label)]];
                }
            }
            if (! is_array($doc) || (string) ($doc['status'] ?? '') === 'deleted'
                || (int) ($doc['system_id'] ?? 0) !== $srcSystem || (int) ($doc['column_id'] ?? 0) !== $srcColumn) {
                return [[$f, $label.'关联的记录不存在或已删除']];
            }
            $rv = is_array($doc['root_values'] ?? null) ? $doc['root_values'] : [];
            if (! ValueTools::test($rv[$target] ?? null, (string) ($c['op'] ?? ''), $c['value'] ?? null)) {
                return [[$f, $label.'关联的记录不满足条件：「'.$targetLabel.'」应'.$this->opText((string) $c['op'], $c['value'] ?? null)]];
            }
        }

        return [];
    }

    private static function refNotVisible(string $label): string
    {
        return $label.'关联的记录不存在，或者你没有查看它的权限';
    }

    /** 记录当前（改之前）是否处于锁定状态 */
    public static function lockActive(array $config, array $before, ?int $now = null): bool
    {
        $now ??= time();
        $has = false;
        if (isset($config['when']) && is_array($config['when'])) {
            $has = true;
            $w = $config['when'];
            if (! ValueTools::test($before[(string) ($w['field'] ?? '')] ?? null, (string) ($w['op'] ?? ''), $w['value'] ?? null)) {
                return false;
            }
        }
        if (isset($config['date']) && is_array($config['date'])) {
            $has = true;
            $d = $config['date'];
            $ts = ValueTools::toTimestamp($before[(string) ($d['field'] ?? '')] ?? null);
            if ($ts === null) {
                return false;
            }
            $tz = new \DateTimeZone((string) config('jdy2_audit.business_timezone', 'Asia/Shanghai'));
            $day = (new \DateTimeImmutable('@'.$ts))->setTimezone($tz)->setTime(0, 0)->modify('+'.(int) ($d['days'] ?? 0).' days');
            $today = (new \DateTimeImmutable('@'.$now))->setTimezone($tz)->setTime(0, 0);
            // within（默认，契约原文）：日期 + N 天 > 今天 → 锁（「处置后 6 个月内锁定」）；expired：日期 + N 天 <= 今天 → 锁（过了 N 天才锁）
            $locked = ($d['mode'] ?? 'within') !== 'expired' ? $day > $today : $day <= $today;
            if (! $locked) {
                return false;
            }
        }

        return $has;
    }

    private function checkLock(array $rule, RuleSchema $schema, array $values, array $before, string $mode, bool $isSuperAdmin): array
    {
        $c = (array) $rule['config'];
        if (($c['exempt_super_admin'] ?? false) && $isSuperAdmin) {
            return [];
        }
        if (! self::lockActive($c, $before)) {
            return [];
        }
        if ($mode === 'delete') {
            return [[null, '该记录已锁定，不能删除']];
        }
        $fields = (array) ($c['fields'] ?? []);
        if ($fields === []) {
            return [[null, '该记录已锁定，不能修改']];
        }
        $out = [];
        foreach ($fields as $f) {
            if (array_key_exists($f, $values) && ! ValueTools::same($before[$f] ?? null, $values[$f])) {
                $out[] = [$f, $this->q($schema, $f).'已锁定，不能修改'];
            }
        }

        return $out;
    }
}
