<?php

namespace Tests\Feature;

use App\Rbac\Identity;
use App\Rbac\StaffMap;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * R18 / S13-2：两人审核按「人」判断。
 *   - 平台超管缺省不再自动登记成员工（全平台没有在职超管时例外，免得锁死）。
 *   - 员工档的证件由一位超管提交、另一位超管复核才写入；同一个证件不能登记在两位没离职的员工名下。
 *   - 角色变更等复核：任一方没登记证件就不能通过；证件相同（同一个人的两个账号）不能凑成两个人。
 */
class R18PersonReviewTest extends TestCase
{
    /** 合法的 18 位身份证号（校验位按国标算） */
    private static function idCard(string $first17): string
    {
        $w = [7, 9, 10, 5, 8, 4, 2, 1, 6, 3, 7, 9, 10, 5, 8, 4, 2];
        $sum = 0;
        for ($i = 0; $i < 17; $i++) {
            $sum += (int) $first17[$i] * $w[$i];
        }

        return $first17.'10X98765432'[$sum % 11];
    }

    private function super(int $uid, bool|string $identity = true): int
    {
        return $this->makeStaff($uid, ['super_admin'], 'active', true, $identity);
    }

    public function test_super_admins_are_not_auto_enrolled_unless_none_exists(): void
    {
        config(['ops.auto_enroll_super' => false]);
        // 全平台没有在职超管：第一位来访的平台超管仍登记（不锁死），但没有证件
        $this->getJson('/api/v1/ops/me', $this->gw(1, 'super_admin'))->assertOk()->assertJsonPath('data.is_staff', true);
        $this->assertSame('auto', DB::table('ops_staff')->where('linked_user_id', 1)->value('enrolled_via'));
        $this->assertNull(DB::table('ops_staff')->where('linked_user_id', 1)->value('identity_digest'));
        // 已有在职超管：别的平台超管来访（任何接口）都不再自动登记
        $this->getJson('/api/v1/ops/me', $this->gw(2, 'super_admin'))->assertOk()->assertJsonPath('data.is_staff', false);
        $this->getJson('/api/v1/ops/roles/changes', $this->gw(2, 'super_admin'))->assertStatus(403)->assertJsonPath('code', 'OPS_NOT_STAFF');
        $this->getJson('/api/v1/internal/ops/staff/resolve?user_id=2&company_id=1&role=super_admin', ['X-Ops-Gateway-Token' => 'test-ops-gateway'])
            ->assertOk()->assertJsonPath('data.is_staff', false);
        $this->assertFalse(DB::table('ops_staff')->where('linked_user_id', 2)->exists());
        // 打开开关回到旧行为
        config(['ops.auto_enroll_super' => true]);
        $this->getJson('/api/v1/ops/me', $this->gw(2, 'super_admin'))->assertOk()->assertJsonPath('data.is_staff', true);
    }

    public function test_identity_is_registered_by_two_other_supers(): void
    {
        $this->super(10);
        $this->super(11);
        $target = $this->makeStaff(12, [], 'active', false, false);
        $num = self::idCard('11010519491231002');
        $u = "/api/v1/ops/staff/{$target}/identity";
        $tokens = [];
        $h = function (int $uid) use (&$tokens): array { // 同一个 30 秒里一个验证码只能用一次：凭证按人缓存
            return $this->gw($uid, 'super_admin') + ($tokens[$uid] ??= $this->stepUp($uid, 'super_admin'));
        };
        // 不带凭证、证件号不对、给自己登记
        $this->postJson($u, ['id_type' => 'id_card', 'id_number' => $num], $this->gw(10, 'super_admin'))->assertStatus(428);
        $this->postJson($u, ['id_type' => 'id_card', 'id_number' => substr($num, 0, 17).'0'], $h(10))->assertStatus(422);
        $self = (int) DB::table('ops_staff')->where('linked_user_id', 10)->value('id');
        $this->postJson("/api/v1/ops/staff/{$self}/identity", ['id_type' => 'id_card', 'id_number' => $num], $h(10))->assertStatus(409)->assertJsonPath('code', 'SELF_FORBIDDEN');
        $id = $this->postJson($u, ['id_type' => 'id_card', 'id_number' => $num, 'note' => '当面核对'], $h(10))->assertStatus(201)->json('data.id');
        $this->assertStringNotContainsString(substr($num, 0, 14), (string) DB::table('ops_role_changes')->where('id', $id)->value('payload'), '库里不存原号');
        $this->postJson("/api/v1/ops/roles/changes/{$id}/approve", [], $h(10))->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->assertNull(DB::table('ops_staff')->where('id', $target)->value('identity_digest'));
        $this->postJson("/api/v1/ops/roles/changes/{$id}/approve", [], $h(11))->assertOk()->assertJsonPath('data.status', 'approved');
        $row = DB::table('ops_staff')->where('id', $target)->first();
        $this->assertSame(Identity::make('id_card', $num)['digest'], $row->identity_digest);
        $this->assertSame(['身份证 ****'.substr($num, -4), 'review', $id], [$row->identity_hint, $row->identity_via, (int) $row->identity_change_id]);
        $this->getJson("/api/v1/ops/staff/{$target}", $this->gw(10, 'super_admin'))->assertJsonPath('data.identity.registered', true);
        // 对照表里有这个人
        $this->assertSame(Identity::personKey($row->identity_digest), StaffMap::build()['people']['12']);
        // 同一个人的另一个账号：同一张证件不能再登记给另一位员工
        $twin = $this->makeStaff(13, [], 'active', false, false);
        $this->postJson("/api/v1/ops/staff/{$twin}/identity", ['id_type' => 'id_card', 'id_number' => $num], $h(10))->assertStatus(409)->assertJsonPath('code', 'IDENTITY_TAKEN');
    }

