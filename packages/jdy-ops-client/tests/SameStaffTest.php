<?php

namespace Jdy2\OpsClient\Tests;

use Jdy2\OpsClient\SameStaff;
use PHPUnit\Framework\TestCase;

/** 宿主服务里跑：vendor/bin/phpunit ../packages/jdy-ops-client/tests（或复制进宿主 tests/Unit） */
class SameStaffTest extends TestCase
{
    protected function tearDown(): void
    {
        SameStaff::useMapFile(null);
    }

    public function test_user_ids_and_map(): void
    {
        SameStaff::useMap(['5' => 3, 7 => 3, 9 => 4, 'x' => 1, 11 => 0]);
        $this->assertTrue(SameStaff::same(5, 5));
        $this->assertTrue(SameStaff::same(5, 7), '同一员工换过关联账号');
        $this->assertFalse(SameStaff::same(5, 9));
        $this->assertFalse(SameStaff::same(0, 0));
        $this->assertFalse(SameStaff::same(-1, -1));
        $this->assertSame(3, SameStaff::staffOf(7));
        $this->assertNull(SameStaff::staffOf(11));
        $this->assertNull(SameStaff::staffOf(12));
        $this->assertTrue(SameStaff::sameStaffIds(3, 3));
        $this->assertFalse(SameStaff::sameStaffIds(null, null));
        $this->assertFalse(SameStaff::sameStaffIds(0, 0));
    }

    public function test_file_missing_or_bad_is_unavailable(): void
    {
        SameStaff::useMapFile('/nonexistent/staff-map.json');
        $this->assertTrue(SameStaff::same(5, 5));
        $this->assertFalse(SameStaff::same(5, 7));
        $this->assertSame(SameStaff::UNAVAILABLE, SameStaff::pair(5, 7), '没有映射：拒绝，不退回按账号比');
        $this->assertSame(SameStaff::UNAVAILABLE, SameStaff::problem(5));
        $f = tempnam(sys_get_temp_dir(), 'map');
        file_put_contents($f, 'not json');
        SameStaff::useMapFile($f);
        $this->assertFalse(SameStaff::same(5, 7));
        $this->assertSame(SameStaff::UNAVAILABLE, SameStaff::pair(5, 7));
        file_put_contents($f, json_encode(['v' => 1, 'users' => ['5' => 3, '7' => 3]]));
        touch($f, time() + 5);
        SameStaff::useMapFile($f);
        $this->assertTrue(SameStaff::same(5, 7));
        @unlink($f);
    }

    public function test_pair_refuses_unknown_people(): void
    {
        SameStaff::useMap([1 => 1, 2 => 2, 3 => 1, 4 => 4], [4]);
        $this->assertNull(SameStaff::pair(1, 2));
        $this->assertSame(SameStaff::SAME, SameStaff::pair(1, 1));
        $this->assertSame(SameStaff::SAME, SameStaff::pair(1, 3));
        $this->assertSame(SameStaff::NOT_STAFF, SameStaff::pair(1, 9));
        $this->assertSame(SameStaff::NOT_STAFF, SameStaff::pair(1, 0));
        $this->assertSame(SameStaff::REQUESTER_NOT_STAFF, SameStaff::pair(9, 1));
        $this->assertSame(SameStaff::REQUESTER_NOT_STAFF, SameStaff::pair(0, 1));
        $this->assertNull(SameStaff::pair(9, 1, true), '客户、服务商、系统发起的只查审核人');
        $this->assertSame(SameStaff::SAME, SameStaff::pair(3, 1, true));
        $this->assertSame(SameStaff::STAFF_OFF, SameStaff::pair(1, 4), '停用的员工不能审');
        $this->assertNull(SameStaff::pair(4, 1), '发起人后来停用，单子照常能审');
        $this->assertSame('该账号没有登记为平台员工，不能审核，请联系平台超管在员工管理里登记', SameStaff::message(SameStaff::NOT_STAFF));
        $this->assertStringContainsString('不能发起', SameStaff::message(SameStaff::NOT_STAFF, true));
    }

