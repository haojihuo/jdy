<?php

namespace App\Services\Dashboard;

use App\Services\Flow\FieldTypeToMysql;
use Illuminate\Database\Query\Builder;

/**
 * 把仪表盘筛选条件编译成输出表上的 SQL where。
 *
 * 字段一律走 $types 白名单（来自 df_result_table_fields），值一律走参数绑定，
 * 调用方不可能注入列名或 SQL 片段。算子集合与网关 rowMatchesFilter 保持一致。
 */
final class DashboardOutputFilterCompiler
{
    /** @var list<string> */
    private const NUMERIC_TYPES = [FieldTypeToMysql::TYPE_INTEGER, FieldTypeToMysql::TYPE_NUMBER];

    /** @var list<string> */
    private const DATE_TYPES = [
        FieldTypeToMysql::TYPE_DATE,
        FieldTypeToMysql::TYPE_TIME,
        FieldTypeToMysql::TYPE_DATETIME,
    ];

    /**
     * @param  list<array<string, mixed>>  $filters
     * @param  array<string, string>  $types  field_code => 标准字段类型
     *
     * @throws \InvalidArgumentException 字段不在白名单内
     */
    public function apply(Builder $query, array $filters, array $types): void
    {
        foreach ($filters as $filter) {
            if (! is_array($filter)) {
                continue;
            }
            $code = isset($filter['field_code']) && is_string($filter['field_code'])
                ? trim($filter['field_code'])
                : '';
            $operator = isset($filter['operator']) && is_string($filter['operator'])
                ? trim($filter['operator'])
                : '';
            if ($code === '' || $operator === '') {
                continue;
            }
            if (! array_key_exists($code, $types)) {
                throw new \InvalidArgumentException('筛选字段不在输出表字段范围内：'.$code);
            }

            $operator = $operator === 'not_empty' ? 'is_not_empty' : $operator;
            $values = $this->normalizeValues($filter['value'] ?? null);
            $this->applyOne(
                $query,
                $code,
                $operator,
                $values,
                $types[$code],
                ($filter['match'] ?? '') === 'number'
            );
        }
    }

    /** 组件过滤条件独立成组，不改变页面筛选与数据源约束。 */
    public function applyGroup(Builder $query, array $group, array $types): void
    {
        $mode = $group['match_mode'] ?? 'all';
        if (! in_array($mode, ['all', 'any'], true) || ! is_array($group['filters'] ?? null)) {
            throw new \InvalidArgumentException('非法组件过滤组');
        }
        $query->where(function (Builder $outer) use ($group, $mode, $types) {
            foreach ($group['filters'] as $filter) {
                $outer->where(function (Builder $inner) use ($filter, $types) {
                    $this->apply($inner, [$filter], $types);
                }, null, null, $mode === 'any' ? 'or' : 'and');
            }
        });
    }

