<?php

namespace App\Domain\Forms\MessagePush;

/**
 * 表单字段取值、正文 {{field_id}} 替换、提醒条件匹配。
 * 语义对齐消息推送引擎侧 formFieldRaw / matchFormCondition，便于发送前预替换。
 */
class FormMessageFieldHelper
{
    /** jdy2：只有日期、没有时分的字段，提醒按当天几点算（北京时间）。要改用 .env 的 JDY2_DATE_REMIND_AT */
    public const DAY_REMIND_AT = '09:00';

    /**
     * @param  array<string, mixed>  $fields
     */
    public function fieldRaw(array $fields, string $key): string
    {
        return $this->fieldRawWithMode($fields, $key, 'id');
    }

    /**
     * @param  'id'|'display'|'date_range_display'|'department_display'  $mode
     */
    public function fieldRawWithMode(array $fields, string $key, string $mode = 'id'): string
    {
        $key = trim($key);
        if ($key === '') {
            return '';
        }
        $stringify = match ($mode) {
            'display' => fn (mixed $v): string => $this->stringifyForDisplay($v),
            'date_range_display' => fn (mixed $v): string => $this->stringifyDateRangeForDisplay($v),
            'department_display' => fn (mixed $v): string => $this->stringifyDepartmentForDisplay($v),
            default => fn (mixed $v): string => $this->stringify($v),
        };
        if (array_key_exists($key, $fields)) {
            return $stringify($fields[$key]);
        }
        foreach ($fields as $k => $v) {
            if ((string) $k === $key) {
                return $stringify($v);
            }
            if (! is_array($v)) {
                continue;
            }
            if (isset($v['key']) && (string) $v['key'] === $key) {
                return $stringify($v['value'] ?? $v);
            }
            if (isset($v['fieldKey']) && (string) $v['fieldKey'] === $key) {
                return $stringify($v['value'] ?? $v);
            }
            if (isset($v['label']) && (string) $v['label'] === $key) {
                return $stringify($v['value'] ?? $v);
            }
        }

        return '';
    }

    /** 算人 / 条件：表单选人对象优先 iam id，避免 user_id 与他人 iam 撞号后发错人 */
    public function stringify(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_scalar($value)) {
            return trim((string) $value);
        }
        if (! is_array($value)) {
            return '';
        }
        if ($this->looksLikeMemberObject($value)) {
            $picked = $this->pickMemberIdentityId($value);

            return $picked;
        }
        $parts = [];
        foreach ($value as $item) {
            $s = $this->stringify($item);
            if ($s !== '') {
                $parts[] = $s;
            }
        }