    /** 同一个自然人登记成两位员工（证件摘要相同）也算同一人；没登记证件的不能发起、不能审 */
    public function test_people(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'map');
        file_put_contents($f, json_encode(['v' => 1, 'at' => date(DATE_ATOM), 'users' => ['1' => 1, '2' => 2, '3' => 3, '4' => 4],
            'people' => ['1' => 'p1aaaaaaaaaa', '2' => 'p1aaaaaaaaaa', '3' => 'p3cccccccccc', '9' => 'p9zzzzzzzzzz', '4' => 'bad!x']]));
        SameStaff::useMapFile($f);
        $this->assertTrue(SameStaff::same(1, 2), '两位员工、一个人');
        $this->assertSame(SameStaff::SAME, SameStaff::pair(1, 2));
        $this->assertSame(SameStaff::SAME, SameStaff::pair(1, 2, true), '外部发起时认得出也拒绝');
        $this->assertNull(SameStaff::pair(1, 3));
        $this->assertSame(SameStaff::NO_IDENTITY, SameStaff::pair(1, 4), '审核人没登记证件');
        $this->assertSame(SameStaff::NO_IDENTITY, SameStaff::problem(4));
        $this->assertSame(SameStaff::REQUESTER_NO_IDENTITY, SameStaff::pair(4, 1));
        $this->assertNull(SameStaff::pair(4, 1, true), '外部发起只查审核人');
        $this->assertNull(SameStaff::personOf(9), '不是员工的摘要不认');
        $this->assertStringContainsString('另一位平台超管', SameStaff::message(SameStaff::NO_IDENTITY));
        @unlink($f);
        SameStaff::useMap([1 => 1, 2 => 2]);
        $this->assertNull(SameStaff::pair(1, 2), '测试注入：缺省每位员工各是一个人');
        SameStaff::useMap([1 => 1, 2 => 2], [], [1 => 'same-person-x', 2 => 'same-person-x']);
        $this->assertSame(SameStaff::SAME, SameStaff::pair(1, 2));
        SameStaff::useMap([1 => 1, 2 => 2], [], [1 => 'same-person-x']);
        $this->assertSame(SameStaff::NO_IDENTITY, SameStaff::pair(1, 2));
    }

    /** R18 第二包补丁：换下来的证件也算这个人的——旧证件转登记给别的账号，两人仍然认作同一个人 */
    public function test_past_identities(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'map');
        file_put_contents($f, json_encode(['v' => 1, 'at' => date(DATE_ATOM), 'users' => ['7' => 7, '8' => 8, '5' => 5],
            'people' => ['7' => 'n2bbbbbbbbbb', '8' => 'n1aaaaaaaaaa', '5' => 'n5eeeeeeeeee'],
            'past' => ['7' => ['n1aaaaaaaaaa', 'bad!x'], '9' => ['n5eeeeeeeeee'], '5' => 'not-a-list']]));
        SameStaff::useMapFile($f);
        $this->assertSame(SameStaff::SAME, SameStaff::pair(7, 8), '8 现在用的是 7 换下来的证件');
        $this->assertSame(SameStaff::SAME, SameStaff::pair(8, 7));
        $this->assertNull(SameStaff::pair(7, 5), '换过证件不影响和别人凑两人');
        $this->assertSame(['n2bbbbbbbbbb', 'n1aaaaaaaaaa'], SameStaff::personKeys(7), '坏的摘要丢掉');
        $this->assertSame(['n5eeeeeeeeee'], SameStaff::personKeys(5), '不是员工的 past、格式不对的 past 都不认');
        @unlink($f);
        SameStaff::useMap([7 => 7, 8 => 8], [], [7 => 'n2', 8 => 'n1'], [7 => ['n1']]);
        $this->assertSame(SameStaff::SAME, SameStaff::pair(7, 8));
        SameStaff::useMap([7 => 7, 8 => 8], [], [7 => 'n2', 8 => 'n1']);
        $this->assertNull(SameStaff::pair(7, 8), '没有 past（旧格式）时只比现在的证件');
    }

    public function test_stale_map_is_unavailable(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'map');
        $write = static function (int $at, int $mtime) use ($f): void {
            file_put_contents($f, json_encode(['v' => 1, 'at' => date(DATE_ATOM, $at), 'users' => ['1' => 1, '2' => 2], 'off' => [], 'people' => ['1' => 'aaaaaaaaaaaa', '2' => 'bbbbbbbbbbbb']]));
            touch($f, $mtime);
            SameStaff::useMapFile($f);
        };
        $now = time();
        $write($now - SameStaff::MAX_AGE + 60, $now);
        $this->assertNull(SameStaff::pair(1, 2));
        foreach ([[$now - SameStaff::MAX_AGE - 60, $now], [$now, $now - SameStaff::MAX_AGE - 60], [$now + 3600, $now + 3600]] as [$at, $mtime]) {
            $write($at, $mtime);
            $this->assertSame(SameStaff::UNAVAILABLE, SameStaff::pair(1, 2));
        }
        @unlink($f);
    }
}