    /**
     * @param  list<string>  $values
     */
    private function applyOne(
        Builder $query,
        string $column,
        string $operator,
        array $values,
        string $type,
        bool $numericMatch = false
    ): void {
        $nonEmpty = array_values(array_filter($values, static fn (string $v) => $v !== ''));

        if ($numericMatch && ! $this->isDate($type) && in_array($operator, ['eq', 'neq', 'in', 'not_in', 'gt', 'gte', 'lt', 'lte', 'between'], true)) {
            $this->applyNumericMatch($query, $column, $operator, $values, $type);

            return;
        }

        // 未标记数字比较时，大小和范围仍只接受可解析数字，避免文本排序把 ABC 当成大于 0。
        if (in_array($type, [FieldTypeToMysql::TYPE_TEXT, FieldTypeToMysql::TYPE_STRING], true)
            && in_array($operator, ['gt', 'gte', 'lt', 'lte', 'between'], true)) {
            $wrapped = $query->getGrammar()->wrap($column);
            $numeric = $this->textNumericSql($wrapped);
            $bounds = $operator === 'between'
                ? [['>=', $values[0] ?? ''], ['<=', $values[1] ?? '']]
                : [[$this->sqlOperator($operator), $values[0] ?? '']];
            foreach ($bounds as [$comparison, $value]) {
                if ($value === '') {
                    continue;
                }
                if ($this->finiteFilterNumber($value) === null) {
                    $query->whereRaw('1 = 0');
                    continue;
                }
                $query->whereRaw("($numeric) $comparison ?", [(float) $value]);
            }

            return;
        }

        switch ($operator) {
            case 'is_empty':
                $query->where(function (Builder $q) use ($column, $type) {
                    $q->whereNull($column);
                    if (! $this->isNumeric($type) && ! $this->isDate($type)) {
                        $q->orWhere($column, '=', '');
                    }
                });

                return;

            case 'is_not_empty':
                $query->whereNotNull($column);
                if (! $this->isNumeric($type) && ! $this->isDate($type)) {
                    $query->where($column, '<>', '');
                }

                return;

            case 'eq':
            case 'in':
                if ($nonEmpty === []) {
                    return;
                }
                if ($this->isDate($type)) {
                    $this->whereCalendarDays($query, $column, $nonEmpty);

                    return;
                }
                $query->whereIn($column, $this->castList($nonEmpty, $type));

                return;

            case 'neq':
            case 'not_in':
                if ($nonEmpty === []) {
                    return;
                }
                if ($this->isDate($type)) {
                    $query->where(function (Builder $q) use ($column, $nonEmpty) {
                        $q->where(function (Builder $inner) use ($column, $nonEmpty) {
                            $this->whereOutsideCalendarDays($inner, $column, $nonEmpty);
                        })->orWhereNull($column);
                    });

                    return;
                }
                $cast = $this->castList($nonEmpty, $type);
                $query->where(function (Builder $q) use ($column, $cast) {
                    $q->whereNotIn($column, $cast)->orWhereNull($column);
                });

                return;

            case 'contains':
                if ($nonEmpty === []) {
                    return;
                }
                $query->where($column, 'like', '%'.$this->escapeLike($nonEmpty[0]).'%');

                return;

            case 'not_contains':
                if ($nonEmpty === []) {
                    return;
                }
                $needle = '%'.$this->escapeLike($nonEmpty[0]).'%';
                $query->where(function (Builder $q) use ($column, $needle) {
                    $q->whereNull($column)->orWhere($column, 'not like', $needle);
                });

                return;

            case 'gt':
            case 'gte':
            case 'lt':
            case 'lte':
                if ($nonEmpty === []) {
                    return;
                }
                if ($this->isDate($type)) {
                    $this->whereDateComparison($query, $column, $operator, $nonEmpty[0]);

                    return;
                }
                $query->where($column, $this->sqlOperator($operator), $this->cast($nonEmpty[0], $type));

                return;

            case 'between':
                $start = $values[0] ?? '';
                $end = $values[1] ?? '';
                if ($this->isDate($type)) {
                    $startAt = $start !== '' ? $this->dayStart($start) : null;
                    $endBefore = $end !== '' ? $this->nextDayStart($end) : null;
                    if ($startAt !== null) {
                        $query->where($column, '>=', $startAt);
                    }
                    if ($endBefore !== null) {
                        $query->where($column, '<', $endBefore);
                    }

                    return;
                }
                if ($start !== '') {
                    $query->where($column, '>=', $this->cast($start, $type));
                }
                if ($end !== '') {
                    $query->where($column, '<=', $this->cast($end, $type));
                }

                return;

            case 'today':
            case 'yesterday':
            case 'this_week':
            case 'this_month':
            case 'this_quarter':
            case 'this_year':
                if (! $this->isDate($type)) {
                    throw new \InvalidArgumentException('相对日期筛选仅支持日期时间字段');
                }
                [$startAt, $endBefore] = $this->relativeRange($operator);
                $query->where($column, '>=', $startAt)->where($column, '<', $endBefore);

                return;

            default:
                throw new \InvalidArgumentException('非法筛选操作符');
        }
    }

