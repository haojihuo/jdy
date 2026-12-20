<?php

namespace Tests\Unit;

use App\Domain\Forms\FormSubmittedValueChecker;
use PHPUnit\Framework\TestCase;

class FormSubmittedValueCheckerTest extends TestCase
{
    private FormSubmittedValueChecker $checker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->checker = new FormSubmittedValueChecker;
    }

    public function test_rejects_text_over_max_length_and_accepts_the_limit(): void
    {
        $schema = [[
            'id' => 'field_1',
            'type' => 'input_text',
            'label' => '客户名称',
            'specialSettings' => ['maxLength' => 50],
        ]];

        $this->checker->assertValid($schema, ['field_1' => str_repeat('A', 50)], null);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('「客户名称」不能超过 50 个字符');
        $this->checker->assertValid($schema, ['field_1' => str_repeat('A', 51)], null);
    }

    public function test_rejects_unparseable_number_and_keeps_blank_and_long_numeric_text(): void
    {
        $schema = [[
            'id' => 'field_2',
            'type' => 'number',
            'label' => '合同金额',
        ]];

        $this->checker->assertValid($schema, ['field_2' => ''], null);
        $this->checker->assertValid($schema, ['field_2' => null], null);
        $this->checker->assertValid($schema, ['field_2' => '1234567890123456'], null);
        $this->checker->assertValid($schema, ['name' => 'still here'], null);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('「合同金额」必须是数字');
        $this->checker->assertValid($schema, ['field_2' => 'QA-C-not-a-number'], null);
    }

    public function test_checks_only_submitted_subform_cells(): void
    {
        $schema = [
            ['id' => 'sf1', 'type' => 'subform', 'label' => '明细'],
            ['id' => 'c1', 'code' => 'title', 'type' => 'input_text', 'label' => '名称', 'parentId' => 'sf1', 'specialSettings' => ['maxLength' => 2]],
        ];

        $this->checker->assertValid($schema, null, ['sf1' => [['title' => 'ok']]]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('明细第 2 行的「名称」不能超过 2 个字符');
        $this->checker->assertValid($schema, null, ['sf1' => [['title' => 'ok'], ['title' => 'abc']]]);
    }
}
