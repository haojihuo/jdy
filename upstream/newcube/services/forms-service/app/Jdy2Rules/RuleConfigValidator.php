<?php

namespace App\Jdy2Rules;

/**
 * jdy2 overlay（第四波 Z2）：保存规则前的校验与规范化。只认白名单里的键，其余丢弃。
 *
 * 各类型 config（字段一律按 code 引用，只能是主表字段）：
 *   unique            {fields: [code×1–3], include_drafts: bool}
 *   range             {field, min?: {kind: value|field, value?, field?}, max?: 同上}     数字 / 日期字段，至少一端
 *   pattern           {field, preset: mobile|tel|email|uscc|id_card|custom, regex?, ignore_case?: bool}
 *   required_if       {when: {field, op, value?}, fields: [code×1–20]}
 *   ref_precondition  {field: 选择数据字段, target_field: 被关联表单字段 code, target_label?, op, value?}
 *   lock              {when?: {field, op, value?}, date?: {field, days, mode: within（默认，N 天内锁）|expired（满 N 天后锁）}, fields: [code…]（空 = 整条记录）,
 *                      exempt_super_admin: bool, lock_delete: bool}
 */
final class RuleConfigValidator
{
    private const COND_TYPES = ['radio', 'select', 'checkbox', 'multi_select', 'number', 'currency', 'percent',
        'input_text', 'text', 'textarea', 'input', 'date_time', 'date', 'datetime', 'member_picker', 'department_picker', 'serial_number'];

    /** @var array<string, string> */
    private array $errors = [];

    /**
     * @param  array<string, mixed>  $input  请求体
     * @param  array<string, mixed>|null  $existing  编辑时的原规则（没给的键沿用）
     * @return array{0: ?array, 1: array<string, string>}  [规范化后的规则, 错误]
     */
    public function validate(array $input, RuleSchema $schema, ?array $existing = null, ?callable $sourceSchemaLoader = null): array
    {
        $this->errors = [];
        $type = (string) ($input['type'] ?? ($existing['type'] ?? ''));
        if (! in_array($type, RuleRepository::TYPES, true)) {
            return [null, ['type' => '规则类型不正确']];
        }
        $name = trim((string) ($input['name'] ?? ($existing['name'] ?? '')));
        if (mb_strlen($name) > 100) {
            $this->errors['name'] = '规则名称不超过 100 个字符';
        }
        $message = trim((string) ($input['message'] ?? ($existing['message'] ?? '')));
        if (mb_strlen($message) > 200) {
            $this->errors['message'] = '提示文案不超过 200 个字符';
        }
        $enabled = array_key_exists('enabled', $input) ? filter_var($input['enabled'], FILTER_VALIDATE_BOOLEAN) : (bool) ($existing['enabled'] ?? true);
        $applyOnRaw = $input['apply_on'] ?? ($existing['apply_on'] ?? RuleRepository::APPLY_ON);
        $applyOn = is_array($applyOnRaw) ? array_values(array_unique(array_filter(array_map('strval', $applyOnRaw),
            static fn ($s) => in_array($s, RuleRepository::APPLY_ON, true)))) : [];
        if ($type !== 'lock' && $applyOn === []) {
            $this->errors['apply_on'] = '至少选择一个生效场景（新增 / 编辑 / 导入）';
        }
        $rawConfig = $input['config'] ?? ($existing['config'] ?? []);
        if (! is_array($rawConfig)) {
            $rawConfig = [];
        }

        $config = match ($type) {
            'unique' => $this->unique($rawConfig, $schema),
            'range' => $this->range($rawConfig, $schema),
            'pattern' => $this->pattern($rawConfig, $schema),
            'required_if' => $this->requiredIf($rawConfig, $schema),
            'ref_precondition' => $this->refPrecondition($rawConfig, $schema, $sourceSchemaLoader),
            'lock' => $this->lock($rawConfig, $schema),
        };
        if ($type === 'lock') {
            // 锁定只管已有记录：生效场景只有编辑、导入更新
            $applyOn = array_values(array_intersect($applyOn, ['update', 'import']));
            if ($applyOn === []) {
                $applyOn = ['update', 'import'];
            }
        }

        if ($this->errors !== []) {
            return [null, $this->errors];
        }

        return [[
            'type' => $type,
            'name' => $name,
            'config' => $config,
            'message' => $message,
            'enabled' => $enabled,
            'apply_on' => $applyOn,
        ], []];
    }

