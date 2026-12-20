<?php

namespace App\Market\Tests;

use App\Market\Services\ReviewSandbox;
use App\Market\Support\PackageRepository;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Portable\ExportScope;
use Jdy2\TenantKit\Portable\Portabilizer;
use Jdy2\TenantKit\Tests\Market\Support\MemoryAssets;

/**
 * 总控回环①：系统整包「导出 → 机审 → 签名 → 安装到新企业 → 再导出」逐对象一致；部门占位 → 安装向导绑定本企业部门；
 * 审核沙箱冒烟（G5）与试装走 review 通道。
 */
final class LoopbackTest extends MarketTestBase
{
    public function test_export_sign_install_reexport_round_trip_with_department_binding(): void
    {
        [$unsigned, $signed, $buildId] = $this->release();
        $this->assertNotSame($unsigned, $signed, '签名后是新字节、新 sha');

        $build = $this->market->ofType('build.done')[0]['data'];
        $this->assertSame('OK', $build['status'], json_encode(DB::table('pkg_builds')->value('report_json'), JSON_UNESCAPED_UNICODE));
        $this->assertSame([['key' => 'dept:d1', 'name' => '安全管理部门']], $build['departments'], '部门占位：源部门 41 → dept:d1');
        $this->assertStringNotContainsString('41', json_encode($build['departments']), '源部门 id 不进事件');
        $this->assertSame('ktest', $this->market->ofType('sign.done')[0]['data']['key_id']);

        $v = $this->run_('package_verify', 0, ['package_sha256' => $unsigned, 'build_id' => $buildId]);
        $this->assertTrue($v->result['passed'], json_encode($v->result['detail'] ?? $v->result, JSON_UNESCAPED_UNICODE));

        // 安装向导：待绑定的部门 + 本企业部门
        $pre = $this->postJson('/api/v1/internal/installer/market/precheck', ['company_id' => self::TGT, 'package_sha256' => $signed, 'target' => ['kind' => 'new_system']], $this->h())->assertOk()->json('data');
        $this->assertTrue($pre['ok'], json_encode($pre['items'], JSON_UNESCAPED_UNICODE));
        $this->assertSame('dept:d1', $pre['wizard']['departments'][0]['key']);
        $this->assertSame([501, 502], array_column($pre['wizard']['company_departments'], 'id'));
        $this->assertSame(['new_system', 'into_system'], $pre['wizard']['target_kinds']);

        // 安装到新企业（部门占位绑到本企业 501；一个外企业部门 999 被丢弃）
        $t = $this->installSigned($signed, 5, ['bindings' => $this->bindings() + ['dept:d1' => [501, 999]]]);
        $this->assertSame('SUCCEEDED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('succeeded', $t->result['outcome'], json_encode($t->result['errors'] ?? [], JSON_UNESCAPED_UNICODE));
        $ev = $this->market->ofType('installation.succeeded')[0];
        $this->assertSame((string) $t->result['installation_id'], $ev['installation_id']);
        $this->assertSame(5, $ev['license_id']);
        $sys = $ev['data']['system_ids'][0];
        $this->assertGreaterThan(0, $sys);
        $this->assertNotEmpty($this->market->ofType('installation.created'));
        $msg = array_values($this->ports->rulesOf(self::TGT)->messages)[0];
        $this->assertStringContainsString('d:501', $msg['sendmanids'], json_encode(['todo' => $t->result['todo'] ?? null, 'slots' => app(PackageRepository::class)->read($signed, false)['package']->manifest['department_slots'] ?? null, 'msg' => $msg], JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('d:41', $msg['sendmanids']);
        $this->assertStringNotContainsString('999', $msg['sendmanids']);
        $this->assertStringContainsString('m:8', $msg['sendmanids'], '角色按绑定展开');
        $inst = DB::table('ins_installations')->find((int) $t->result['installation_id']);
        $this->assertSame('ACTIVE', $inst->status);
        $this->assertSame($signed, $inst->package_sha256);

        // 再导出：与上架包逐对象一致（部门在两边都按 publish 规则清空）
        $installed = DB::table('ins_objects')->where('installation_id', $inst->id)->pluck('platform_id', 'object_key')->all();
        $pkg = app(PackageRepository::class)->read($signed, true)['package'];
        $re = (new Portabilizer(new MemoryAssets()))->export($this->read(self::TGT, $sys), ['mode' => ExportScope::PUBLISH, 'previous_keys' => $installed,
            'roles' => [['key' => 'role:director', 'name' => '安全总监', 'members' => [7]], ['key' => 'role:safety', 'name' => '安全员', 'members' => [8]]],
            'package' => $pkg->manifest['package']], $this->ports->registry(new \App\Market\Ports\PortContext(self::TGT, 0, 0))->all())['package'];
        $cmp = ReviewSandbox::compare($pkg, $re);
        $this->assertSame([], $cmp['diffs']);
        $this->assertGreaterThan(10, $cmp['compared']);
        $this->assertSame($pkg->contentHash(), $re->contentHash());

        // 无效 / 用过的安装令牌 → 403
        $this->postJson('/api/v1/internal/installer/market/tasks', ['task_type' => 'install', 'company_id' => self::TGT, 'payload' => ['install_token' => 'tok-used'], 'idempotency_key' => 'x1'], $this->h())->assertStatus(403);
    }

    public function test_smoke_install_in_review_sandbox_and_trial_install_uses_review_lane(): void
    {
        [$unsigned] = $this->release();
        $t = $this->run_('smoke_install', 0, ['package_sha256' => $unsigned, 'sandbox_company_id' => self::SBX]);
        $this->assertSame('SUCCEEDED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('review', $t->lane);
        $d = $this->market->ofType('smoke.done')[0]['data'];
        $this->assertTrue($d['passed'], json_encode($d + ['checks' => $t->result['g6_checks'] ?? null], JSON_UNESCAPED_UNICODE));
        $this->assertSame('pass', $d['g5']['status'], json_encode($d['g5'], JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $this->ports->rulesOf(self::SBX)->messages, '冒烟后撤干净');
        $this->assertSame([], $this->ports->df(self::SBX)->flows);
        $this->assertSame('ROLLED_BACK', DB::table('ins_installations')->where('company_id', self::SBX)->value('status'));

        // 自建沙箱：用完销毁
        $t2 = $this->run_('smoke_install', 0, ['package_sha256' => $unsigned]);
        $this->assertSame('SUCCEEDED', $t2->status, json_encode($t2->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame([9001], $this->sandboxes->destroyed);

        // MS2 试装：install + sandbox=true → review 通道、不要令牌、可装草稿包；消息不启用
        $id = $this->task('install', self::SBX, ['sandbox' => true, 'allow_unsigned' => true, 'package_sha256' => $unsigned, 'bindings' => $this->bindings()]);
        $this->assertSame('review', DB::table('installer_tasks')->where('id', $id)->value('lane'));
        $this->assertSame(self::SBX, (int) DB::table('installer_tasks')->where('id', $id)->value('lock_company_id'));
        $this->work();
        $this->assertSame('SUCCEEDED', DB::table('installer_tasks')->where('id', $id)->value('status'));
        $this->assertSame('停用', array_values($this->ports->rulesOf(self::SBX)->messages)[0]['status'], '沙箱里消息只装不启用');

        // 不是登记在册的沙箱企业 → 403（sandbox 安装不需要令牌，绝不能指向正式企业）
        $this->task('install', self::TGT, ['sandbox' => true, 'package_sha256' => $unsigned], [], 403);
    }
}
