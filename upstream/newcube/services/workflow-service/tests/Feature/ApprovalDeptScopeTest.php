<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalDeptScope;
use App\Domain\Workflow\Runtime\ApprovalFormValues;
use App\Domain\Workflow\Runtime\ConditionEvaluator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ApprovalDeptScopeTest extends TestCase
{
    private const CONN = 'dept_scope_test';

    private ApprovalDeptScope $scope;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.connections.'.self::CONN, [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge(self::CONN);

        Schema::connection(self::CONN)->create('org_dept', function ($t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('name', 64);
            $t->string('path', 512)->nullable();
        });
        DB::connection(self::CONN)->table('org_dept')->insert([
            ['id' => 1, 'parent_id' => null, 'name' => '根', 'path' => '/1/'],
            ['id' => 2, 'parent_id' => 1, 'name' => '技术部', 'path' => '/1/2/'],
            ['id' => 3, 'parent_id' => 2, 'name' => '后端组', 'path' => '/1/2/3/'],
            ['id' => 4, 'parent_id' => 1, 'name' => '财务部', 'path' => '/1/4/'],
        ]);

        $this->scope = new ApprovalDeptScope;
    }

    protected function tearDown(): void
    {
        DB::purge(self::CONN);
        parent::tearDown();
    }

    public function test_expand_ids_includes_self_and_descendants(): void
    {
        $this->assertSame(['2', '3'], $this->scope->expandIds(self::CONN, ['2']));
    }

    public function test_eq_with_subdepts_matches_child_department(): void
    {
        $rule = $this->scope->applyToRule(self::CONN, [
            'fieldType' => 'department_picker',
            'operator' => 'eq',
            'value' => '2',
            'includeSubDepts' => true,
        ]);

        $this->assertSame('in', $rule['operator']);
        $this->assertTrue($this->hit(['id' => '3', 'name' => '后端组'], $rule));
        $this->assertFalse($this->hit(['id' => '4', 'name' => '财务部'], $rule));
    }

    public function test_contains_all_with_subdepts_hits_each_selected_tree(): void
    {
        $rule = $this->scope->applyToRule(self::CONN, [
            'fieldType' => 'department_multi',
            'operator' => 'containsAll',
            'value' => '2,4',
            'includeSubDepts' => true,
        ]);

        $this->assertTrue($this->hit([
            ['id' => '3', 'name' => '后端组'],
            ['id' => '4', 'name' => '财务部'],
        ], $rule));
        $this->assertFalse($this->hit([
            ['id' => '3', 'name' => '后端组'],
        ], $rule));
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function hit(mixed $actual, array $rule): bool
    {
        $values = ApprovalFormValues::of(
            ['field_1' => $actual],
            '{"codes":{"f1":"field_1"},"subforms":{}}'
        );
        $branch = (new ConditionEvaluator)->matchBranch([
            'id' => 'c1',
            'type' => 'condition',
            'branches' => [
                [
                    'id' => 'b1',
                    'priority' => 1,
                    'condition' => [
                        'logic' => 'all',
                        'rules' => [array_merge($rule, [
                            'id' => 'r1',
                            'fieldId' => 'f1',
                        ])],
                    ],
                ],
                ['id' => 'b_default', 'priority' => 99, 'isDefault' => true],
            ],
        ], $values);

        return ($branch['branch']['id'] ?? '') === 'b1';
    }
}