    /**
     * 大于/小于按自然日边界比较，避免只碰到当天 00:00:00。
     */
    private function whereDateComparison(Builder $query, string $column, string $operator, string $value): void
    {
        $start = $this->dayStart($value);
        $next = $this->nextDayStart($value);
        if ($start === null || $next === null) {
            return;
        }
        match ($operator) {
            'gt' => $query->where($column, '>=', $next),
            'gte' => $query->where($column, '>=', $start),
            'lt' => $query->where($column, '<', $start),
            default => $query->where($column, '<', $next),
        };
    }

    /**
     * 不等于某天时排除该日全部时间，而不只排除 00:00:00。
     *
     * @param  list<string>  $values
     */
    private function whereOutsideCalendarDays(Builder $query, string $column, array $values): void
    {
        $ranges = [];
        foreach ($values as $value) {
            $start = $this->dayStart($value);
            $end = $this->nextDayStart($value);
            if ($start === null || $end === null) {
                continue;
            }
            $ranges[] = [$start, $end];
        }
        if ($ranges === []) {
            return;
        }
        foreach ($ranges as [$start, $end]) {
            $query->where(function (Builder $inner) use ($column, $start, $end) {
                $inner->where($column, '<', $start)->orWhere($column, '>=', $end);
            });
        }
    }

