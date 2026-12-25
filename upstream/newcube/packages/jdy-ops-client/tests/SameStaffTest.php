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

    public function test_file_missing_or_bad_falls_back_to_user_id(): void
    {
        SameStaff::useMapFile('/nonexistent/staff-map.json');
        $this->assertTrue(SameStaff::same(5, 5));
        $this->assertFalse(SameStaff::same(5, 7));
        $f = tempnam(sys_get_temp_dir(), 'map');
        file_put_contents($f, 'not json');
        SameStaff::useMapFile($f);
        $this->assertFalse(SameStaff::same(5, 7));
        file_put_contents($f, json_encode(['v' => 1, 'users' => ['5' => 3, '7' => 3]]));
        touch($f, time() + 5);
        SameStaff::useMapFile($f);
        $this->assertTrue(SameStaff::same(5, 7));
        @unlink($f);
    }
}
