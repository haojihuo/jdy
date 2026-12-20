<?php

namespace App\Services\DataFactory\Executors;

use InvalidArgumentException;

/**
 * 数据工厂「筛选」节点（画布类型 row_filter）执行器。
 *
 * 说明：类型名 {@code filter} 在本项目中已用于「清洗」节点，故行级筛选使用 {@code row_filter}，
 * 配置存于 {@see \App\Models\DfFlowNode::$config_json} 的 row_filter_logic / row_filter_conditions，
 * 不写入 df_node_filter_config（该表仅服务清洗节点）。
 */
final class FilterNodeExecutor
{
    private const ALLOWED_OPS = [
        '=', '!=', '>', '>=', '<', '<=', 'LIKE', 'NOT LIKE',
        'IS NULL', 'IS NOT NULL', 'IN', 'NOT IN',
    ];

    /**
     * 把筛选字段 token（field_code 或中文展示名）对到当前预览列键；对不上则原样返回。
     *
     * @param  list<string>  $columns
     * @param  array<string, string>  $labels
     */
    public static function resolveFieldKey(string $token, array $columns, array $labels = []): string
    {
        $t = trim($token);
        if ($t === '') {
            return '';
        }
        $cols = array_map('strval', $columns);
        if (in_array($t, $cols, true)) {
            return $t;
        }
        foreach ($cols as $c) {
            $lab = trim((string) ($labels[$c] ?? ''));
            if ($lab !== '' && $lab === $t) {
                return $c;
            }
        }

        return $t;
    }