    public function test_reviews_compare_people_not_accounts(): void
    {
        $person = hash('sha256', 'zhang-san');
        $this->super(20, $person);
        $twin = $this->super(21, $person); // 同一个人被登记成了两位员工
        $this->super(22, false);           // 没登记证件
        $this->super(23);
        $target = $this->makeStaff(30);
        $tokens = [];
        $h = function (int $uid) use (&$tokens): array { // 同一个 30 秒里一个验证码只能用一次：凭证按人缓存
            return $this->gw($uid, 'super_admin') + ($tokens[$uid] ??= $this->stepUp($uid, 'super_admin'));
        };
        $id = $this->postJson("/api/v1/ops/staff/{$target}/roles", ['role_ids' => [$this->roleId('auditor')]], $h(20))->assertStatus(201)->json('data.id');
        $this->postJson("/api/v1/ops/roles/changes/{$id}/approve", [], $h(21))->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->postJson("/api/v1/ops/roles/changes/{$id}/approve", [], $h(22))->assertStatus(409)->assertJsonPath('code', 'STAFF_IDENTITY_MISSING');
        $this->assertSame('pending', DB::table('ops_role_changes')->where('id', $id)->value('status'));
        // 提交人没登记证件
        $id2 = $this->postJson('/api/v1/ops/roles', ['name' => '临时角色', 'permissions' => ['ops:system:staff:view']], $h(22))->assertStatus(201)->json('data.id');
        $this->postJson("/api/v1/ops/roles/changes/{$id2}/approve", [], $h(23))->assertStatus(409)->assertJsonPath('code', 'REQUESTER_IDENTITY_MISSING');
        $this->postJson("/api/v1/ops/roles/changes/{$id2}/reject", ['reason' => '提交人没登记证件'], $h(23))->assertOk();
        // 两个不同的人照常
        $this->postJson("/api/v1/ops/roles/changes/{$id}/approve", [], $h(23))->assertOk()->assertJsonPath('data.status', 'approved');
        // 同一个人的两位员工：一位提交登记证件、另一位复核，也不行
        $t2 = $this->makeStaff(31, [], 'active', false, false);
        $c = $this->postJson("/api/v1/ops/staff/{$t2}/identity", ['id_type' => 'passport', 'id_number' => 'E12345678'], $h(20))->assertStatus(201)->json('data.id');
        $this->postJson("/api/v1/ops/roles/changes/{$c}/approve", [], $h(21))->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->assertSame($twin, (int) DB::table('ops_staff')->where('linked_user_id', 21)->value('id'));
    }

