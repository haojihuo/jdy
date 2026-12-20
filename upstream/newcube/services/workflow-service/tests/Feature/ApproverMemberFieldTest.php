<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalFormValues;
use App\Domain\Workflow\Runtime\ApproverResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 成员字段做审批人：字段里存的是 iam_user.id，要换算成平台 user_id。
 *
 * 成员数据取自一次真实错派：坤坤儿的 iam id 213 恰好等于孙若曦的平台 user_id 213，
 * 「先当平台 id 认」的猜法会把坤坤儿的待办派给孙若曦。
 */
class ApproverMemberFieldTest extends TestCase
{
    private const CONN = 'approver_member_field_test';

    private const FIELD_ID = 'field_approvers';

    private ApproverResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.connections.'.self::CONN, [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge(self::CONN);

        Schema::connection(self::CONN)->create('iam_user', function ($t): void {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('display_name', 64);
            $t->softDeletes();
        });
        DB::connection(self::CONN)->table('iam_user')->insert([
            ['id' => 1, 'user_id' => 4, 'display_name' => '叶子'],
            ['id' => 204, 'user_id' => 207, 'display_name' => '常悦'],
            ['id' => 207, 'user_id' => 210, 'display_name' => '韩杰'],
            ['id' => 210, 'user_id' => 213, 'display_name' => '孙若曦'],
            ['id' => 213, 'user_id' => 3, 'display_name' => '坤坤儿'],
        ]);

        $this->resolver = new ApproverResolver;
    }

    protected function tearDown(): void
    {
        DB::purge(self::CONN);
        parent::tearDown();
    }

    public function test_member_ids_are_read_as_iam_ids_even_when_they_collide_with_platform_ids(): void
    {
        $ids = $this->resolve([
            ['id' => '213', 'name' => '坤坤儿'],
            ['id' => '204', 'name' => '常悦'],
            ['id' => '1', 'name' => '叶子'],
        ]);

        // 顺序即依次审批的轮转顺序，不能被换算打乱
        $this->assertSame([3, 207, 4], $ids);
    }

    public function test_single_member_value_is_converted_the_same_way(): void
    {
        $this->assertSame([210], $this->resolve(['id' => '207', 'name' => '韩杰']));
    }

    public function test_explicit_platform_user_id_is_trusted_as_is(): void
    {
        $this->assertSame([213], $this->resolve([['id' => '210', 'user_id' => 213, 'name' => '孙若曦']]));
    }

    public function test_bare_ids_are_treated_as_iam_ids(): void
    {
        $this->assertSame([3, 4], $this->resolve([213, '1']));
    }

    public function test_id_missing_from_org_table_is_kept_for_legacy_data(): void
    {
        $this->assertSame([3, 999], $this->resolve([['id' => '213'], ['id' => '999']]));
    }

    public function test_same_person_selected_twice_gets_one_task(): void
    {
        $this->assertSame([3], $this->resolve([['id' => '213'], ['id' => 213]]));
    }

    public function test_empty_field_resolves_to_nobody(): void
    {
        $this->assertSame([], $this->resolve([]));
        $this->assertSame([], $this->resolve(''));
    }

    private function resolve(mixed $fieldValue): array
    {
        return $this->resolver->resolve(
            ['mode' => 'memberField', 'memberFieldId' => self::FIELD_ID],
            0,
            ApprovalFormValues::of(
                ['approvers' => $fieldValue],
                json_encode(['codes' => [self::FIELD_ID => 'approvers']])
            ),
            self::CONN
        );
    }
}
