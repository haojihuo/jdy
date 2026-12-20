<?php

namespace Tests\Unit;

use App\Survey\Visibility;
use PHPUnit\Framework\TestCase;

class VisibilityTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private function questions(): array
    {
        $q = fn (string $id, string $type, array $logic = []) => [
            'id' => $id, 'type' => $type, 'logic' => $logic + ['show' => null, 'jumps' => []],
        ];

        return [
            $q('q1', 'radio', ['jumps' => [['optionId' => 'b', 'to' => 'q4'], ['optionId' => 'c', 'to' => '__end']]]),
            $q('q2', 'text'),
            $q('pb', 'pagebreak'),
            $q('q3', 'checkbox'),
            $q('q4', 'text', ['show' => ['qid' => 'q3', 'values' => ['x']]]),
            $q('q5', 'text'),
        ];
    }

    public function test_no_answers_shows_everything_without_conditional(): void
    {
        $this->assertSame(['q1', 'q2', 'pb', 'q3', 'q5'], Visibility::visibleIds($this->questions(), []));
    }

    public function test_show_logic_depends_on_source_answer(): void
    {
        $this->assertSame(['q1', 'q2', 'pb', 'q3', 'q4', 'q5'], Visibility::visibleIds($this->questions(), ['q3' => ['x', 'y']]));
        $this->assertSame(['q1', 'q2', 'pb', 'q3', 'q5'], Visibility::visibleIds($this->questions(), ['q3' => ['y']]));
    }

    public function test_jump_hides_questions_until_target(): void
    {
        // q1=b → 跳到 q4：q2 / pb / q3 隐藏；q4 的来源题 q3 不可见 → q4 也隐藏；q5 可见
        $this->assertSame(['q1', 'q5'], Visibility::visibleIds($this->questions(), ['q1' => 'b', 'q3' => ['x']]));
    }

    public function test_jump_to_end_hides_everything_after(): void
    {
        $this->assertSame(['q1'], Visibility::visibleIds($this->questions(), ['q1' => 'c', 'q2' => 'hello']));
    }
}