        return implode(',', $parts);
    }

    /**
     * 正文占位替换：成员字段优先姓名，避免「仓库负责人：216」。
     */
    public function stringifyForDisplay(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_scalar($value)) {
            return trim((string) $value);
        }
        if (! is_array($value)) {
            return '';
        }
        if ($this->looksLikeMemberObject($value)) {
            foreach (['display_name', 'displayName', 'name', 'real_name', 'realName', 'nickname', 'label', 'account', 'username'] as $key) {
                if (! array_key_exists($key, $value)) {
                    continue;
                }
                $label = trim((string) $value[$key]);
                // 纯数字当展示名无意义，继续找
                if ($label !== '' && preg_match('/^\d+$/', $label) !== 1) {
                    return $label;
                }
            }
            // 对象里只有 id 时仍回落 id，总比空白好
            return $this->stringify($value);
        }
        $parts = [];
        foreach ($value as $item) {
            $s = $this->stringifyForDisplay($item);
            if ($s !== '') {
                $parts[] = $s;
            }
        }

        return implode('、', $parts);
    }

    /** 日期范围是起止两端，不应沿用普通数组的顿号分隔。 */
    private function stringifyDateRangeForDisplay(mixed $value): string
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return $this->stringifyForDisplay($value);
        }

        $parts = [];
        foreach ($value as $item) {
            $part = $this->stringifyForDisplay($item);
            if ($part !== '') {
                $parts[] = $part;
            }
        }

        return implode(' - ', $parts);
    }

    /** 部门控件保存 {id, name}，不能按成员对象的 ID/姓名规则展示。 */
    private function stringifyDepartmentForDisplay(mixed $value): string
    {
        if (! is_array($value)) {
            return $this->stringifyForDisplay($value);
        }
        if (! array_is_list($value)) {
            $name = trim((string) ($value['name'] ?? $value['label'] ?? ''));

            return $name !== '' ? $name : trim((string) ($value['id'] ?? ''));
        }
        $parts = [];
        foreach ($value as $item) {
            $part = $this->stringifyDepartmentForDisplay($item);
            if ($part !== '') {
                $parts[] = $part;
            }
        }

        return implode('、', $parts);
    }

    /**
     * 正文中的纯数字只有选人字段才可能是成员 ID，不能按占位符前缀猜测。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @return list<string>
     */
    public function memberFieldKeysForDisplay(array $fieldSchema): array
    {
        $keys = [];
        foreach ($fieldSchema as $field) {
            if (! is_array($field) || ! in_array((string) ($field['type'] ?? ''), ['member_picker', 'member_multi'], true)) {
                continue;
            }
            foreach (['id', 'code', 'name', 'label'] as $alias) {
                $key = trim((string) ($field[$alias] ?? ''));
                if ($key !== '') {
                    $keys[$key] = true;
                }
            }
        }

        return array_keys($keys);
    }

    /**
     * 正文替换前：成员对象 / 选人字段上的纯 id 补成姓名。
     *
     * @param  array<string, mixed>  $fields
     * @param  array<string, string>  $nameById
     * @param  list<string>  $memberFieldKeys
     * @return array<string, mixed>
     */
    public function enrichMemberFieldsForDisplay(array $fields, array $nameById, array $memberFieldKeys = []): array
    {
        if ($nameById === []) {
            return $fields;
        }
        $memberKeySet = [];
        foreach ($memberFieldKeys as $key) {
            $k = trim((string) $key);
            if ($k !== '') {
                $memberKeySet[$k] = true;
            }
        }
        $out = [];
        foreach ($fields as $key => $value) {
            $asMemberField = isset($memberKeySet[(string) $key]);
            $out[$key] = $this->enrichValueForDisplay($value, $nameById, $asMemberField);
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $nameById
     */
    private function enrichValueForDisplay(mixed $value, array $nameById, bool $forceMemberField): mixed
    {
        if (is_array($value)) {
            if ($forceMemberField && $this->looksLikeMemberObject($value)) {
                $enriched = $value;
                // 选人组件已带姓名时优先保留，避免 iam/user_id 撞号后 nameById 盖成别人
                foreach (['display_name', 'displayName', 'name', 'real_name', 'realName', 'nickname', 'label'] as $nameKey) {
                    if (! array_key_exists($nameKey, $value)) {
                        continue;
                    }
                    $label = trim((string) $value[$nameKey]);
                    if ($label !== '' && preg_match('/^\d+$/', $label) !== 1) {
                        return $enriched;
                    }
                }
                // 表单运行时以 iam id 为主：先 id/iam，再 user_id，降低撞号误替换
                foreach (['id', 'iam_user_id', 'adminid', 'admin_id', 'user_id', 'userid'] as $idKey) {
                    if (! isset($value[$idKey])) {
                        continue;
                    }
                    $id = trim((string) $value[$idKey]);
                    if ($id !== '' && isset($nameById[$id])) {
                        $enriched['display_name'] = $nameById[$id];
                        $enriched['name'] = $nameById[$id];

                        return $enriched;
                    }
                }

                return $enriched;
            }
            if (array_is_list($value)) {
                return array_map(
                    fn ($item) => $this->enrichValueForDisplay($item, $nameById, $forceMemberField),
                    $value
                );
            }

            return $value;
        }
        if ($forceMemberField && is_scalar($value)) {
            $id = trim((string) $value);
            if ($id !== '' && isset($nameById[$id])) {
                return $nameById[$id];
            }
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array{system?: string, form?: string}  $names
     * @param  array<int, array<string, mixed>>  $fieldSchema
     */
    public function replaceContent(string $template, array $fields, array $names = [], array $fieldSchema = []): string
    {
        $out = $template;
        $fieldDisplayModes = [];
        foreach ($fieldSchema as $field) {
            if (! is_array($field)) {
                continue;
            }
            $type = (string) ($field['type'] ?? '');
            $mode = match (true) {
                in_array($type, ['date_range', 'dateRange'], true) => 'date_range_display',
                in_array($type, ['department_picker', 'department_multi'], true) => 'department_display',
                default => '',
            };
            if ($mode === '') {
                continue;
            }
            foreach (['id', 'code', 'name', 'label'] as $name) {
                $key = trim((string) ($field[$name] ?? ''));
                if ($key !== '') {
                    $fieldDisplayModes[$key] = $mode;
                }
            }
        }
        $system = trim((string) ($names['system'] ?? ''));
        $form = trim((string) ($names['form'] ?? ''));
        // 有名写入；无名也清掉占位，避免落成「【{{系统名称}}】」或「【 】」
        $out = str_replace(['{{系统名称}}', '{{表单名称}}'], [$system, $form], $out);
        if (preg_match_all('/\{\{\s*([^}]+?)\s*\}\}/u', $out, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $item) {
                $full = (string) ($item[0] ?? '');
                $key = trim((string) ($item[1] ?? ''));
                if ($full === '' || $key === '' || $key === '系统名称' || $key === '表单名称') {
                    continue;
                }
                // 正文用展示名；算人仍走 fieldRaw→stringify(id)
                $mode = $fieldDisplayModes[$key] ?? 'display';
                $out = str_replace($full, $this->fieldRawWithMode($fields, $key, $mode), $out);
            }
        }
        // 清空占位后留下的空括号 / 「出库时间：，」这类无值标签
        $out = preg_replace('/[【\[]\s*[】\]]/u', '', $out) ?? $out;
        $out = preg_replace('/「\s*」/u', '', $out) ?? $out;
        $out = preg_replace('/[^\s，,。；;【】「」\[\]:：]{1,20}[:：]\s*(?=[，,。；;]|$)/u', '', $out) ?? $out;
        $out = preg_replace('/[，,]{2,}/u', '，', $out) ?? $out;
        $out = preg_replace('/\s{2,}/u', ' ', trim($out)) ?? trim($out);
        $out = preg_replace('/^[，,\s]+|[，,\s]+$/u', '', $out) ?? $out;

        return $out;
    }

    /**
     * 把实例元数据注入筛选可比对字段（提交人 / 提交时间 / 更新时间）。
     * 前端固定字段 key 为 __fixed:*，同时兼容 code 别名。
     *
     * @param  array<string, mixed>  $fields
     * @param  array{created_by?: mixed, created_at?: mixed, updated_at?: mixed}  $instanceMeta
     * @return array<string, mixed>
     */
    public function withFixedFilterFieldValues(array $fields, array $instanceMeta): array
    {
        if (array_key_exists('created_by', $instanceMeta) && $instanceMeta['created_by'] !== null && $instanceMeta['created_by'] !== '') {
            $fields['__fixed:created_by'] = $instanceMeta['created_by'];
            if (! array_key_exists('created_by', $fields)) {
                $fields['created_by'] = $instanceMeta['created_by'];
            }
        }
        foreach (['created_at', 'updated_at'] as $code) {
            if (! array_key_exists($code, $instanceMeta)) {
                continue;
            }
            $raw = $instanceMeta[$code];
            if ($raw === null || $raw === '') {
                continue;
            }
            $normalized = $this->stringifyDate($raw);
            if ($normalized === '') {
                $normalized = trim((string) $raw);
            }
            if ($normalized === '') {
                continue;
            }
            $fields['__fixed:'.$code] = $normalized;
            if (! array_key_exists($code, $fields)) {
                $fields[$code] = $normalized;
            }
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $meta
     */
    public function conditionsMatched(array $task, array $fields, array $meta = []): bool
    {
        $conditions = $this->resolveConditions($task, $meta);
        if ($conditions === []) {
            return true;
        }
        foreach ($conditions as $cond) {
            if (! is_array($cond)) {
                continue;
            }
            if (! $this->matchCondition($cond, $fields)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $cond
     * @param  array<string, mixed>  $fields
     */
    public function matchCondition(array $cond, array $fields): bool
    {
        $key = '';
        foreach (['fieldKey', 'field_key', 'fieldCode', 'field'] as $k) {
            if (isset($cond[$k]) && $cond[$k] !== '') {
                $key = (string) $cond[$k];
                break;
            }
        }
        $actual = $this->fieldRaw($fields, $key);
        $op = strtolower(trim((string) ($cond['operator'] ?? 'eq')));
        if ($op === '等于任意' || $op === 'eq_any') {
            $op = 'eq_any';
        } elseif ($op === '等于') {
            $op = 'eq';
        }
        $value = $cond['value'] ?? '';
        $valueEnd = $cond['valueEnd'] ?? ($cond['value_end'] ?? '');
        $memberIds = $this->idsFromMixed($cond['memberIds'] ?? ($cond['memberRefs'] ?? []));
        $departmentIds = $this->idsFromMixed($cond['departmentIds'] ?? ($cond['departmentRefs'] ?? []));

        if ($op === 'empty') {
            return $actual === '';
        }
        if ($op === 'not_empty') {
            return $actual !== '';
        }
        // 固定提交人的 memberIds 已由服务层从 IAM ID 转成平台 user_id；只做精确比较，避免撞号或子串误命中。
        if (in_array($key, ['__fixed:created_by', 'created_by'], true)
            && in_array($op, ['eq', 'ne', 'in', 'not_in', 'eq_any'], true)) {
            $selected = array_merge($memberIds, $this->idsFromMixed($value));
            if ($selected === []) {
                return false;
            }
            $matched = in_array($actual, $selected, true);

            return in_array($op, ['ne', 'not_in'], true) ? ! $matched : $matched;
        }
        if (in_array($op, ['eq', 'ne', 'contains', 'not_contains', 'gt', 'gte', 'lt', 'lte'], true)
            && (string) $value === '' && $memberIds === [] && $departmentIds === []) {
            return true;
        }
        if ($op === 'between' && ((string) $value === '' || (string) $valueEnd === '')) {
            return true;
        }
        $actualIds = $this->idsFromMixed($actual);
        if ($op === 'eq_any' || ($op === 'eq' && ($memberIds !== [] || $departmentIds !== []))) {
            $need = array_merge($memberIds, $departmentIds, $this->idsFromMixed($value));
            if ($need === []) {
                return true;
            }
            foreach ($need as $n) {
                if (in_array((string) $n, $actualIds, true) || $this->contains($actual, $n)) {
                    return true;
                }
            }

            return false;
        }
        if ($op === 'eq') {
            $temporal = $this->matchTemporalCompare($actual, (string) $value, 'eq');
            if ($temporal !== null) {
                return $temporal;
            }

            return (string) $actual === (string) $value;
        }
        if ($op === 'ne') {
            $temporal = $this->matchTemporalCompare($actual, (string) $value, 'ne');
            if ($temporal !== null) {
                return $temporal;
            }

            return (string) $actual !== (string) $value;
        }
        if ($op === 'contains') {
            return $this->contains($actual, $value);
        }
        if ($op === 'not_contains') {
            return ! $this->contains($actual, $value);
        }
        if (in_array($op, ['gt', 'gte', 'lt', 'lte'], true)) {
            $temporal = $this->matchTemporalCompare($actual, (string) $value, $op);
            if ($temporal !== null) {
                return $temporal;
            }
            if (! is_numeric($actual) || ! is_numeric($value)) {
                return false;
            }
            $aNum = (float) $actual;
            $vNum = (float) $value;
            if ($op === 'gt') {
                return $aNum > $vNum;
            }
            if ($op === 'gte') {
                return $aNum >= $vNum;
            }
            if ($op === 'lt') {
                return $aNum < $vNum;
            }

            return $aNum <= $vNum;
        }
        if ($op === 'between') {
            $temporal = $this->matchTemporalBetween($actual, (string) $value, (string) $valueEnd);
            if ($temporal !== null) {
                return $temporal;
            }
            if (! is_numeric($actual) || ! is_numeric($value) || ! is_numeric($valueEnd)) {
                return false;
            }

            return (float) $actual >= (float) $value && (float) $actual <= (float) $valueEnd;
        }

        return true;
    }

    /**
     * 按条件值精度比对日期：年-月按月、年月日按天、带时分按完整时间。
     * 返回 null 表示双方不是可解析日期，交回调用方走原逻辑。
     */
    public function matchTemporalCompare(string $actual, string $expected, string $op): ?bool
    {
        $actualTs = $this->parseDateTimestamp($actual);
        $expectedTs = $this->parseDateTimestamp($expected);
        if ($actualTs === null || $expectedTs === null) {
            return null;
        }
        $precision = $this->inferDatePrecision($expected);
        $actualToken = $this->dateCompareToken($actualTs, $precision);
        $expectedToken = $this->dateCompareToken($expectedTs, $precision);
        if ($op === 'eq') {
            return $actualToken === $expectedToken;
        }
        if ($op === 'ne') {
            return $actualToken !== $expectedToken;
        }
        if ($op === 'gt') {
            return $actualToken > $expectedToken;
        }
        if ($op === 'gte') {
            return $actualToken >= $expectedToken;
        }
        if ($op === 'lt') {
            return $actualToken < $expectedToken;
        }
        if ($op === 'lte') {
            return $actualToken <= $expectedToken;
        }

        return null;
    }

    public function matchTemporalBetween(string $actual, string $start, string $end): ?bool
    {
        $actualTs = $this->parseDateTimestamp($actual);
        $startTs = $this->parseDateTimestamp($start);
        $endTs = $this->parseDateTimestamp($end);
        if ($actualTs === null || $startTs === null || $endTs === null) {
            return null;
        }
        $startBound = $this->dateRangeBoundTimestamp($start, $startTs, false);
        $endBound = $this->dateRangeBoundTimestamp($end, $endTs, true);

        return $actualTs >= $startBound && $actualTs <= $endBound;
    }

    /** @return 'month'|'day'|'datetime' */
    public function inferDatePrecision(string $raw): string
    {
        $raw = trim($raw);
        if (preg_match('/^\d{4}-\d{2}$/', $raw) === 1) {
            return 'month';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            return 'day';
        }

        return 'datetime';
    }

    private function dateCompareToken(int $ts, string $precision): string
    {
        if ($precision === 'month') {
            return date('Y-m', $ts);
        }
        if ($precision === 'day') {
            return date('Y-m-d', $ts);
        }

        return date('Y-m-d H:i:s', $ts);
    }

    private function dateRangeBoundTimestamp(string $raw, int $fallbackTs, bool $endOfUnit): int
    {
        $precision = $this->inferDatePrecision($raw);
        if ($precision === 'month') {
            $base = date('Y-m-01 00:00:00', $fallbackTs);

            return $endOfUnit
                ? (int) strtotime(date('Y-m-t 23:59:59', $fallbackTs))
                : (int) strtotime($base);
        }
        if ($precision === 'day') {
            $day = date('Y-m-d', $fallbackTs);

            return $endOfUnit
                ? (int) strtotime($day.' 23:59:59')
                : (int) strtotime($day.' 00:00:00');
        }

        return $fallbackTs;
    }

    /**
     * 表单日期字段原值（未套提醒时机）。用于判断日期是否改过。
     *
     * 实例 root_values 按字段 code 存，任务 datefield / meta.businessTimeFieldKey 存的是字段 id，
     * 必须用 fieldSchema 把 id / code / label 对齐后再取值。
     *
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $meta
     * @param  array<int, array<string, mixed>>  $fieldSchema
     */
    public function dateValue(array $task, array $fields, array $meta = [], array $fieldSchema = []): string
    {
        $fields = $this->withFieldAliases($fields, $fieldSchema);
        $datefield = $this->resolveDateFieldKey($task, $meta);
        if ($datefield === '') {
            return '';
        }
        $value = array_key_exists($datefield, $fields) ? $fields[$datefield] : $this->fieldRaw($fields, $datefield);

        // 按小时、分钟提前或推后的，几点发是规则里定好的，照旧从当天 0 点算（例如「之后 9 小时」就是早上 9 点）
        [$mode, $num, $unit] = $this->resolveRemindOffset($task, $meta);
        $clock = $mode !== 'current' && $num > 0 && ! in_array($unit, ['day', '天'], true);

        return $this->atRemindTime($this->stringifyDate($value), $value, $this->dateFormat($datefield, $fieldSchema), $clock);
    }

    /**
     * jdy2：字段只有日期、没有时分时，提醒从当天早上 9 点算，不从半夜 0 点算；带时分的字段原样。
     * 「年月日」字段的老数据里可能是公式算的「2027-01-18 08:00:00」，和手工选的「2027-01-18」一样算。
     *
     * @param  string  $date  stringifyDate 的结果
     * @param  string|null  $format  字段的日期格式；null = 不是日期字段或找不到这个字段
     * @param  bool  $clock  规则按小时、分钟提前或推后：从 0 点算
     */
    private function atRemindTime(string $date, mixed $value, ?string $format, bool $clock): string
    {
        if ($format === null || in_array($format, ['YYYY-MM-DD HH:mm', 'YYYY-MM-DD HH:mm:ss'], true)
            || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $date) !== 1) {
            return $date;
        }
        // 格式没写的（很老的表单）：值里自己带了时分就照它；08:00:00 是公式算日期时带出来的，不算
        if ($format === '' && preg_match('/\d:\d{2}/', is_array($value) ? $date : (string) $value) === 1 && ! str_ends_with($date, ' 00:00:00') && ! str_ends_with($date, ' 08:00:00')) {
            return $date;
        }
        if ($clock) {
            return substr($date, 0, 10).' 00:00:00';
        }
        $at = trim((string) (function_exists('app') && app()->bound('config') ? config('jdy2_audit.date_remind_at', '') : ''));
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $at) !== 1) {
            $at = self::DAY_REMIND_AT;
        }

        return substr($date, 0, 10).' '.$at.':00';
    }

    /** jdy2：日期字段的格式，没写是空串；不是日期字段、表单里找不到，返回 null */
    private function dateFormat(string $key, array $fieldSchema): ?string
    {
        foreach (['id', 'code', 'name', 'label'] as $by) {
            foreach ($fieldSchema as $field) {
                if (is_array($field) && trim((string) ($field[$by] ?? '')) === $key) {
                    $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];

                    return ($field['type'] ?? '') === 'date_time' ? trim((string) ($settings['format'] ?? '')) : null;
                }
            }
        }

        return null;
    }

    /**
     * 把字段 id / code / name / label 互相同步到 fields，避免按 id 取不到按 code 存的值。
     *
     * @param  array<string, mixed>  $fields
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @return array<string, mixed>
     */
    public function withFieldAliases(array $fields, array $fieldSchema): array
    {
        if ($fieldSchema === []) {
            return $fields;
        }

        $out = $fields;
        foreach ($fieldSchema as $field) {
            if (! is_array($field)) {
                continue;
            }
            $id = trim((string) ($field['id'] ?? ''));
            $code = trim((string) ($field['code'] ?? ''));
            if ($code === '') {
                $code = trim((string) ($field['name'] ?? ''));
            }
            $label = trim((string) ($field['label'] ?? ''));
            $keys = [];
            foreach ([$id, $code, $label] as $key) {
                if ($key !== '' && ! in_array($key, $keys, true)) {
                    $keys[] = $key;
                }
            }
            if ($keys === []) {
                continue;
            }
            $found = false;
            $value = null;
            foreach ($keys as $key) {
                if (array_key_exists($key, $fields)) {
                    $value = $fields[$key];
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                continue;
            }
            foreach ($keys as $key) {
                if (! array_key_exists($key, $out)) {
                    $out[$key] = $value;
                }
            }
        }

        return $out;
    }

    /**
     * 按提醒时机算出 acceptfieldeditor 的 datevalue：当前=字段时间，之前/之后=字段时间 ± N。
     *
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $meta
     * @param  array<int, array<string, mixed>>  $fieldSchema
     */
    public function computeFireDateValue(array $task, array $fields, array $meta = [], array $fieldSchema = []): string
    {
        $raw = $this->dateValue($task, $fields, $meta, $fieldSchema);
        $base = $this->parseDateTimestamp($raw);
        if ($base === null) {
            return '';
        }
        [$mode, $num, $unit] = $this->resolveRemindOffset($task, $meta);
        if ($mode === 'before') {
            $base -= $this->offsetSeconds($num, $unit);
        } elseif ($mode === 'after') {
            $base += $this->offsetSeconds($num, $unit);
        }

        return date('Y-m-d H:i:s', $base);
    }

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $oldFields
     * @param  array<string, mixed>  $newFields
     * @param  array<string, mixed>  $meta
     * @param  array<int, array<string, mixed>>  $fieldSchema
     */
    public function dateChanged(array $task, array $oldFields, array $newFields, array $meta = [], array $fieldSchema = []): bool
    {
        return $this->dateValue($task, $oldFields, $meta, $fieldSchema)
            !== $this->dateValue($task, $newFields, $meta, $fieldSchema);
    }

    /**
     * @return array<string, mixed>
     */
    public function parseSendtypeMeta(string $sendtype): array
    {
        $idx = strpos($sendtype, '::__meta=');
        if ($idx === false) {
            return [];
        }
        $encoded = substr($sendtype, $idx + strlen('::__meta='));
        $json = urldecode($encoded);
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * 从 sendtype 前缀解析「系统 / 表单」。
     * 第二个参数已废弃（曾误把 form_key 当表单名）；请改用 resolveScenarioNames。
     *
     * @return array{system: string, form: string}
     */
    public function scenarioNames(string $sendtype, string $formKey = ''): array
    {
        // $formKey 保留仅为签名兼容，切勿再当展示名
        if ($formKey !== '') {
            // no-op: 故意忽略
        }

        return $this->parseScenarioLabelPrefix($sendtype);
    }

    /**
     * 合并 sendtype 前缀、meta 快照、库表查询结果，得到可写入正文的系统名/表单名。
     * 优先级：可用的 sendtype 文案 > meta.systemName/formName > DB 查询。
     *
     * @param  array<string, mixed>  $meta
     * @param  array{system?: string, form?: string}  $fromDb
     * @return array{system: string, form: string}
     */
    public function resolveScenarioNames(string $sendtype, array $meta = [], array $fromDb = []): array
    {
        $fromLabel = $this->parseScenarioLabelPrefix($sendtype);
        $system = $this->usableScenarioName($fromLabel['system']);
        $form = $this->usableScenarioName($fromLabel['form']);

        if ($system === '') {
            $system = $this->usableScenarioName((string) ($meta['systemName'] ?? ($meta['system_name'] ?? '')));
        }
        if ($form === '') {
            $form = $this->usableScenarioName((string) ($meta['formName'] ?? ($meta['form_name'] ?? '')));
        }
        if ($system === '') {
            $system = $this->usableScenarioName((string) ($fromDb['system'] ?? ''));
        }
        if ($form === '') {
            $form = $this->usableScenarioName((string) ($fromDb['form'] ?? ''));
        }

        return ['system' => $system, 'form' => $form];
    }

    /**
     * @return array{system: string, form: string}
     */
    public function parseScenarioLabelPrefix(string $sendtype): array
    {
        $label = trim($sendtype);
        $idx = strpos($label, '::');
        if ($idx !== false) {
            $label = trim(substr($label, 0, $idx));
        }
        $system = '';
        $form = '';
        if ($label !== '') {
            $parts = preg_split('/\s*\/\s*/u', $label, 2) ?: [];
            $system = trim((string) ($parts[0] ?? ''));
            $form = trim((string) ($parts[1] ?? ''));
        }

        return ['system' => $system, 'form' => $form];
    }

    /**
     * 过滤 contentType 占位、纯数字 ID 等不能当展示名的值。
     */
    public function usableScenarioName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '';
        }
        if (in_array(strtolower($name), ['text', 'custom', 'auto', 'form', 'data'], true)) {
            return '';
        }
        // form_key / column_id 常被误塞进来
        if (preg_match('/^\d+$/', $name) === 1) {
            return '';
        }

        return $name;
    }

    /**
     * @param  array<string, mixed>  $task
     */
    public function isEnabled(array $task): bool
    {
        $status = trim((string) ($task['status'] ?? ''));

        return $status === '启用' || $status === '1' || $status === 'true';
    }

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $meta
     */
    public function matchesScope(array $task, int $systemId, int $columnId, array $meta = []): bool
    {
        $taskSystem = $this->firstPositiveInt([
            $task['systemid'] ?? null, $task['systemId'] ?? null, $task['system_id'] ?? null, $meta['systemId'] ?? null,
        ]);
        $taskColumn = $this->firstPositiveInt([
            $task['projectid'] ?? null, $task['projectId'] ?? null, $task['project_id'] ?? null, $meta['columnId'] ?? null,
        ]);
        if ($taskSystem <= 0 || $systemId <= 0 || $taskSystem !== $systemId) {
            return false;
        }
        if ($taskColumn > 0 && $taskColumn !== $columnId) {
            return false;
        }

        return true;
    }

    /**
     * 仅供企业端表单推送发送前校验；缺少明确栏目时不能把同系统的所有表单当作目标。
     * @param array<string, mixed> $task
     * @param array<string, mixed> $meta
     */
    public function hasExplicitColumnScope(array $task, int $columnId, array $meta = []): bool
    {
        $configured = $this->firstPositiveInt([
            $task['projectid'] ?? null, $task['projectId'] ?? null, $task['project_id'] ?? null, $meta['columnId'] ?? null,
        ]);

        return $configured > 0 && $configured === $columnId;
    }

    /**
     * 只从当前表单 schema 判断引用是否仍存在，不能从历史实例值推断字段有效。
     * @param array<string, mixed> $task
     * @param array<string, mixed> $meta
     * @param array<int, array<string, mixed>> $fieldSchema
     * @param list<string> $memberFieldKeys
     * @return list<string>
     */
    public function missingPushFieldReferences(array $task, array $meta, array $fieldSchema, array $memberFieldKeys = []): array
    {
        $references = [];
        if (preg_match_all('/\{\{\s*([^}]+?)\s*\}\}/u', (string) ($task['content'] ?? ''), $matches) > 0) {
            $references = $matches[1];
        }
        foreach (is_array($meta['businessFieldKeys'] ?? null) ? $meta['businessFieldKeys'] : [] as $key) {
            $references[] = $key;
        }
        if ($this->isFormDateTask($task)) {
            $references[] = $this->resolveDateFieldKey($task, $meta);
        }
        foreach ($this->resolveConditions($task, $meta) as $condition) {
            if (! is_array($condition)) continue;
            foreach (['fieldKey', 'field_key', 'fieldCode', 'field'] as $name) {
                if (isset($condition[$name]) && $condition[$name] !== '') {
                    $references[] = $condition[$name];
                    break;
                }
            }
        }
        $references = array_merge($references, $memberFieldKeys);

        $available = [];
        foreach ($fieldSchema as $field) {
            if (! is_array($field)) continue;
            foreach (['id', 'code', 'name', 'label'] as $name) {
                $key = trim((string) ($field[$name] ?? ''));
                if ($key !== '') $available[$key] = true;
            }
        }
        $missing = [];
        foreach ($references as $reference) {
            if (! is_scalar($reference)) continue;
            $key = trim((string) $reference);
            if ($key === '' || in_array($key, [
                '系统名称', '表单名称',
                '__fixed:created_by', '__fixed:created_at', '__fixed:updated_at',
                'created_by', 'created_at', 'updated_at',
            ], true)) continue;
            if (! isset($available[$key])) $missing[$key] = true;
        }

        return array_keys($missing);
    }

    /**
     * @param  array<string, mixed>  $task
     */
    public function isFormDateTask(array $task): bool
    {
        $types = strtolower(trim((string) ($task['types'] ?? '')));

        return $types === 'form' || $types === '表单日期提醒';
    }

    /**
     * @param  array<string, mixed>  $task
     */
    public function isOnSubmitTask(array $task): bool
    {
        $types = strtolower(trim((string) ($task['types'] ?? '')));

        return $types === 'data' || $types === '新数据提交';
    }

    /**
     * B 用 conditiontype；C 的条件常在 sendtype meta；现网也可能只在 filter_rules。
     *
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $meta
     */
    public function requiresCondition(array $task, array $meta = []): bool
    {
        $conditionType = trim((string) ($task['conditiontype'] ?? ''));
        if (in_array($conditionType, ['condition', '满足条件的数据'], true)) {
            return true;
        }
        $mode = trim((string) ($meta['remindConditionMode'] ?? ''));
        if ($mode === 'match') {
            return true;
        }

        // conditiontype=anyone 但库里已有条件时仍生效（避免写入字段被远端改坏后整段失效）
        return $this->peekStoredConditions($task, $meta) !== [];
    }

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $meta
     * @return list<array<string, mixed>>
     */
    public function resolveConditions(array $task, array $meta = []): array
    {
        if (! $this->requiresCondition($task, $meta)) {
            return [];
        }

        return $this->peekStoredConditions($task, $meta);
    }

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $meta
     * @return list<array<string, mixed>>
     */
    private function peekStoredConditions(array $task, array $meta = []): array
    {
        $raw = $task['condition'] ?? '';
        $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (is_array($decoded)) {
            if (isset($decoded['conditions']) && is_array($decoded['conditions']) && $decoded['conditions'] !== []) {
                return array_values($decoded['conditions']);
            }
            if (isset($decoded[0]) && is_array($decoded[0])) {
                return array_values($decoded);
            }
        }
        $fromMeta = $meta['filterConditions'] ?? null;
        if (is_array($fromMeta) && $fromMeta !== []) {
            return array_values($fromMeta);
        }

        foreach (['filter_rules', 'filterRules'] as $key) {
            $rulesRaw = $task[$key] ?? null;
            $rules = is_array($rulesRaw) ? $rulesRaw : json_decode((string) ($rulesRaw ?? ''), true);
            if (! is_array($rules)) {
                continue;
            }
            if (isset($rules['conditions']) && is_array($rules['conditions']) && $rules['conditions'] !== []) {
                return array_values($rules['conditions']);
            }
            if (isset($rules['filterConditions']) && is_array($rules['filterConditions']) && $rules['filterConditions'] !== []) {
                return array_values($rules['filterConditions']);
            }
        }

        return [];
    }

    /**
     * @return list<string>
     */
    public function idsFromMixed(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_array($value)) {
            // 成员对象：只取身份字段。禁止把 name/account 等展示字段当成 adminid
            // （否则同一人会拆出 user_id=216 与 account=sy，C 路径双推）
            if ($this->looksLikeMemberObject($value)) {
                $picked = $this->pickMemberIdentityId($value);

                return $picked !== '' ? [$picked] : [];
            }
            $ids = [];
            foreach ($value as $item) {
                $ids = array_merge($ids, $this->idsFromMixed($item));
            }

            return $this->uniqueIds($ids);
        }

        return $this->splitIds((string) $value);
    }

    /**
     * 选人对象取推送身份：优先数字 iam(id)，再数字 user_id。
     * id='sy' 这类账号字符串不算身份，避免盖住真正的 user_id，也避免撞号错发。
     *
     * @param  array<string, mixed>  $value
     */
    private function pickMemberIdentityId(array $value): string
    {
        foreach (['id', 'iam_user_id', 'adminid', 'admin_id'] as $key) {
            if (! isset($value[$key]) || $value[$key] === '' || $value[$key] === null) {
                continue;
            }
            $raw = trim((string) $value[$key]);
            if ($raw !== '' && preg_match('/^\d+$/', $raw) === 1) {
                return $raw;
            }
        }
        foreach (['user_id', 'userid'] as $key) {
            if (! isset($value[$key]) || $value[$key] === '' || $value[$key] === null) {
                continue;
            }
            $raw = trim((string) $value[$key]);
            if ($raw !== '' && preg_match('/^\d+$/', $raw) === 1) {
                return $raw;
            }
        }

        return '';
    }

    /**
     * @param  array<mixed>  $value
     */
    private function looksLikeMemberObject(array $value): bool
    {
        if ($value === [] || array_is_list($value)) {
            return false;
        }

        foreach (['user_id', 'userid', 'iam_user_id', 'adminid', 'admin_id', 'id', 'name', 'account', 'username'] as $key) {
            if (array_key_exists($key, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function splitIds(string $raw): array
    {
        $list = [];
        foreach (explode(',', $raw) as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $list[] = $id;
            }
        }

        return $this->uniqueIds($list);
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function uniqueIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $id = trim((string) $id);
            if ($id === '' || isset($out[$id])) {
                continue;
            }
            $out[$id] = $id;
        }

        return array_values($out);
    }

    public function contains(mixed $haystack, mixed $needle): bool
    {
        $haystack = (string) $haystack;
        $needle = (string) $needle;
        if ($needle === '') {
            return true;
        }

        return mb_strpos($haystack, $needle) !== false;
    }

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $meta
     */
    public function resolveDateFieldKey(array $task, array $meta = []): string
    {
        foreach (['datefield', 'dateField', 'date_field'] as $key) {
            $value = trim((string) ($task[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return trim((string) ($meta['businessTimeFieldKey'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $meta
     * @return array{0: string, 1: int, 2: string} [current|before|after, num, unit]
     */
    public function resolveRemindOffset(array $task, array $meta = []): array
    {
        $mode = $this->normalizeOffsetMode(
            (string) ($task['compare'] ?? ''),
            (string) ($meta['businessTimeOffsetMode'] ?? '')
        );
        $num = 0;
        if (isset($task['comparenum']) && is_numeric($task['comparenum'])) {
            $num = (int) $task['comparenum'];
        } elseif (isset($meta['businessTimeOffsetValue']) && is_numeric($meta['businessTimeOffsetValue'])) {
            $num = (int) $meta['businessTimeOffsetValue'];
        }
        $unit = strtolower(trim((string) ($task['comparerate'] ?? ($meta['businessTimeOffsetUnit'] ?? 'minute'))));
        if ($unit === '') {
            $unit = 'minute';
        }

        return [$mode, max(0, $num), $unit];
    }

    private function normalizeOffsetMode(string $compare, string $metaMode): string
    {
        $raw = strtolower(trim($compare));
        if (in_array($raw, ['before', '之前'], true)) {
            return 'before';
        }
        if (in_array($raw, ['after', '之后'], true)) {
            return 'after';
        }
        if (in_array($raw, ['current', 'local', '当前'], true)) {
            return 'current';
        }
        $meta = strtolower(trim($metaMode));
        if (in_array($meta, ['before', 'after', 'current'], true)) {
            return $meta;
        }

        return 'current';
    }

    private function offsetSeconds(int $num, string $unit): int
    {
        if (in_array($unit, ['minute', 'min', '分钟'], true)) {
            return $num * 60;
        }
        if (in_array($unit, ['hour', '小时'], true)) {
            return $num * 3600;
        }
        if (in_array($unit, ['day', '天'], true)) {
            return $num * 86400;
        }

        return $num * 60;
    }

    public function stringifyDate(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (is_bool($value)) {
            return '';
        }
        if (is_numeric($value)) {
            $n = (float) $value;
            if ($n > 100000000000) {
                return date('Y-m-d H:i:s', (int) floor($n / 1000));
            }
            if ($n > 1000000000) {
                return date('Y-m-d H:i:s', (int) $n);
            }
        }
        if (is_scalar($value)) {
            return $this->normalizeDateValueString(trim((string) $value));
        }
        if (! is_array($value)) {
            return '';
        }
        foreach (['datetime', 'date', 'value', 'start', 'text'] as $key) {
            if (isset($value[$key]) && $value[$key] !== '' && $value[$key] !== null) {
                $found = $this->stringifyDate($value[$key]);
                if ($found !== '') {
                    return $found;
                }
            }
        }

        return $this->normalizeDateValueString($this->stringify($value));
    }

    /**
     * 日期控件四种 value-format：YYYY-MM / YYYY-MM-DD / YYYY-MM-DD HH:mm / YYYY-MM-DD HH:mm:ss，
     * 以及默认当前时间写出的同格式字符串，统一成引擎 strtotime 能吃的 Y-m-d H:i:s。
     */
    public function normalizeDateValueString(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (preg_match('/^\d{4}-\d{2}$/', $raw) === 1) {
            return $raw.'-01 00:00:00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            return $raw.' 00:00:00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}$/', $raw) === 1) {
            return str_replace('T', ' ', $raw).':00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/', $raw) === 1) {
            return str_replace('T', ' ', $raw);
        }
        $ts = $this->parseDateTimestamp($raw);
        if ($ts !== null) {
            return date('Y-m-d H:i:s', $ts);
        }

        return $raw;
    }

    public function parseDateTimestamp(string $raw): ?int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (is_numeric($raw)) {
            $n = (float) $raw;
            if ($n > 100000000000) {
                return (int) floor($n / 1000);
            }
            if ($n > 1000000000) {
                return (int) $n;
            }
        }
        if (preg_match('/^\d{4}-\d{2}$/', $raw) === 1) {
            $raw .= '-01 00:00:00';
        }
        $ts = strtotime($raw);

        return $ts === false ? null : $ts;
    }

    /** @param list<mixed> $values */
    private function firstPositiveInt(array $values): int
    {
        foreach ($values as $value) {
            $id = $this->positiveInt($value);
            if ($id > 0) return $id;
        }

        return 0;
    }

    private function positiveInt(mixed $value): int
    {
        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return 0;
    }
}
