<?php

namespace Tests\Unit;

use App\Domain\Forms\PercentDisplayText;
use PHPUnit\Framework\TestCase;

class PercentDisplayTextTest extends TestCase
{
    public function test_reads_list_settings_and_only_indexes_percent_number_fields(): void
    {
        $this->assertSame('percent', PercentDisplayText::readSettings(['numberFormat' => 'percent'])['formatType']);
        $this->assertSame('percent', PercentDisplayText::readSettings(['formatType' => 'percent'])['formatType']);
        $this->assertSame('number', PercentDisplayText::readSettings([
            'formatType' => 'number',
            'numberFormat' => 'percent',
        ])['formatType']);
        $this->assertFalse(PercentDisplayText::readSettings([
            'decimalEnabled' => false,
            'keepDecimalDigits' => true,
        ])['decimalEnabled']);
        $this->assertTrue(PercentDisplayText::readSettings(['keepDecimalDigits' => true])['decimalEnabled']);
        $this->assertSame(0, PercentDisplayText::readSettings(['precision' => ''])['precision']);
        $this->assertSame(2, PercentDisplayText::readSettings(['precision' => '2'])['precision']);
        $this->assertSame(0, PercentDisplayText::readSettings(['precision' => -3])['precision']);

        $indexed = PercentDisplayText::indexFromFieldSchema([
            [
                'type' => 'number',
                'code' => 'field_9',
                'id' => 'id_progress',
                'label' => '整改进度-0912',
                'specialSettings' => ['numberFormat' => 'percent'],
            ],
            [
                'type' => 'number',
                'id' => 'legacy_percent',
                'specialSettings' => ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 2],
            ],
            [
                'type' => 'number',
                'code' => 'field_amount',
                'specialSettings' => ['numberFormat' => 'number'],
            ],
            [
                'type' => 'input_text',
                'code' => 'field_note',
                'specialSettings' => ['numberFormat' => 'percent'],
            ],
        ]);