    /**
     * R18 第二包补丁（RT1 补测）：X 换了证件以后，换下来的旧证件不能再登记给别的员工；
     * 就算库里已经有这种数据（上线前登记的），对照表和 ops 自己的复核也把两人认作同一个人。正常换证件照常。
     */
    public function test_retired_identity_cannot_move_to_another_account(): void
    {
        $this->super(50);
        $this->super(51);
        $x = $this->makeStaff(52, [], 'active', true, false);
        $y = $this->makeStaff(53, [], 'active', true, false);
        $n1 = self::idCard('11010519700101001');
        $n2 = self::idCard('11010519700101002');
        $tokens = [];
        $h = function (int $uid) use (&$tokens): array {
            return $this->gw($uid, 'super_admin') + ($tokens[$uid] ??= $this->stepUp($uid, 'super_admin'));
        };
        $reg = function (int $staff, string $num) use ($h) {
            $r = $this->postJson("/api/v1/ops/staff/{$staff}/identity", ['id_type' => 'id_card', 'id_number' => $num], $h(50));
            if ($r->status() !== 201) {
                return $r;
            }

            return $this->postJson('/api/v1/ops/roles/changes/'.$r->json('data.id').'/approve', [], $h(51));
        };
        $reg($x, $n1)->assertOk();
        $reg($x, $n2)->assertOk(); // 正常换证件
        $this->assertSame(Identity::make('id_card', $n2)['digest'], DB::table('ops_staff')->where('id', $x)->value('identity_digest'));
        $this->assertSame([Identity::make('id_card', $n1)['digest']], Identity::pastDigests($x));
        $map = StaffMap::build();
        $this->assertSame([Identity::personKey(Identity::make('id_card', $n1)['digest'])], $map['past']['52']);
        // 旧证件转给 Y：提交时就拒绝
        $reg($y, $n1)->assertStatus(409)->assertJsonPath('code', 'IDENTITY_TAKEN')->assertJsonPath('data.retired', true);
        $this->assertNull(DB::table('ops_staff')->where('id', $y)->value('identity_digest'));
        // 换回自己以前的证件可以
        $reg($x, $n1)->assertOk();
        // 库里已经有这种数据（上线前转登记的）：Y 直接持有 X 换下来的证件，Y 复核 X 提交的单子 → 同一个人
        DB::table('ops_staff')->where('id', $y)->update(['identity_digest' => Identity::make('id_card', $n2)['digest']]);
        DB::table('ops_staff_roles')->insert(['staff_id' => $x, 'role_id' => $this->roleId('super_admin'), 'granted_by' => null, 'created_at' => now()]);
        DB::table('ops_staff_roles')->insert(['staff_id' => $y, 'role_id' => $this->roleId('super_admin'), 'granted_by' => null, 'created_at' => now()]);
        $t = $this->makeStaff(54);
        $id = $this->postJson("/api/v1/ops/staff/{$t}/roles", ['role_ids' => [$this->roleId('auditor')]], $h(52))->assertStatus(201)->json('data.id');
        $this->postJson("/api/v1/ops/roles/changes/{$id}/approve", [], $h(53))->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->assertSame([], array_diff(Identity::pastDigests($x), [Identity::make('id_card', $n1)['digest'], Identity::make('id_card', $n2)['digest']]));
        $this->postJson("/api/v1/ops/roles/changes/{$id}/approve", [], $h(51))->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_bootstrap_command(): void
    {
        $a = $this->super(40, false);
        $num = self::idCard('11010519800101123');
        $this->artisan('ops:staff-identity', ['staff' => $a, '--by' => '运维甲'])->expectsQuestion('证件号（不回显）', $num)->assertSuccessful();
        $this->assertSame('cli', DB::table('ops_staff')->where('id', $a)->value('identity_via'));
        $this->artisan('ops:staff-identity', ['staff' => $a, '--by' => '运维甲'])->assertFailed(); // 已登记的不能用命令改
        $b = $this->super(41, false);
        $this->artisan('ops:staff-identity', ['staff' => $b, '--by' => '运维甲'])->expectsQuestion('证件号（不回显）', $num)->assertFailed(); // 同一张证件
        $this->artisan('ops:staff-identity', ['staff' => $b])->assertFailed(); // 没写执行人
        $this->artisan('ops:staff-identity', ['staff' => $b, '--by' => '运维甲'])->expectsQuestion('证件号（不回显）', self::idCard('11010519800101124'))->assertSuccessful();
        // 已经有两位登记了证件的超管：命令不再用，走员工管理
        $c = $this->super(42, false);
        $this->artisan('ops:staff-identity', ['staff' => $c, '--by' => '运维甲'])->assertFailed();
    }
}