    /**
     * 上游列尚未就绪时不误报；token 为列键或对应展示名均视为合法。
     *
     * @param  list<string>  $columns
     * @param  array<string, string>  $labels
     */
    public static function fieldAllowed(string $code, string $display, array $columns, array $labels = []): bool
    {
        if ($columns === []) {
            return true;
        }
        $mappedCode = self::resolveFieldKey($code, $columns, $labels);
        if (in_array($mappedCode, $columns, true)) {
            return true;
        }
        if ($display !== '') {
            $mappedName = self::resolveFieldKey($display, $columns, $labels);
            if (in_array($mappedName, $columns, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 将上游 SQL 包一层子查询并追加 WHERE（列名经反引号引用，字符串经转义）。
     *
     * @param  array<string, mixed>  $nodeConfig  节点 config_json（可含 row_filter_logic / row_filter_conditions）
     */
    public function buildSql(array $nodeConfig, string $upstreamSql): string
    {
        $upstreamSql = trim($upstreamSql);
        if ($upstreamSql === '') {
            throw new InvalidArgumentException('upstreamSql 不能为空');
        }
        $violation = self::firstNumericCompareViolation($nodeConfig);
        if ($violation !== null) {
            throw new InvalidArgumentException($violation);
        }
        $norm = $this->normalizeConfig($nodeConfig);
        if ($norm['conditions'] === []) {
            throw new InvalidArgumentException('筛选条件不能为空');
        }
        $parts = [];
        foreach ($norm['conditions'] as $c) {
            $parts[] = $this->buildOneWhereSql($c);
        }
        $glue = $norm['logic'] === 'OR' ? ' OR ' : ' AND ';
        $where = implode($glue, $parts);

        return 'SELECT * FROM ('.$upstreamSql.') AS '.$this->quoteIdent('t').' WHERE '.$where;
    }

    /**
     * 在内存中对上游预览形状应用筛选（列名与预览行键一致）。
     *
     * @param  array{columns: list<string>, rows: list<array<string, mixed>>, labels?: array<string, string>}  $shape
     * @return array{columns: list<string>, rows: list<array<string, mixed>>, labels?: array<string, string>}
     */
    public function applyToShape(array $shape, array $nodeConfig): array
    {
        $cols = $shape['columns'] ?? [];
        $rows = $shape['rows'] ?? [];
        $labels = is_array($shape['labels'] ?? null) ? $shape['labels'] : [];
        if (! is_array($cols) || ! is_array($rows)) {
            return ['columns' => [], 'rows' => []];
        }
        $violation = self::firstNumericCompareViolation($nodeConfig);
        if ($violation !== null) {
            throw new InvalidArgumentException($violation);
        }
        $norm = $this->normalizeConfig($nodeConfig);
        if ($norm['conditions'] === []) {
            return ['columns' => array_values($cols), 'rows' => array_values($rows), 'labels' => $labels];
        }
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            if ($this->rowMatches($row, $norm, $cols, $labels)) {
                $out[] = $row;
            }
        }

        return ['columns' => array_values($cols), 'rows' => $out, 'labels' => $labels];
    }

    /**
     * @return array{logic: 'AND'|'OR', conditions: list<array{fieldCode: string, fieldName: string, fieldType: string, operator: string, value: mixed}>}
     */
    private function normalizeConfig(array $nodeConfig): array
    {
        $logic = strtoupper(trim((string) ($nodeConfig['row_filter_logic'] ?? $nodeConfig['rowFilterLogic'] ?? 'AND')));
        if ($logic !== 'OR') {
            $logic = 'AND';
        }
        $raw = $nodeConfig['row_filter_conditions'] ?? $nodeConfig['rowFilterConditions'] ?? [];
        $conds = [];
        if (is_array($raw)) {
            foreach ($raw as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $fc = trim((string) ($row['fieldCode'] ?? $row['field_code'] ?? ''));
                $op = trim((string) ($row['operator'] ?? '='));
                if ($fc === '' || ! in_array($op, self::ALLOWED_OPS, true)) {
                    continue;
                }
                $conds[] = [
                    'fieldCode' => $fc,
                    'fieldName' => trim((string) ($row['fieldName'] ?? $row['field_name'] ?? '')),
                    'fieldType' => strtolower(trim((string) ($row['fieldType'] ?? $row['field_type'] ?? ''))),
                    'operator' => $op,
                    'value' => $row['value'] ?? null,
                ];
            }
        }

        return ['logic' => $logic, 'conditions' => $conds];
    }

    /**
     * @param  array{logic: 'AND'|'OR', conditions: list<array{fieldCode: string, fieldName: string, fieldType: string, operator: string, value: mixed}>}  $norm
     * @param  list<string>  $columns
     * @param  array<string, string>  $labels
     */
    private function rowMatches(array $row, array $norm, array $columns, array $labels): bool
    {
        $results = [];
        foreach ($norm['conditions'] as $c) {
            $results[] = $this->matchOne($row, $c, $columns, $labels);
        }
        if ($results === []) {
            return true;
        }

        return $norm['logic'] === 'OR'
            ? in_array(true, $results, true)
            : ! in_array(false, $results, true);
    }

    /**
     * @param  array{fieldCode: string, fieldName: string, fieldType: string, operator: string, value: mixed}  $c
     * @param  list<string>  $columns
     * @param  array<string, string>  $labels
     */
    private function matchOne(array $row, array $c, array $columns, array $labels): bool
    {
        $v = $this->cellValue($row, $c['fieldCode'], $c['fieldName'], $columns, $labels);
        $op = $c['operator'];
        $rhs = $c['value'];
        $calendar = $this->isCalendarFieldType($c['fieldType'] ?? '');

        if ($calendar && ($op === '=' || $op === '!=')) {
            $leftWall = $this->parseWallClock($v);
            $rightWall = $this->parseWallClock($rhs);
            if ($leftWall['state'] === 'invalid' || $rightWall['state'] === 'invalid') {
                if ($op === '=') {
                    return false;
                }
            } else {
                $eq = $this->calendarEqual($v, $rhs);
                if ($eq !== null) {
                    return $op === '=' ? $eq : ! $eq;
                }
            }
        }
        if ($calendar && in_array($op, ['>', '>=', '<', '<='], true)) {
            return $this->compareCalendar($v, $rhs, $op);
        }

        return match ($op) {
            'IS NULL' => $this->cellIsEmpty($v),
            'IS NOT NULL' => ! $this->cellIsEmpty($v),
            '=' => (string) ($v ?? '') === (string) ($rhs ?? ''),
            '!=' => (string) ($v ?? '') !== (string) ($rhs ?? ''),
            '>', '>=', '<', '<=' => $this->cmpNum($v, $rhs, $op),
            'LIKE' => $this->likeContains($v, $rhs),
            'NOT LIKE' => ! $this->likeContains($v, $rhs),
            'IN' => $this->inList($v, $rhs, true),
            'NOT IN' => $this->inList($v, $rhs, false),
            default => true,
        };
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, string>  $labels
     */
    private function cellValue(array $row, string $fieldCode, string $fieldName, array $columns, array $labels): mixed
    {
        $tokens = [];
        foreach ([$fieldCode, $fieldName] as $raw) {
            $t = trim((string) $raw);
            if ($t !== '' && ! in_array($t, $tokens, true)) {
                $tokens[] = $t;
            }
        }
        foreach ($tokens as $token) {
            if (array_key_exists($token, $row)) {
                return $row[$token];
            }
            $mapped = self::resolveFieldKey($token, $columns, $labels);
            if ($mapped !== '' && array_key_exists($mapped, $row)) {
                return $row[$mapped];
            }
        }

        return null;
    }

    /** Treat null / blank / whitespace-only string as empty. Numeric 0 is not empty. */
    private function cellIsEmpty(mixed $v): bool
    {
        if ($v === null) {
            return true;
        }
        if (is_string($v) && trim($v) === '') {
            return true;
        }

        return false;
    }

    private function isCalendarFieldType(string $fieldType): bool
    {
        $t = strtolower(trim($fieldType));

        return $t === 'date' || $t === 'datetime';
    }

    /**
     * Strict wall clock. No timezone conversion.
     * A zone suffix or T separator is "other". An impossible day or clock is "invalid".
     *
     * @return array{state: 'ok', wall: array{kind: 'date'|'datetime', key: string, y: int, m: int, d: int, text: string}}|array{state: 'invalid'}|array{state: 'other'}
     */
    private function parseWallClock(mixed $v): array
    {
        if (! is_string($v)) {
            return ['state' => 'other'];
        }
        $t = trim($v);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $t, $date) === 1) {
            $y = (int) $date[1];
            $m = (int) $date[2];
            $d = (int) $date[3];
            if (! checkdate($m, $d, $y)) {
                return ['state' => 'invalid'];
            }

            return ['state' => 'ok', 'wall' => [
                'kind' => 'date',
                'key' => sprintf('%04d%02d%02d000000', $y, $m, $d),
                'y' => $y,
                'm' => $m,
                'd' => $d,
                'text' => $t,
            ]];
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $t, $stamped) !== 1) {
            return ['state' => 'other'];
        }
        $y = (int) $stamped[1];
        $m = (int) $stamped[2];
        $d = (int) $stamped[3];
        $hh = (int) $stamped[4];
        $mm = (int) $stamped[5];
        $ss = (int) $stamped[6];
        if (! checkdate($m, $d, $y) || $hh > 23 || $mm > 59 || $ss > 59) {
            return ['state' => 'invalid'];
        }

        return ['state' => 'ok', 'wall' => [
            'kind' => 'datetime',
            'key' => sprintf('%04d%02d%02d%02d%02d%02d', $y, $m, $d, $hh, $mm, $ss),
            'y' => $y,
            'm' => $m,
            'd' => $d,
            'text' => $t,
        ]];
    }

    private function calendarEqual(mixed $left, mixed $right): ?bool
    {
        $a = $this->parseWallClock($left);
        $b = $this->parseWallClock($right);
        if ($a['state'] !== 'ok' || $b['state'] !== 'ok') {
            return null;
        }
        if ($a['wall']['kind'] === 'datetime' && $b['wall']['kind'] === 'date') {
            return $a['wall']['y'] === $b['wall']['y']
                && $a['wall']['m'] === $b['wall']['m']
                && $a['wall']['d'] === $b['wall']['d'];
        }
        if ($a['wall']['kind'] === $b['wall']['kind']) {
            return $a['wall']['key'] === $b['wall']['key'];
        }

        return null;
    }

    private function compareCalendar(mixed $left, mixed $right, string $op): bool
    {
        $a = $this->parseWallClock($left);
        $b = $this->parseWallClock($right);
        if ($a['state'] !== 'ok' || $b['state'] !== 'ok') {
            return false;
        }
        $r = strcmp($a['wall']['key'], $b['wall']['key']);

        return match ($op) {
            '>' => $r > 0,
            '>=' => $r >= 0,
            '<' => $r < 0,
            '<=' => $r <= 0,
            default => false,
        };
    }

    private function nextCalendarDay(int $y, int $m, int $d): string
    {
        $leap = ($y % 4 === 0 && $y % 100 !== 0) || $y % 400 === 0;
        $dim = [0, 31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        $d++;
        if ($m < 1 || $m > 12 || $d > $dim[$m]) {
            $d = 1;
            $m++;
            if ($m > 12) {
                $m = 1;
                $y++;
            }
        }

        return sprintf('%04d-%02d-%02d', $y, $m, $d);
    }

    /**
     * Range compare. Numbers stay numeric. A pair of real YYYY-MM-DD values compares as dates.
     * Null, blank, invalid dates, datetime strings, and mixed number/date pairs do not match.
     * date/datetime fields do not use this method.
     */
    private function cmpNum(mixed $a, mixed $b, string $op): bool
    {
        $na = $this->toNumber($a);
        $nb = $this->toNumber($b);
        if ($na !== null && $nb !== null) {
            $r = $na <=> $nb;
        } else {
            $da = $this->strictCalendarDate($a);
            $db = $this->strictCalendarDate($b);
            if ($da === null || $db === null) {
                return false;
            }
            $r = strcmp($da, $db);
        }

        return match ($op) {
            '>' => $r > 0,
            '>=' => $r >= 0,
            '<' => $r < 0,
            '<=' => $r <= 0,
            default => false,
        };
    }

    /** Gregorian YYYY-MM-DD only. checkdate rejects overflow such as 2028-02-30. */
    private function strictCalendarDate(mixed $v): ?string
    {
        if (! is_string($v)) {
            return null;
        }
        $t = trim($v);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $t)) {
            return null;
        }
        $y = (int) substr($t, 0, 4);
        $m = (int) substr($t, 5, 2);
        $d = (int) substr($t, 8, 2);
        if (! checkdate($m, $d, $y)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $y, $m, $d);
    }

