<?php

namespace Tests\Unit;

use App\Domain\Forms\FormSerialNumberGenerator;
use App\Services\Tenant\AppObjectNames;
use PHPUnit\Framework\TestCase;

class FormSerialNumberJoinPartsTest extends TestCase
{
    private FormSerialNumberGenerator $generator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->generator = new FormSerialNumberGenerator(new AppObjectNames);
    }

    public function test_joins_non_empty_parts_with_separator(): void
    {
        $this->assertSame('NO-00001-20261014', $this->generator->joinSerialParts(['NO', '00001', '20261014']));
    }

    public function test_skips_empty_literal_at_any_position(): void
    {
        $this->assertSame('00001', $this->generator->joinSerialParts(['00001', '']));
        $this->assertSame('00001', $this->generator->joinSerialParts(['', '00001']));
        $this->assertSame('00001-20261014', $this->generator->joinSerialParts(['00001', '', '20261014']));
    }

    public function test_skips_whitespace_only_literal_and_keeps_inner_spaces(): void
    {
        $this->assertSame('00001-20261014', $this->generator->joinSerialParts(['00001', '   ', '20261014']));
        $this->assertSame('A B-00001', $this->generator->joinSerialParts(['A B', '00001']));
    }
}
