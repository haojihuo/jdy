<?php

namespace Tests\Feature;

use App\Domain\Forms\FieldCodeGuard;
use Tests\TestCase;

/**
 * 保存表单定义前的存储键校验。
 */
class FieldCodeGuardTest extends TestCase
{
    public function test_accepts_distinct_codes(): void
    {
        FieldCodeGuard::assertUsable([
            ['id' => 'a', 'code' => 'field_1', 'label' => '姓名'],
            ['id' => 'b', 'code' => 'field_2', 'label' => '年龄'],
        ]);

        $this->expectNotToPerformAssertions();
    }

    public function test_accepts_empty_form(): void
    {
        FieldCodeGuard::assertUsable([]);

        $this->expectNotToPerformAssertions();
    }

    public function test_rejects_duplicate_code(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('存储标识重复');

        FieldCodeGuard::assertUsable([
            ['id' => 'a', 'code' => 'field_1', 'label' => '姓名'],
            ['id' => 'b', 'code' => 'field_1', 'label' => '年龄'],
        ]);
    }

    public function test_rejects_code_colliding_with_meta_key(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('不能以下划线开头');

        FieldCodeGuard::assertUsable([
            ['id' => 'a', 'code' => '_subforms', 'label' => '明细'],
        ]);
    }

    public function test_rejects_missing_code(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('缺少存储标识');

        FieldCodeGuard::assertUsable([
            ['id' => 'a', 'code' => '  ', 'label' => '姓名'],
        ]);
    }

    public function test_message_names_both_conflicting_fields(): void
    {
        $this->expectExceptionMessage('字段「年龄」与「姓名」');

        FieldCodeGuard::assertUsable([
            ['id' => 'a', 'code' => 'field_1', 'label' => '姓名'],
            ['id' => 'b', 'code' => 'field_1', 'label' => '年龄'],
        ]);
    }
}
