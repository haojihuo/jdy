<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalFormValues;
use App\Domain\Workflow\Runtime\ApproverResolver;
use App\Domain\Workflow\Runtime\DeptLeaderResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 部门负责人解析：组织结构为 根(1) → 技术(2) → 后端(3)，发起人在后端组。
 *
 * 负责人：后端组 = 102 / 103（另有已离职的 106），技术部 = 104，根 = 105。
 */
class DeptLeaderResolverTest extends TestCase
{
    private const CONN = 'dept_leader_test';

    private DeptLeaderResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.connections.'.self::CONN, [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge(self::CONN);

        $this->createOrgSchema();
        $this->seedOrg();

        $this->resolver = new DeptLeaderResolver;
    }

    protected function tearDown(): void
    {
        DB::purge(self::CONN);
        parent::tearDown();
    }

    public function test_level_1_returns_all_active_heads_of_own_department(): void
    {
        // 后端组有两个负责人，离职的 106 不参与
        $this->assertSame([102, 103], $this->resolver->resolve(101, 1, self::CONN));
    }

    public function test_level_2_walks_up_to_parent_department(): void
    {
        $this->assertSame([104], $this->resolver->resolve(101, 2, self::CONN));
    }

    public function test_level_3_reaches_root_department(): void
    {
        $this->assertSame([105], $this->resolver->resolve(101, 3, self::CONN));
    }

    public function test_level_beyond_root_stops_at_top_department(): void
    {
        $this->assertSame([105], $this->resolver->resolve(101, 9, self::CONN));
    }

    public function test_falls_back_to_parent_id_when_path_missing(): void
    {
        // 历史数据没有物化路径时，按 parent_id 逐级追溯
        DB::connection(self::CONN)->table('org_dept')->update(['path' => null]);

        $this->assertSame([104], $this->resolver->resolve(101, 2, self::CONN));
    }

    public function test_department_without_head_resolves_to_empty(): void
    {
        DB::connection(self::CONN)->table('org_user_dept')->where('dept_id', 2)->delete();

        $this->assertSame([], $this->resolver->resolve(101, 2, self::CONN));
    }

    public function test_unknown_initiator_resolves_to_empty(): void
    {
        $this->assertSame([], $this->resolver->resolve(999, 1, self::CONN));
    }

    public function test_member_without_department_resolves_to_empty(): void
    {
        DB::connection(self::CONN)->table('iam_user')->where('id', 1)->update(['primary_dept_id' => null]);
        DB::connection(self::CONN)->table('org_user_dept')->where('iam_user_id', 1)->delete();

        $this->assertSame([], $this->resolver->resolve(101, 1, self::CONN));
    }

    public function test_primary_department_falls_back_to_membership_table(): void
    {
        DB::connection(self::CONN)->table('iam_user')->where('id', 1)->update(['primary_dept_id' => null]);

        $this->assertSame([102, 103], $this->resolver->resolve(101, 1, self::CONN));
    }

    public function test_missing_org_tables_resolve_to_empty(): void
    {
        Schema::connection(self::CONN)->drop('org_user_dept');

        $this->assertSame([], $this->resolver->resolve(101, 1, self::CONN));
    }

    public function test_approver_resolver_dispatches_dept_leader_mode(): void
    {
        $approvers = new ApproverResolver;

        $ids = $approvers->resolve(
            ['mode' => 'deptLeader', 'deptLeaderLevel' => 2],
            101,
            ApprovalFormValues::of([], ''),
            self::CONN
        );

        $this->assertSame([104], $ids);
    }

    private function createOrgSchema(): void
    {
        $schema = Schema::connection(self::CONN);

        $schema->create('org_dept', function ($t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('company_id')->default(1);
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('name', 64);
            $t->string('path', 512)->nullable();
            $t->unsignedTinyInteger('depth')->default(0);
        });

        $schema->create('iam_user', function ($t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('company_id')->default(1);
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('display_name', 64);
            $t->unsignedBigInteger('primary_dept_id')->nullable();
            $t->unsignedTinyInteger('employment_status')->default(1);
            $t->softDeletes();
        });

        $schema->create('org_user_dept', function ($t): void {
            $t->increments('id');
            $t->unsignedBigInteger('company_id')->default(1);
            $t->unsignedBigInteger('iam_user_id');
            $t->unsignedBigInteger('dept_id');
            $t->boolean('is_primary')->default(false);
            $t->boolean('is_dept_head')->default(false);
        });
    }

    private function seedOrg(): void
    {
        DB::connection(self::CONN)->table('org_dept')->insert([
            ['id' => 1, 'parent_id' => null, 'name' => '根', 'path' => '/1/', 'depth' => 0],
            ['id' => 2, 'parent_id' => 1, 'name' => '技术部', 'path' => '/1/2/', 'depth' => 1],
            ['id' => 3, 'parent_id' => 2, 'name' => '后端组', 'path' => '/1/2/3/', 'depth' => 2],
        ]);

        DB::connection(self::CONN)->table('iam_user')->insert([
            ['id' => 1, 'user_id' => 101, 'display_name' => '发起人', 'primary_dept_id' => 3, 'employment_status' => 1],
            ['id' => 2, 'user_id' => 102, 'display_name' => '后端负责人A', 'primary_dept_id' => 3, 'employment_status' => 1],
            ['id' => 3, 'user_id' => 103, 'display_name' => '后端负责人B', 'primary_dept_id' => 3, 'employment_status' => 1],
            ['id' => 4, 'user_id' => 104, 'display_name' => '技术总监', 'primary_dept_id' => 2, 'employment_status' => 1],
            ['id' => 5, 'user_id' => 105, 'display_name' => '老板', 'primary_dept_id' => 1, 'employment_status' => 1],
            ['id' => 6, 'user_id' => 106, 'display_name' => '已离职负责人', 'primary_dept_id' => 3, 'employment_status' => 2],
        ]);

        DB::connection(self::CONN)->table('org_user_dept')->insert([
            ['iam_user_id' => 1, 'dept_id' => 3, 'is_primary' => true, 'is_dept_head' => false],
            ['iam_user_id' => 2, 'dept_id' => 3, 'is_primary' => true, 'is_dept_head' => true],
            ['iam_user_id' => 3, 'dept_id' => 3, 'is_primary' => true, 'is_dept_head' => true],
            ['iam_user_id' => 6, 'dept_id' => 3, 'is_primary' => true, 'is_dept_head' => true],
            ['iam_user_id' => 4, 'dept_id' => 2, 'is_primary' => true, 'is_dept_head' => true],
            ['iam_user_id' => 5, 'dept_id' => 1, 'is_primary' => true, 'is_dept_head' => true],
        ]);
    }
}