    private function code(mixed $v): string
    {
        return is_string($v) || is_int($v) ? trim((string) $v) : '';
    }

    private function requireField(string $key, mixed $code, RuleSchema $schema, ?array $types = null): ?string
    {
        $c = $this->code($code);
        if ($c === '' || ! $schema->has($c)) {
            $this->errors[$key] = '请选择表单里存在的主表字段';

            return null;
        }
        if ($types !== null && ! in_array($schema->type($c), $types, true)) {
            $this->errors[$key] = '字段「'.$schema->label($c).'」的类型不支持这种规则';

            return null;
        }

        return $c;
    }

    /** @return list<string> */
    private function fieldList(string $key, mixed $list, RuleSchema $schema, int $min, int $max, ?array $types = null): array
    {
        if (! is_array($list)) {
            $list = [];
        }
        $out = [];
        foreach ($list as $code) {
            $c = $this->requireField($key, $code, $schema, $types);
            if ($c !== null && ! in_array($c, $out, true)) {
                $out[] = $c;
            }
        }
        if (count($out) < $min || count($out) > $max) {
            $this->errors[$key] ??= $min === $max ? "需要选择 {$min} 个字段" : "需要选择 {$min}–{$max} 个字段";
        }

        return $out;
    }

    private function unique(array $c, RuleSchema $schema): array
    {
        return [
            'fields' => $this->fieldList('config.fields', $c['fields'] ?? [], $schema, 1, 3, RuleSchema::UNIQUE_TYPES),
            'include_drafts' => filter_var($c['include_drafts'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    private function range(array $c, RuleSchema $schema): array
    {
        $field = $this->requireField('config.field', $c['field'] ?? '', $schema, array_merge(RuleSchema::NUMBER_TYPES, RuleSchema::DATE_TYPES));
        $out = ['field' => $field];
        $isDate = $field !== null && $schema->isDate($field);
        foreach (['min', 'max'] as $end) {
            $b = $c[$end] ?? null;
            if (! is_array($b) || ($b['kind'] ?? '') === '' || (($b['kind'] ?? '') === 'value' && ValueTools::isEmpty($b['value'] ?? null))) {
                continue;
            }
            if ($b['kind'] === 'field') {
                $ref = $this->requireField("config.{$end}.field", $b['field'] ?? '', $schema,
                    $isDate ? RuleSchema::DATE_TYPES : RuleSchema::NUMBER_TYPES);
                if ($ref !== null && $ref === $field) {
                    $this->errors["config.{$end}.field"] = '不能引用字段自身';
                }
                $out[$end] = ['kind' => 'field', 'field' => $ref];
            } elseif ($b['kind'] === 'value') {
                $v = $b['value'];
                if ($isDate) {
                    if (ValueTools::toTimestamp($v) === null) {
                        $this->errors["config.{$end}.value"] = '请填写合法日期';
                    }
                    $out[$end] = ['kind' => 'value', 'value' => is_string($v) ? trim($v) : $v];
                } else {
                    $n = ValueTools::toNumber($v);
                    if ($n === null) {
                        $this->errors["config.{$end}.value"] = '请填写数字';
                    }
                    $out[$end] = ['kind' => 'value', 'value' => $n];
                }
            } else {
                $this->errors["config.{$end}"] = '范围端点写法不正确';
            }
        }
        if (! isset($out['min']) && ! isset($out['max'])) {
            $this->errors['config.min'] ??= '最小值、最大值至少填一个';
        }
        if (isset($out['min']['value'], $out['max']['value'])
            && ($cmp = ValueTools::compare($out['min']['value'], $out['max']['value'])) !== null && $cmp > 0) {
            $this->errors['config.max'] = '最大值不能小于最小值';
        }

        return $out;
    }

    private function pattern(array $c, RuleSchema $schema): array
    {
        $field = $this->requireField('config.field', $c['field'] ?? '', $schema, ['input_text', 'text', 'textarea', 'input', 'phone', 'email']);
        $preset = (string) ($c['preset'] ?? '');
        if (! in_array($preset, PatternChecks::PRESETS, true)) {
            $this->errors['config.preset'] = '请选择格式';
        }
        $out = ['field' => $field, 'preset' => $preset];
        if ($preset === 'custom') {
            $regex = is_string($c['regex'] ?? null) ? (string) $c['regex'] : '';
            if (($why = PatternChecks::validateCustom($regex)) !== null) {
                $this->errors['config.regex'] = $why;
            }
            $out['regex'] = $regex;
            $out['ignore_case'] = filter_var($c['ignore_case'] ?? false, FILTER_VALIDATE_BOOLEAN);
        }

        return $out;
    }

    private function condition(string $key, mixed $w, RuleSchema $schema): ?array
    {
        if (! is_array($w)) {
            $this->errors[$key] = '请设置条件';

            return null;
        }
        $field = $this->requireField($key.'.field', $w['field'] ?? '', $schema, self::COND_TYPES);
        $op = (string) ($w['op'] ?? '');
        if (! in_array($op, ValueTools::OPS, true)) {
            $this->errors[$key.'.op'] = '条件运算符不正确';
        }

        return ['field' => $field, 'op' => $op, 'value' => $this->condValue($key, $op, $w['value'] ?? null)];
    }

    private function condValue(string $key, string $op, mixed $v): mixed
    {
        if (in_array($op, ['empty', 'not_empty'], true)) {
            return null;
        }
        if (in_array($op, ['in', 'not_in'], true)) {
            $list = is_array($v) ? array_values($v) : (is_scalar($v) ? [$v] : []);
            $list = array_values(array_filter(array_map(static fn ($x) => is_scalar($x) ? (is_string($x) ? trim($x) : $x) : null, $list),
                static fn ($x) => $x !== null && $x !== ''));
            if ($list === [] || count($list) > 100) {
                $this->errors[$key.'.value'] = '请填写 1–100 个比较值';
            }

            return $list;
        }
        if (! is_scalar($v) || (is_string($v) && trim($v) === '')) {
            $this->errors[$key.'.value'] = '请填写比较值';

            return null;
        }
        if (is_string($v) && mb_strlen($v) > 500) {
            $this->errors[$key.'.value'] = '比较值过长';
        }

        return is_string($v) ? trim($v) : $v;
    }

    private function requiredIf(array $c, RuleSchema $schema): array
    {
        $when = $this->condition('config.when', $c['when'] ?? null, $schema);
        $fields = $this->fieldList('config.fields', $c['fields'] ?? [], $schema, 1, 20);
        if ($when !== null && in_array($when['field'], $fields, true)) {
            $this->errors['config.fields'] = '必填字段里不能包含条件字段本身';
        }

        return ['when' => $when, 'fields' => $fields];
    }

    private function refPrecondition(array $c, RuleSchema $schema, ?callable $sourceSchemaLoader): array
    {
        $field = $this->requireField('config.field', $c['field'] ?? '', $schema, ['select_data']);
        $target = $this->code($c['target_field'] ?? '');
        if ($target === '' || mb_strlen($target) > 128) {
            $this->errors['config.target_field'] = '请选择被关联表单的字段';
        }
        $op = (string) ($c['op'] ?? '');
        if (! in_array($op, ValueTools::OPS, true)) {
            $this->errors['config.op'] = '条件运算符不正确';
        }
        $out = ['field' => $field, 'target_field' => $target, 'op' => $op, 'value' => $this->condValue('config', $op, $c['value'] ?? null)];
        $settings = $field !== null ? (array) ($schema->field($field)['specialSettings'] ?? []) : [];
        $srcSystem = (int) ($settings['sourceSystemId'] ?? 0);
        $srcColumn = (int) ($settings['sourceColumnId'] ?? 0);
        if ($field !== null && ($srcSystem <= 0 || $srcColumn <= 0)) {
            $this->errors['config.field'] = '这个选择数据字段还没有配置数据来源';
        }
        $out['source_system_id'] = $srcSystem;
        $out['source_column_id'] = $srcColumn;
        if ($target !== '' && $srcSystem > 0 && $srcColumn > 0 && $sourceSchemaLoader !== null) {
            $src = $sourceSchemaLoader($srcSystem, $srcColumn);
            if ($src instanceof RuleSchema) {
                if (! $src->has($target)) {
                    $this->errors['config.target_field'] = '被关联表单里没有这个字段';
                } else {
                    $out['target_label'] = $src->label($target);
                }
            }
        }

        return $out;
    }

    private function lock(array $c, RuleSchema $schema): array
    {
        $out = [];
        if (isset($c['when']) && is_array($c['when']) && ($c['when']['field'] ?? '') !== '') {
            $out['when'] = $this->condition('config.when', $c['when'], $schema);
        }
        if (isset($c['date']) && is_array($c['date']) && ($c['date']['field'] ?? '') !== '') {
            $df = $this->requireField('config.date.field', $c['date']['field'], $schema, RuleSchema::DATE_TYPES);
            $days = filter_var($c['date']['days'] ?? null, FILTER_VALIDATE_INT);
            if ($days === false || $days < 0 || $days > 3650) {
                $this->errors['config.date.days'] = '天数为 0–3650 的整数';
            }
            $mode = (string) ($c['date']['mode'] ?? 'within');
            if (! in_array($mode, ['expired', 'within'], true)) {
                $this->errors['config.date.mode'] = '日期条件写法不正确';
            }
            $out['date'] = ['field' => $df, 'days' => $days === false ? 0 : (int) $days, 'mode' => $mode];
        }
        if (! isset($out['when']) && ! isset($out['date'])) {
            $this->errors['config.when'] ??= '请设置锁定条件（字段条件或日期条件，至少一个）';
        }
        $out['fields'] = isset($c['fields']) && is_array($c['fields']) && $c['fields'] !== []
            ? $this->fieldList('config.fields', $c['fields'], $schema, 1, 100)
            : [];
        $out['exempt_super_admin'] = filter_var($c['exempt_super_admin'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $out['lock_delete'] = filter_var($c['lock_delete'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $out;
    }

    /** 规则里引用到的本表单字段 code（用于「字段被删」检测） */
    public static function referencedFields(array $rule): array
    {
        $c = (array) ($rule['config'] ?? []);
        $out = [];
        foreach (['field'] as $k) {
            if (is_string($c[$k] ?? null) && $c[$k] !== '') {
                $out[] = $c[$k];
            }
        }
        foreach ((array) ($c['fields'] ?? []) as $f) {
            if (is_string($f) && $f !== '') {
                $out[] = $f;
            }
        }
        foreach (['min', 'max'] as $end) {
            if (($c[$end]['kind'] ?? '') === 'field' && is_string($c[$end]['field'] ?? null)) {
                $out[] = $c[$end]['field'];
            }
        }
        if (is_string($c['when']['field'] ?? null)) {
            $out[] = $c['when']['field'];
        }
        if (is_string($c['date']['field'] ?? null)) {
            $out[] = $c['date']['field'];
        }

        return array_values(array_unique($out));
    }
}