    /** @var list<string> */
    private const NUMERIC_FIELD_TYPES = [
        'number', 'numeric', 'int', 'integer', 'bigint', 'decimal', 'float', 'double',
    ];

    /** @var list<string> */
    private const RANGE_OPERATORS = ['>', '>=', '<', '<='];

    /**
     * Blank and unparseable values are not numeric. Hex and binary literals are rejected
     * so the result matches both PHP is_numeric and the frontend finite Number() check.
     */
    public static function isNumericCompareValue(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }
        if (is_float($value)) {
            return is_finite($value);
        }
        if (! is_string($value)) {
            return false;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || preg_match('/^[-+]?0[xXoObB]/', $trimmed) === 1) {
            return false;
        }

        return is_numeric($trimmed);
    }

    public static function isNumericCompareMessage(string $message): bool
    {
        return str_contains($message, '比较值须为数值');
    }

    /**
     * Stored non-string fieldType wins. Missing or string uses the already resolved upstream catalog type.
     *
     * @param  array<string, mixed>  $condition
     */
    public static function numericCompareViolation(array $condition, ?string $upstreamInputType = null): ?string
    {
        $op = trim((string) ($condition['operator'] ?? ''));
        if (! in_array($op, self::RANGE_OPERATORS, true)) {
            return null;
        }
        $stored = strtolower(trim((string) ($condition['fieldType'] ?? $condition['field_type'] ?? '')));
        $effective = ($stored !== '' && $stored !== 'string')
            ? $stored
            : strtolower(trim((string) $upstreamInputType));
        if (! in_array($effective, self::NUMERIC_FIELD_TYPES, true)) {
            return null;
        }
        $value = $condition['value'] ?? null;
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        if (self::isNumericCompareValue($value)) {
            return null;
        }
        $label = trim((string) ($condition['fieldName'] ?? $condition['field_name'] ?? ''));
        if ($label === '') {
            $label = trim((string) ($condition['fieldCode'] ?? $condition['field_code'] ?? ''));
        }

        return self::numericCompareMessage($label, $op);
    }

    /**
     * The callback is used only when the stored type is missing or string.
     *
     * @param  array<string, mixed>  $nodeConfig
     * @param  (callable(array<string, mixed>): ?string)|null  $upstreamInputType
     */
    public static function firstNumericCompareViolation(array $nodeConfig, ?callable $upstreamInputType = null): ?string
    {
        $raw = $nodeConfig['row_filter_conditions'] ?? $nodeConfig['rowFilterConditions'] ?? [];
        if (! is_array($raw)) {
            return null;
        }
        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }
            $upstream = null;
            $stored = strtolower(trim((string) ($row['fieldType'] ?? $row['field_type'] ?? '')));
            if (($stored === '' || $stored === 'string') && $upstreamInputType !== null) {
                $resolved = $upstreamInputType($row);
                $upstream = is_string($resolved) ? $resolved : null;
            }
            $message = self::numericCompareViolation($row, $upstream);
            if ($message !== null) {
                return $message;
            }
        }

        return null;
    }

    /**
     * Shared gate: an illegal numeric comparison throws before provision or flush callbacks run.
     *
     * @param  array<string, mixed>  $nodeConfig
     * @param  (callable(array<string, mixed>): ?string)|null  $upstreamInputType
     */
    public static function rejectOrWrite(array $nodeConfig, ?callable $upstreamInputType, callable $provision, callable $flush): void
    {
        $message = self::firstNumericCompareViolation($nodeConfig, $upstreamInputType);
        if ($message !== null) {
            throw new InvalidArgumentException($message);
        }
        $provision();
        $flush();
    }

    public static function numericCompareMessage(string $fieldLabel, string $operator): string
    {
        $opLabel = match ($operator) {
            '>' => '大于',
            '>=' => '大于等于',
            '<' => '小于',
            '<=' => '小于等于',
            default => $operator,
        };

        return '筛选字段「'.$fieldLabel.'」的「'.$opLabel.'」比较值须为数值';
    }

    private function toNumber(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        if (is_string($v)) {
            $t = trim($v);
            if ($t === '') {
                return null;
            }
            if (is_numeric($t)) {
                return (float) $t;
            }
        }

        return null;
    }

    private function likeContains(mixed $cell, mixed $needle): bool
    {
        $s = mb_strtolower((string) ($cell ?? ''), 'UTF-8');
        $sub = mb_strtolower(trim((string) ($needle ?? '')), 'UTF-8');

        return $sub !== '' && str_contains($s, $sub);
    }

    /** @param  true  $isIn  IN / NOT IN */
    private function inList(mixed $cell, mixed $raw, bool $isIn): bool
    {
        $list = $this->parseList($raw);
        if ($list === []) {
            return $isIn ? false : true;
        }
        $set = array_fill_keys(array_map(static fn ($x) => mb_strtolower((string) $x, 'UTF-8'), $list), true);
        $hit = isset($set[mb_strtolower((string) ($cell ?? ''), 'UTF-8')]);

        return $isIn ? $hit : ! $hit;
    }

    private function parseList(mixed $raw): array
    {
        if (is_array($raw)) {
            $out = [];
            foreach ($raw as $x) {
                $t = trim((string) $x);
                if ($t !== '') {
                    $out[] = $t;
                }
            }

            return $out;
        }
        if (is_string($raw)) {
            $parts = preg_split('/[,，;；]/u', $raw) ?: [];

            return array_values(array_filter(array_map('trim', $parts), fn ($x) => $x !== ''));
        }

        return [];
    }

    /**
     * @param  array{fieldCode: string, fieldType?: string, operator: string, value: mixed}  $c
     */
    private function buildOneWhereSql(array $c): string
    {
        $col = $this->quoteIdent($c['fieldCode']);
        $op = $c['operator'];
        $v = $c['value'];
        if ($this->isCalendarFieldType((string) ($c['fieldType'] ?? ''))) {
            $calendarSql = $this->buildCalendarWhereSql($col, $op, $v);
            if ($calendarSql !== null) {
                return $calendarSql;
            }
        }

        return match ($op) {
            'IS NULL' => '('.$col.' IS NULL OR TRIM(CAST('.$col.' AS CHAR)) = \'\')',
            'IS NOT NULL' => '('.$col.' IS NOT NULL AND TRIM(CAST('.$col.' AS CHAR)) <> \'\')',
            '=' => $col.' = '.$this->quoteString((string) $v),
            '!=' => $col.' <> '.$this->quoteString((string) $v),
            '>', '>=', '<', '<=' => $col.' '.$op.' '.$this->quoteString((string) $v),
            'LIKE' => $col.' LIKE '.$this->quoteString('%'.$this->escapeLikeWildcards((string) $v).'%'),
            'NOT LIKE' => $col.' NOT LIKE '.$this->quoteString('%'.$this->escapeLikeWildcards((string) $v).'%'),
            'IN' => $col.' IN '.$this->buildInListSql($v),
            'NOT IN' => $col.' NOT IN '.$this->buildInListSql($v),
            default => '1=1',
        };
    }

    /**
     * Memory-equivalent SQL for a date or datetime field.
     * Returns null when the value is not a calendar shape, so the caller keeps string comparison.
     * Well-formed wall times compare in lexical order. A pure date bound is that day's 00:00:00.
     */
    private function buildCalendarWhereSql(string $col, string $op, mixed $v): ?string
    {
        if (! in_array($op, ['=', '!=', '>', '>=', '<', '<='], true)) {
            return null;
        }
        $parsed = $this->parseWallClock(is_string($v) ? $v : (is_scalar($v) ? (string) $v : null));
        if ($parsed['state'] === 'other') {
            return null;
        }
        if ($parsed['state'] === 'invalid') {
            if ($op === '!=') {
                return '('.$col.' <> '.$this->quoteString((string) $v).' OR '.$col.' IS NULL)';
            }

            return '1=0';
        }
        $wall = $parsed['wall'];
        $day = sprintf('%04d-%02d-%02d', $wall['y'], $wall['m'], $wall['d']);
        if ($op === '=' || $op === '!=') {
            if ($wall['kind'] === 'datetime') {
                $pred = $col.' = '.$this->quoteString($wall['text']);
            } else {
                $start = $day.' 00:00:00';
                $next = $this->nextCalendarDay($wall['y'], $wall['m'], $wall['d']).' 00:00:00';
                $pred = '('.$col.' = '.$this->quoteString($day)
                    .' OR (CHAR_LENGTH('.$col.') = 19 AND '.$col.' >= '.$this->quoteString($start)
                    .' AND '.$col.' < '.$this->quoteString($next).'))';
            }
            if ($op === '=') {
                return $pred;
            }

            return '(NOT '.$pred.' OR '.$col.' IS NULL)';
        }

        $bound = $wall['kind'] === 'date' ? $day.' 00:00:00' : $wall['text'];
        $quoted = $this->quoteString($bound);
        if ($wall['kind'] === 'date' && $op === '>=') {
            return '('.$col.' >= '.$quoted.' OR '.$col.' = '.$this->quoteString($day).')';
        }
        if ($wall['kind'] === 'date' && $op === '<=') {
            return '('.$col.' <= '.$quoted.' OR '.$col.' = '.$this->quoteString($day).')';
        }
        if ($wall['kind'] === 'date' && $op === '<') {
            return '('.$col.' < '.$quoted.' AND '.$col.' <> '.$this->quoteString($day).')';
        }

        return $col.' '.$op.' '.$quoted;
    }

    private function buildInListSql(mixed $raw): string
    {
        $list = $this->parseList($raw);
        if ($list === []) {
            return '(NULL)';
        }
        $parts = array_map(fn ($x) => $this->quoteString((string) $x), $list);

        return '('.implode(', ', $parts).')';
    }

    private function escapeLikeWildcards(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
    }

    private function quoteString(string $s): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "''"], $s)."'"; // jdy2-audit: Z-150 escape backslash
    }

    private function quoteIdent(string $name): string
    {
        $name = str_replace('`', '``', $name);

        return '`'.$name.'`';
    }
}