        $this->assertSame(['field_9', 'legacy_percent'], array_keys($indexed));
        $this->assertFalse($indexed['field_9']['decimalEnabled']);
        $this->assertSame(0, $indexed['field_9']['precision']);
        $this->assertTrue($indexed['legacy_percent']['decimalEnabled']);
    }

    public function test_display_text_matches_the_list_rules_for_search_needles(): void
    {
        $plain = ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0];
        $rounded = ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 0];
        $padded = ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 2];

        $this->assertSame('50%', PercentDisplayText::format(0.5, $plain));
        $this->assertSame('50%', PercentDisplayText::format('0.5', $plain));
        $this->assertTrue(str_contains(PercentDisplayText::format(0.5, $plain), '50'));
        $this->assertTrue(str_contains(PercentDisplayText::format(0.5, $plain), '50%'));
        $this->assertSame('13%', PercentDisplayText::format(0.125, $rounded));
        $this->assertTrue(str_contains(PercentDisplayText::format(0.125, $rounded), '13'));
        $this->assertSame('5%', PercentDisplayText::format(0.05, $plain));
        $this->assertTrue(str_contains(PercentDisplayText::format(0.5, $plain), '5'));
        $this->assertFalse(str_contains(PercentDisplayText::format(0.05, $plain), '0'));
        $this->assertSame('0%', PercentDisplayText::format(0, $plain));
        $this->assertSame('', PercentDisplayText::format(null, $plain));
        $this->assertSame('', PercentDisplayText::format('', $plain));
        $this->assertSame('-50%', PercentDisplayText::format(-0.5, $plain));
        $this->assertSame('-13%', PercentDisplayText::format(-0.125, $rounded));
        $this->assertSame('12%', PercentDisplayText::format(0.124, $rounded));
        $this->assertSame('14%', PercentDisplayText::format(0.135, $rounded));
        $this->assertSame('100%', PercentDisplayText::format(0.995, $rounded));
        $this->assertSame('50.00%', PercentDisplayText::format(0.5, $padded));
        $this->assertSame('13.44%', PercentDisplayText::format(0.1344, $padded));
        $this->assertSame('1e-5%', PercentDisplayText::format('1e-7', $plain));
        $this->assertSame('1e-5%', PercentDisplayText::format('1e-7', $rounded));
        $this->assertSame('50', PercentDisplayText::format(50, [
            'formatType' => 'number',
            'decimalEnabled' => false,
            'precision' => 0,
        ]));
    }

    public function test_display_precision_cap_follows_the_list_limit_of_100(): void
    {
        $wide = ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 150];
        $capped = ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 100];

        $this->assertSame(PercentDisplayText::format('0.5', $capped), PercentDisplayText::format('0.5', $wide));
    }

    public function test_mongo_expression_produces_the_same_display_text_as_the_php_rules(): void
    {
        $cases = [
            [0.5, ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0], '50%'],
            ['0.5', ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0], '50%'],
            [0.125, ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 0], '13%'],
            [0.05, ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0], '5%'],
            [0, ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0], '0%'],
            [null, ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0], ''],
            ['', ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0], ''],
            [-0.5, ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0], '-50%'],
            [-0.125, ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 0], '-13%'],
            [0.124, ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 0], '12%'],
            [0.135, ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 0], '14%'],
            [0.995, ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 0], '100%'],
            [0.5, ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 2], '50.00%'],
            [0.1344, ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 2], '13.44%'],
            ['1e-7', ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 0], '1e-5%'],
            ['1.20e-7', ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0], '1.2e-5%'],
        ];

        foreach ($cases as [$stored, $settings, $expected]) {
            $expr = PercentDisplayText::mongoExpr('root_values.field_9', $settings);
            $encoded = json_encode($expr);
            $this->assertIsString($encoded);
            $this->assertStringNotContainsString('"$round"', $encoded);
            $document = ['root_values' => []];
            if ($stored !== null) {
                $document['root_values']['field_9'] = $stored;
            }
            $this->assertSame($expected, $this->evaluate($expr, $document), $expected);
        }
    }

    /**
     * 只覆盖本表达式用到的聚合算子，用来在没有 Mongo 进程时核对表达式本身。
     * 数值转字符串使用 json_encode，与 Mongo $toString 是否逐字相同未在真实 Mongo 上执行。
     *
     * @param  array<string, mixed>  $document
     */
    private function evaluate(mixed $expr, array $document, array $vars = []): mixed
    {
        if (! is_array($expr)) {
            if (is_string($expr) && str_starts_with($expr, '$$')) {
                $name = substr($expr, 2);
                if (! str_contains($name, '.')) {
                    return $vars[$name] ?? null;
                }
                [$varName, $field] = explode('.', $name, 2);
                $owner = $vars[$varName] ?? null;

                return is_array($owner) ? $this->readPath($owner, $field) : null;
            }
            if (is_string($expr) && str_starts_with($expr, '$')) {
                return $this->readPath($document, substr($expr, 1));
            }

            return $expr;
        }

        if (array_is_list($expr)) {
            return array_map(fn (mixed $item): mixed => $this->evaluate($item, $document, $vars), $expr);
        }

        $operator = array_key_first($expr);
        if (! is_string($operator) || ! str_starts_with($operator, '$')) {
            $documentValue = [];
            foreach ($expr as $key => $value) {
                $documentValue[$key] = $this->evaluate($value, $document, $vars);
            }

            return $documentValue;
        }
        $arg = $expr[$operator];

        return match ($operator) {
            '$let' => $this->evaluateLet($arg, $document, $vars),
            '$cond' => $this->evaluate($this->truthy($this->evaluate($arg[0], $document, $vars)) ? $arg[1] : $arg[2], $document, $vars),
            '$switch' => $this->evaluateSwitch($arg, $document, $vars),
            '$eq' => $this->evaluate($arg[0], $document, $vars) === $this->evaluate($arg[1], $document, $vars),
            '$ne' => $this->evaluate($arg[0], $document, $vars) !== $this->evaluate($arg[1], $document, $vars),
            '$lt' => $this->evaluate($arg[0], $document, $vars) < $this->evaluate($arg[1], $document, $vars),
            '$lte' => $this->evaluate($arg[0], $document, $vars) <= $this->evaluate($arg[1], $document, $vars),
            '$gt' => $this->evaluate($arg[0], $document, $vars) > $this->evaluate($arg[1], $document, $vars),
            '$gte' => $this->evaluate($arg[0], $document, $vars) >= $this->evaluate($arg[1], $document, $vars),
            '$and' => $this->allTrue($arg, $document, $vars),
            '$or' => $this->anyTrue($arg, $document, $vars),
            '$not' => ! $this->truthy($this->evaluate($arg[0], $document, $vars)),
            '$in' => in_array($this->evaluate($arg[0], $document, $vars), $this->evaluate($arg[1], $document, $vars), true),
            '$concat' => $this->concat($arg, $document, $vars),
            '$substrCP' => $this->substr($arg, $document, $vars),
            '$strLenCP' => mb_strlen((string) $this->evaluate($arg, $document, $vars)),
            '$indexOfCP' => mb_strpos((string) $this->evaluate($arg[0], $document, $vars), (string) $this->evaluate($arg[1], $document, $vars)) === false
                ? -1
                : mb_strpos((string) $this->evaluate($arg[0], $document, $vars), (string) $this->evaluate($arg[1], $document, $vars)),
            '$toLower' => strtolower((string) $this->evaluate($arg, $document, $vars)),
            '$regexFind' => $this->regexFind($arg, $document, $vars),
            '$regexMatch' => $this->regexMatch($arg, $document, $vars),
            '$arrayElemAt' => $this->arrayElemAt($arg, $document, $vars),
            '$ifNull' => $this->ifNull($arg, $document, $vars),
            '$add' => array_sum(array_map(fn (mixed $item): int|float => (float) $this->evaluate($item, $document, $vars), $arg)),
            '$subtract' => (float) $this->evaluate($arg[0], $document, $vars) - (float) $this->evaluate($arg[1], $document, $vars),
            '$toInt' => (int) $this->evaluate($arg, $document, $vars),
            '$toString' => $this->toText($this->evaluate($arg, $document, $vars)),
            '$mod' => ((int) $this->evaluate($arg[0], $document, $vars)) % ((int) $this->evaluate($arg[1], $document, $vars)),
            '$floor' => (int) floor((float) $this->evaluate($arg, $document, $vars)),
            '$divide' => (float) $this->evaluate($arg[0], $document, $vars) / (float) $this->evaluate($arg[1], $document, $vars),
            '$max' => max(array_map(fn (mixed $item): int|float => (float) $this->evaluate($item, $document, $vars), $arg)),
            '$type' => $this->typeOf($this->evaluate($arg, $document, $vars)),
            '$convert' => $this->convert($arg, $document, $vars),
            '$replaceAll' => str_replace(
                (string) $this->evaluate($arg['find'], $document, $vars),
                (string) $this->evaluate($arg['replacement'], $document, $vars),
                (string) $this->evaluate($arg['input'], $document, $vars)
            ),
            '$map' => $this->mapValues($arg, $document, $vars),
            '$range' => range((int) $this->evaluate($arg[0], $document, $vars), (int) $this->evaluate($arg[1], $document, $vars) - 1),
            '$reduce' => $this->reduce($arg, $document, $vars),
            '$reverseArray' => array_reverse($this->evaluate($arg, $document, $vars)),
            '$concatArrays' => $this->concatArrays($arg, $document, $vars),
            default => throw new \RuntimeException('unsupported operator '.$operator),
        };
    }

    /**
     * @param  array<string, mixed>  $arg
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $vars
     */
    private function evaluateLet(array $arg, array $document, array $vars): mixed
    {
        foreach ($arg['vars'] as $name => $value) {
            $vars[$name] = $this->evaluate($value, $document, $vars);
        }

        return $this->evaluate($arg['in'], $document, $vars);
    }

    /**
     * @param  array<string, mixed>  $arg
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $vars
     */
    private function evaluateSwitch(array $arg, array $document, array $vars): mixed
    {
        foreach ($arg['branches'] as $branch) {
            if ($this->truthy($this->evaluate($branch['case'], $document, $vars))) {
                return $this->evaluate($branch['then'], $document, $vars);
            }
        }

        return $this->evaluate($arg['default'], $document, $vars);
    }

    /**
     * @param  array<int, mixed>  $arg
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $vars
     */
    private function concat(array $arg, array $document, array $vars): string
    {
        $text = '';
        foreach ($arg as $part) {
            $value = $this->evaluate($part, $document, $vars);
            if ($value === null) {
                return '';
            }
            $text .= $this->toText($value);
        }

        return $text;
    }

    /**
     * @param  array<int, mixed>  $arg
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $vars
     */
    private function substr(array $arg, array $document, array $vars): string
    {
        $text = (string) $this->evaluate($arg[0], $document, $vars);
        $start = (int) $this->evaluate($arg[1], $document, $vars);
        $length = (int) $this->evaluate($arg[2], $document, $vars);
        if ($start < 0 || $length <= 0) {
            return '';
        }

        return mb_substr($text, $start, $length);
    }

    /**
     * @param  array<string, mixed>  $arg
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $vars
     * @return array{match: string, idx: int, captures: list<string|null>}|null
     */
    private function regexFind(array $arg, array $document, array $vars): ?array
    {
        $input = (string) $this->evaluate($arg['input'], $document, $vars);
        $pattern = '#'.str_replace('#', '\#', (string) $arg['regex']).'#u';
        if (preg_match($pattern, $input, $matched, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $captures = [];
        foreach (array_slice($matched, 1) as $group) {
            $captures[] = $group[1] === -1 ? null : $group[0];
        }

        return ['match' => $matched[0][0], 'idx' => $matched[0][1], 'captures' => $captures];
    }

    /**
     * @param  array<string, mixed>  $arg
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $vars
     */
    private function regexMatch(array $arg, array $document, array $vars): bool
    {
        $input = (string) $this->evaluate($arg['input'], $document, $vars);
        $pattern = '#'.str_replace('#', '\#', (string) $arg['regex']).'#u';

        return preg_match($pattern, $input) === 1;
    }

    /**
     * @param  array<int, mixed>  $arg
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $vars
     */
    private function arrayElemAt(array $arg, array $document, array $vars): mixed
    {
        $list = $this->evaluate($arg[0], $document, $vars);
        if (! is_array($list)) {
            return null;
        }
        $index = (int) $this->evaluate($arg[1], $document, $vars);

        return $list[$index] ?? null;
    }

    /**
     * @param  array<int, mixed>  $arg
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $vars
     */
    private function ifNull(array $arg, array $document, array $vars): mixed
    {
        $value = $this->evaluate($arg[0], $document, $vars);

        return $value === null ? $this->evaluate($arg[1], $document, $vars) : $value;
    }

    /**
     * @param  array<string, mixed>  $arg
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $vars
     */
    private function convert(array $arg, array $document, array $vars): mixed
    {
        $value = $this->evaluate($arg['input'], $document, $vars);
        if ($value === null || $value instanceof \stdClass) {
            return $this->evaluate($arg['onNull'], $document, $vars);
        }
        if ($arg['to'] === 'string') {
            return $this->toText($value);
        }
        if ($arg['to'] === 'int') {
            if (is_string($value) && preg_match('/^[+-]?\d+$/', $value) !== 1) {
                return $this->evaluate($arg['onError'], $document, $vars);
            }

            return (int) $value;
        }

        return $this->evaluate($arg['onError'], $document, $vars);
    }

    /**
     * @param  array<string, mixed>  $arg
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $vars
     * @return list<mixed>
     */
    private function mapValues(array $arg, array $document, array $vars): array
    {
        $input = $this->evaluate($arg['input'], $document, $vars);
        $out = [];
        foreach (is_array($input) ? $input : [] as $item) {
            $vars[$arg['as']] = $item;
            $out[] = $this->evaluate($arg['in'], $document, $vars);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $arg
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $vars
     */
    private function reduce(array $arg, array $document, array $vars): mixed
    {
        $value = $this->evaluate($arg['initialValue'], $document, $vars);
        $input = $this->evaluate($arg['input'], $document, $vars);
        foreach (is_array($input) ? $input : [] as $item) {
            $vars['this'] = $item;
            $vars['value'] = $value;
            $value = $this->evaluate($arg['in'], $document, $vars);
        }

        return $value;
    }

    /**
     * @param  array<int, mixed>  $arg
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $vars
     * @return list<mixed>
     */
    private function concatArrays(array $arg, array $document, array $vars): array
    {
        $out = [];
        foreach ($arg as $part) {
            $list = $this->evaluate($part, $document, $vars);
            foreach (is_array($list) ? $list : [] as $item) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * @param  array<int, mixed>  $arg
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $vars
     */
    private function allTrue(array $arg, array $document, array $vars): bool
    {
        foreach ($arg as $item) {
            if (! $this->truthy($this->evaluate($item, $document, $vars))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, mixed>  $arg
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $vars
     */
    private function anyTrue(array $arg, array $document, array $vars): bool
    {
        foreach ($arg as $item) {
            if ($this->truthy($this->evaluate($item, $document, $vars))) {
                return true;
            }
        }

        return false;
    }

    private function truthy(mixed $value): bool
    {
        return $value !== null && $value !== false && $value !== 0 && $value !== '' && $value !== [];
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function readPath(array $document, string $path): mixed
    {
        $cursor = $document;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($cursor) || ! array_key_exists($segment, $cursor)) {
                return new \stdClass;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    private function typeOf(mixed $value): string
    {
        if ($value instanceof \stdClass) {
            return 'missing';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_int($value)) {
            return 'int';
        }
        if (is_float($value)) {
            return 'double';
        }
        if (is_string($value)) {
            return 'string';
        }
        if (is_bool($value)) {
            return 'bool';
        }

        return is_array($value) && array_is_list($value) ? 'array' : 'object';
    }

    private function toText(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            $encoded = json_encode($value);

            return is_string($encoded) ? $encoded : '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }
}