    /**
     * 单日匹配覆盖当天全部时间，避免 datetime 只命中 00:00:00。
     *
     * @param  list<string>  $values
     */
    private function whereCalendarDays(Builder $query, string $column, array $values): void
    {
        $ranges = [];
        foreach ($values as $value) {
            $start = $this->dayStart($value);
            $end = $this->nextDayStart($value);
            if ($start === null || $end === null) {
                continue;
            }
            $ranges[] = [$start, $end];
        }
        if ($ranges === []) {
            return;
        }
        $query->where(function (Builder $outer) use ($column, $ranges) {
            foreach ($ranges as [$start, $end]) {
                $outer->orWhere(function (Builder $inner) use ($column, $start, $end) {
                    $inner->where($column, '>=', $start)->where($column, '<', $end);
                });
            }
        });
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function relativeRange(string $operator): array
    {
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai')))->setTime(0, 0, 0);
        [$start, $end] = match ($operator) {
            'yesterday' => [$today->modify('-1 day'), $today],
            'this_week' => (static function () use ($today) {
                $monday = $today->modify('-'.((int) $today->format('N') - 1).' days');

                return [$monday, $monday->modify('+7 days')];
            })(),
            'this_month' => [
                $today->setDate((int) $today->format('Y'), (int) $today->format('n'), 1),
                $today->setDate((int) $today->format('Y'), (int) $today->format('n'), 1)->modify('+1 month'),
            ],
            'this_quarter' => (static function () use ($today) {
                $qStart = (int) (floor(((int) $today->format('n') - 1) / 3) * 3) + 1;
                $start = $today->setDate((int) $today->format('Y'), $qStart, 1);

                return [$start, $start->modify('+3 months')];
            })(),
            'this_year' => [
                $today->setDate((int) $today->format('Y'), 1, 1),
                $today->setDate((int) $today->format('Y') + 1, 1, 1),
            ],
            default => [$today, $today->modify('+1 day')],
        };

        return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    }

    private function dayStart(string $value): ?string
    {
        $day = $this->calendarDay($value);

        return $day?->format('Y-m-d H:i:s');
    }

    private function nextDayStart(string $value): ?string
    {
        $day = $this->calendarDay($value);

        return $day?->modify('+1 day')->format('Y-m-d H:i:s');
    }

    private function calendarDay(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $tz = new \DateTimeZone('Asia/Shanghai');
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) === 1) {
            return (new \DateTimeImmutable($m[1].'-'.$m[2].'-'.$m[3], $tz))->setTime(0, 0, 0);
        }
        try {
            return (new \DateTimeImmutable($value, $tz))->setTime(0, 0, 0);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function normalizeValues(mixed $value): array
    {
        $list = is_array($value) ? $value : [$value];
        $out = [];
        foreach ($list as $item) {
            if ($item === null) {
                $out[] = '';

                continue;
            }
            if (is_bool($item)) {
                $out[] = $item ? '1' : '0';

                continue;
            }
            if (is_scalar($item)) {
                $out[] = trim((string) $item);
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $values
     * @return list<string|float|int>
     */
    private function castList(array $values, string $type): array
    {
        return array_values(array_map(fn (string $v) => $this->cast($v, $type), $values));
    }

    private function cast(string $value, string $type): string|float|int
    {
        if (! $this->isNumeric($type) || ! is_numeric($value)) {
            return $value;
        }

        return $type === FieldTypeToMysql::TYPE_INTEGER ? (int) $value : (float) $value;
    }

    /**
     * 先转成有限数值再比较。NULL、空串和非数字不满足「不等于 0」。
     *
     * @param  list<string>  $values
     */
    private function applyNumericMatch(Builder $query, string $column, string $operator, array $values, string $type): void
    {
        $wrapped = $query->getGrammar()->wrap($column);
        $prefix = [];
        if ($this->isNumeric($type)) {
            $expr = $wrapped;
        } else {
            $expr = $this->textNumericSql($wrapped);
        }
        if ($operator === 'between') {
            $startRaw = $values[0] ?? '';
            $endRaw = $values[1] ?? '';
            if ($startRaw === '' && $endRaw === '') {
                return;
            }
            $start = $startRaw === '' ? null : $this->finiteFilterNumber($startRaw);
            $end = $endRaw === '' ? null : $this->finiteFilterNumber($endRaw);
            if (($startRaw !== '' && $start === null) || ($endRaw !== '' && $end === null)) {
                $query->whereRaw('1 = 0');

                return;
            }
            if ($start !== null) {
                $query->whereRaw("($expr) >= ?", array_merge($prefix, [$start]));
            }
            if ($end !== null) {
                $query->whereRaw("($expr) <= ?", array_merge($prefix, [$end]));
            }

            return;
        }
        $targets = [];
        foreach ($values as $value) {
            $number = $this->finiteFilterNumber($value);
            if ($number !== null) {
                $targets[] = $number;
            }
        }
        if ($targets === []) {
            $query->whereRaw('1 = 0');

            return;
        }
        if ($operator === 'eq' || $operator === 'in') {
            $list = $operator === 'eq' ? [$targets[0]] : $targets;
            $marks = implode(',', array_fill(0, count($list), '?'));
            $query->whereRaw("($expr) IN ($marks)", array_merge($prefix, $list));

            return;
        }
        if ($operator === 'neq' || $operator === 'not_in') {
            $list = $operator === 'neq' ? [$targets[0]] : $targets;
            $marks = implode(',', array_fill(0, count($list), '?'));
            $query->whereRaw("($expr) NOT IN ($marks)", array_merge($prefix, $list));

            return;
        }
        $query->whereRaw("($expr) ".$this->sqlOperator($operator).' ?', array_merge($prefix, [$targets[0]]));
    }

    /**
     * 文本按双精度比较。先排除溢出、下溢、NaN 和进制写法，再 CAST，避免非法内容让整句失败。
     */
    private function textNumericSql(string $wrapped): string
    {
        $trimmed = "REGEXP_REPLACE($wrapped, '^[ \t\r\n]+|[ \t\r\n]+$', '')";
        $pattern = '^[+-]?([0-9]+([.][0-9]*)?|[.][0-9]+)([eE][+-]?[0-9]+)?$';
        $zero = '^[+-]?0+([.]0*)?([eE][+-]?[0-9]+)?$';

        return <<<SQL
(SELECT CASE
  WHEN t NOT REGEXP '$pattern' THEN NULL
  WHEN t REGEXP '$zero' THEN 0
  WHEN CHAR_LENGTH(exp_digits) > 3 THEN NULL
  WHEN ABS(exp_num) > 308 THEN NULL
  WHEN adjusted > 308 OR adjusted < -323 THEN NULL
  WHEN adjusted = 308 AND significand > 1.7976931348623157 THEN NULL
  ELSE CAST(t AS DOUBLE)
END
FROM (
  SELECT t, exp_digits, exp_num, (order_mag + exp_num) AS adjusted, significand
  FROM (
    SELECT
      t,
      exp_digits,
      CAST(IF(exp_digits = '', '0', exp_digits) AS SIGNED) AS exp_num,
      CASE
        WHEN integer_part REGEXP '[1-9]' THEN CHAR_LENGTH(REGEXP_REPLACE(integer_part, '^0+', '')) - 1
        ELSE -(CHAR_LENGTH(fraction) - CHAR_LENGTH(REGEXP_REPLACE(fraction, '^0+', '')) + 1)
      END AS order_mag,
      CASE
        WHEN integer_part REGEXP '[1-9]' THEN CAST(CONCAT(
          LEFT(REGEXP_REPLACE(integer_part, '^0+', ''), 1), '.',
          IF(SUBSTRING(CONCAT(REGEXP_REPLACE(integer_part, '^0+', ''), fraction), 2, 16) = '', '0', SUBSTRING(CONCAT(REGEXP_REPLACE(integer_part, '^0+', ''), fraction), 2, 16))
        ) AS DOUBLE)
        ELSE CAST(CONCAT(
          LEFT(REGEXP_REPLACE(fraction, '^0+', ''), 1), '.',
          IF(SUBSTRING(REGEXP_REPLACE(fraction, '^0+', ''), 2, 16) = '', '0', SUBSTRING(REGEXP_REPLACE(fraction, '^0+', ''), 2, 16))
        ) AS DOUBLE)
      END AS significand
    FROM (
      SELECT
        t,
        IFNULL(REGEXP_REPLACE(REGEXP_SUBSTR(t, '[eE][+-]?[0-9]+\$'), '^[eE][+-]?', ''), '') AS exp_digits,
        SUBSTRING_INDEX(REGEXP_REPLACE(REGEXP_REPLACE(t, '[eE][+-]?[0-9]+\$', ''), '^[+-]', ''), '.', 1) AS integer_part,
        IF(LOCATE('.', REGEXP_REPLACE(REGEXP_REPLACE(t, '[eE][+-]?[0-9]+\$', ''), '^[+-]', '')) = 0, '',
          SUBSTRING(
            REGEXP_REPLACE(REGEXP_REPLACE(t, '[eE][+-]?[0-9]+\$', ''), '^[+-]', ''),
            LOCATE('.', REGEXP_REPLACE(REGEXP_REPLACE(t, '[eE][+-]?[0-9]+\$', ''), '^[+-]', '')) + 1
          )
        ) AS fraction
      FROM (SELECT $trimmed AS t) AS raw
    ) AS parts
  ) AS magnitude
) AS decision)
SQL;
    }

    private function finiteFilterNumber(string $value): ?float
    {
        $trimmed = trim($value, " \t\r\n");
        if ($trimmed === '' || preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/', $trimmed) !== 1) {
            return null;
        }
        $number = (float) $trimmed;

        return is_finite($number) ? $number : null;
    }

    private function sqlOperator(string $operator): string
    {
        return match ($operator) {
            'gt' => '>',
            'gte' => '>=',
            'lt' => '<',
            default => '<=',
        };
    }

    private function isNumeric(string $type): bool
    {
        return in_array($type, self::NUMERIC_TYPES, true);
    }

    private function isDate(string $type): bool
    {
        return in_array($type, self::DATE_TYPES, true);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
