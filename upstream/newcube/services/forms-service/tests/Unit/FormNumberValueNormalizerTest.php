<?php

namespace Tests\Unit;

use App\Domain\Forms\FormNumberValueNormalizer;
use PHPUnit\Framework\TestCase;

class FormNumberValueNormalizerTest extends TestCase
{
    private FormNumberValueNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->normalizer = new FormNumberValueNormalizer;
    }

    public function test_converts_numeric_strings_of_number_fields_only(): void
    {
        $schema = [
            ['id' => 'f1', 'code' => 'qty', 'type' => 'number'],
            ['id' => 'f2', 'code' => 'price', 'type' => 'number'],
            ['id' => 'f3', 'code' => 'title', 'type' => 'input_text'],
        ];

        [$root] = $this->normalizer->normalize($schema, ['qty' => '12', 'price' => '0.6667', 'title' => '12'], null);

        $this->assertSame(['qty' => 12, 'price' => 0.6667, 'title' => '12'], $root);
    }

    public function test_keeps_empty_non_numeric_and_over_long_values(): void
    {
        $schema = [
            ['id' => 'a', 'code' => 'a', 'type' => 'number'],
            ['id' => 'b', 'code' => 'b', 'type' => 'number'],
            ['id' => 'c', 'code' => 'c', 'type' => 'number'],
            ['id' => 'd', 'code' => 'd', 'type' => 'number'],
            ['id' => 'e', 'code' => 'e', 'type' => 'number'],
        ];
        $values = ['a' => null, 'b' => '', 'c' => 'abc', 'd' => '1234567890123456', 'e' => 3.5];

        [$root] = $this->normalizer->normalize($schema, $values, null);

        $this->assertSame($values, $root);
    }

    public function test_fifteen_significant_digits_round_trip_exactly(): void
    {
        $this->assertSame(123456789012345, $this->normalizer->toNumber('123456789012345'));
        $this->assertSame(0.123456789012345, $this->normalizer->toNumber('0.123456789012345'));
        $this->assertSame('0.1234567890123456', $this->normalizer->toNumber('0.1234567890123456'));
        $this->assertSame(1.0E+20, $this->normalizer->toNumber('100000000000000000000'));
        $this->assertSame(7, $this->normalizer->toNumber('007'));
        $this->assertSame(-1.5, $this->normalizer->toNumber('-1.50'));
        $this->assertSame(0.5, $this->normalizer->toNumber('.5'));
    }

    public function test_converts_number_columns_inside_subforms(): void
    {
        $schema = [
            ['id' => 'sf1', 'code' => 'lines', 'type' => 'subform'],
            ['id' => 'c1', 'code' => 'qty', 'type' => 'number', 'parentId' => 'sf1'],
            ['id' => 'c2', 'code' => 'memo', 'type' => 'input_text', 'parentId' => 'sf1'],
            ['id' => 'f1', 'code' => 'memo_root', 'type' => 'input_text'],
        ];

        [$root, $subforms] = $this->normalizer->normalize(
            $schema,
            ['qty' => '3', 'memo_root' => 'x'],
            ['sf1' => [['qty' => '2.5', 'memo' => '9'], ['qty' => '']]]
        );

        $this->assertSame(['qty' => '3', 'memo_root' => 'x'], $root);
        $this->assertSame(['sf1' => [['qty' => 2.5, 'memo' => '9'], ['qty' => '']]], $subforms);
    }

    public function test_empty_schema_or_null_values_pass_through(): void
    {
        $this->assertSame([['a' => '1'], null], $this->normalizer->normalize([], ['a' => '1'], null));

        $schema = [['id' => 'f1', 'code' => 'a', 'type' => 'number']];
        $this->assertSame([null, null], $this->normalizer->normalize($schema, null, null));
    }
}
