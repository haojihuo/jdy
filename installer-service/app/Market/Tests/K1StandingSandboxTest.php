<?php

namespace App\Market\Tests;

use App\Market\Services\ReviewSandbox;
use App\Support\InstallerException;
use Jdy2\TenantKit\Portable\PortablePackage;

/**
 * K1：配了常驻审核沙箱（MARKET_REVIEW_SANDBOX_COMPANY_ID）时，smoke_install / upgrade_drill 不自建沙箱、直接用它（用完不销毁）；
 * 它仍须是登记在册的沙箱企业（fail-closed）；调用方显式给的 sandbox_company_id 优先。
 */
final class K1StandingSandboxTest extends MarketTestBase
{
    public function test_standing_review_sandbox_is_used_and_kept(): void
    {
        config(['installer_market.review_sandbox.standing_company_id' => self::SBX, 'installer_market.review_sandbox.origin_company_id' => 1]);
        $sb = app(ReviewSandbox::class);
        $this->assertSame([self::SBX, false], $sb->acquire([], 1));
        $this->assertNull($sb->release(self::SBX, false, false));
        $this->assertSame([], $this->sandboxes->destroyed, '常驻沙箱不销毁');

        $this->sandboxes->registered[901] = true;
        $this->assertSame([901, false], $sb->acquire(['sandbox_company_id' => 901], 2), '显式给的优先');

        [$unsigned] = $this->release();
        $t = $this->run_('smoke_install', 0, ['package_sha256' => $unsigned]);
        $this->assertSame('SUCCEEDED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $d = $this->market->ofType('smoke.done')[0]['data'];
        $this->assertTrue($d['passed'], json_encode($d, JSON_UNESCAPED_UNICODE));
        $this->assertSame(self::SBX, $d['sandbox_company_id']);
        $this->assertFalse($d['sandbox_destroyed']);
        $this->assertSame(9000, $this->sandboxes->next, '没有自建');
    }

    public function test_standing_sandbox_must_be_registered(): void
    {
        config(['installer_market.review_sandbox.standing_company_id' => self::TGT]);
        $this->expectException(InstallerException::class);
        app(ReviewSandbox::class)->acquire([], 1);
    }

    /** 只有一个角色的包：试装里角色绑沙箱的系统操作人（真实成员），回环时同样认回；多角色 / 没给企业仍是合成成员 */
    public function test_single_role_binds_sandbox_operator(): void
    {
        config(['installer_market.system_operator_id' => 3]);
        $db = $this->tenants->db(self::SBX);
        $db->exec('CREATE TABLE IF NOT EXISTS iam_user (id INTEGER PRIMARY KEY, user_id INTEGER)');
        $db->exec('INSERT INTO iam_user (id, user_id) VALUES (5, 3)');
        $one = new PortablePackage(['package' => ['kind' => 'system'], 'roles' => [['key' => 'role:safety', 'name' => '安全员']]]);
        $two = new PortablePackage(['package' => ['kind' => 'system'], 'roles' => [['key' => 'role:a'], ['key' => 'role:b']]]);
        $sb = app(ReviewSandbox::class);

        $this->assertSame(5, $sb->roleBindings($one, self::SBX)['role:safety'][0]['id']);
        $this->assertSame(ReviewSandbox::MEMBER_FLOOR, $sb->roleBindings($one)['role:safety'][0]['id']);
        $this->assertSame([ReviewSandbox::MEMBER_FLOOR, ReviewSandbox::MEMBER_FLOOR + 1], array_map(static fn ($b) => $b[0]['id'], array_values($sb->roleBindings($two, self::SBX))));
    }

    /** G5：docgen 补的默认配置项、市场来源 AI 工具读回形状不同，不算差异；真改了照样报 */
    public function test_round_trip_compare_ignores_install_side_defaults(): void
    {
        $mk = static function (array $cfg, array $tool): PortablePackage {
            $p = new PortablePackage(['package' => ['kind' => 'system']]);
            $p->put('dg:a', 'docgen', 'A', null, ['name' => 'A', 'config' => $cfg]);
            $p->put('tool:t', 'ai_tool', '隐患识别', null, $tool);

            return $p;
        };
        $orig = $mk(['auto' => ['on' => 'approved']], ['key' => 'hazard_recognize', 'definition' => ['inputs' => []]]);
        $same = $mk(['auto' => ['on' => 'approved'], 'require_target_create' => false, 'writebacks' => []], ['key' => 'mkt_hazard_recognize', 'logic' => ['mode' => 'hazard']]);
        $this->assertSame('pass', ReviewSandbox::compare($orig, $same)['status'], json_encode(ReviewSandbox::compare($orig, $same), JSON_UNESCAPED_UNICODE));

        $changed = $mk(['auto' => ['on' => 'approved'], 'require_target_create' => true, 'writebacks' => []], ['key' => 'x']);
        $this->assertSame([['key' => 'dg:a', 'type' => 'docgen', 'op' => 'changed']], ReviewSandbox::compare($orig, $changed)['diffs']);
        $noTool = $mk(['auto' => ['on' => 'approved']], []);
        unset($noTool->objects['tool:t']);
        $this->assertSame('missing', ReviewSandbox::compare($orig, $noTool)['diffs'][0]['op']);
    }
}
