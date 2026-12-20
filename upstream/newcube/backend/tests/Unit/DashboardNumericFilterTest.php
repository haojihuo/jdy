<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\V1\DashboardRuntimeQueryController;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class DashboardNumericFilterTest extends TestCase
{
    private function rowMatches(mixed $raw, string $operator, mixed $value, string $match = ''): bool
    {
        $ref = new ReflectionMethod(DashboardRuntimeQueryController::class, 'rowMatchesFilter');
        $ref->setAccessible(true);
        $controller = (new \ReflectionClass(DashboardRuntimeQueryController::class))->newInstanceWithoutConstructor();
        $filter = [
            'fieldId' => 'text',
            'operator' => $operator,
            'value' => $value,
        ];
        if ($match === 'number') {
            $filter['match'] = 'number';
        }

        return $ref->invoke($controller, ['text' => $raw], $filter);
    }

    public function test_range_not_equal_zero_keeps_only_nonzero_numbers(): void
    {
        $this->assertTrue($this->rowMatches('100', 'neq', ['0'], 'number'));
        $this->assertTrue($this->rowMatches('-2.5', 'neq', ['0'], 'number'));
        $this->assertFalse($this->rowMatches('0', 'neq', ['0'], 'number'));
        $this->assertFalse($this->rowMatches('0.0', 'neq', ['0'], 'number'));
        $this->assertFalse($this->rowMatches('-0', 'neq', ['0'], 'number'));
        $this->assertFalse($this->rowMatches(' 0 ', 'neq', ['0'], 'number'));
        $this->assertFalse($this->rowMatches('ABC', 'neq', ['0'], 'number'));
        $this->assertFalse($this->rowMatches('', 'neq', ['0'], 'number'));
        $this->assertFalse($this->rowMatches(null, 'neq', ['0'], 'number'));
        $this->assertTrue($this->rowMatches(' 100 ', 'gt', ['0'], 'number'));
        $this->assertTrue($this->rowMatches('-2.5', 'between', ['-3', '0'], 'number'));
        $this->assertTrue($this->rowMatches('0', 'between', ['-3', '0'], 'number'));
        $this->assertTrue($this->rowMatches('ABC', 'is_not_empty', null, 'number'));
        $this->assertFalse($this->rowMatches('', 'is_not_empty', null, 'number'));
        $this->assertTrue($this->rowMatches('1e-16', 'gt', ['0'], 'number'));
        $this->assertTrue($this->rowMatches('1e308', 'neq', ['0'], 'number'));
        $this->assertTrue($this->rowMatches("\t100\n", 'neq', ['0'], 'number'));
        $this->assertFalse($this->rowMatches('NaN', 'neq', ['0'], 'number'));
        $this->assertFalse($this->rowMatches('Infinity', 'neq', ['0'], 'number'));
        $this->assertFalse($this->rowMatches('1e309', 'neq', ['0'], 'number'));
        $this->assertFalse($this->rowMatches('0x10', 'neq', ['0'], 'number'));
        $this->assertFalse($this->rowMatches('0b10', 'neq', ['0'], 'number'));
        $this->assertFalse($this->rowMatches('0o10', 'neq', ['0'], 'number'));
    }

    public function test_plain_text_not_equal_keeps_non_numeric_and_blank(): void
    {
        $this->assertTrue($this->rowMatches('ABC', 'neq', ['0']));
        $this->assertTrue($this->rowMatches('', 'neq', ['0']));
        $this->assertFalse($this->rowMatches('0', 'neq', ['0']));
    }
}
