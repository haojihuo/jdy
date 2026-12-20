<?php

namespace Tests\Concurrency;

use Illuminate\Support\Facades\DB;
use Tests\Modules\Core\CoreTestCase;

/** 平台两个人同时改同一份配置：只有一个保存成功，另一个得到明确提示 */
final class AdminRaceTest extends CoreTestCase
{
    use RacesOnMysql;

    /** K1：等级带前置版本 */
    public function test_tier_expect_version_lets_one_through(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $v = (int) DB::table('pt_tiers')->where('code', 'CORE')->value('version');
            $edit = fn (int $uid) => [fn () => $this->putJson('/api/v1/partner/admin/tiers/CORE', ['description' => 'r'.$i.'-'.$uid, 'expect_version' => $v], $this->admin($uid))->status()];
            $res = $this->raceAll([$edit(900), $edit(901), $edit(902)]);
            sort($res);
            $this->assertSame(['200', '409', '409'], $res);
            $this->assertSame($v + 1, (int) DB::table('pt_tiers')->where('code', 'CORE')->value('version'));
        }
    }

    /** C1：发信邮箱第一次填写和再次修改 */
    public function test_launch_mail_saved_by_two_people(): void
    {
        for ($v = 0; $v < 4; $v++) {
            $save = fn (int $uid) => [fn () => $this->putJson('/api/v1/launch/MAIL', ['version' => $v, 'values' => ['host' => 'smtp.example.com', 'port' => '465',
                'username' => 'notice@example.com', 'password' => 'abcdefghijklmnop', 'from_address' => 'notice@example.com', 'from_name' => '通知'.$uid]], $this->admin($uid))->status()];
            $res = $this->raceAll([$save(900), $save(901), $save(902)]);
            sort($res);
            $this->assertSame(['200', '409', '409'], $res);
            $this->assertSame($v + 1, DB::table('launch_config_revisions')->where('item', 'MAIL')->count());
        }
    }
}
