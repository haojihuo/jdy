<?php

namespace App\Market\Tests;

use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Tests\Support\Fixture;

/**
 * 总控回环②③：组合安装部分失败只补偿失败子项；升级 → 回滚。外加停用 / 还原、卸载。
 */
final class LifecycleTest extends MarketTestBase
{
    public function test_bundle_partial_failure_compensates_only_the_failed_child(): void
    {
        [, $signed] = $this->release();
        $apps0 = (int) $this->tenants->db(self::TGT)->select('SELECT COUNT(*) AS n FROM system_apps')[0]['n'];
        $children = [];
        foreach ([1 => [], 2 => [], 3 => [2]] as $lid => $deps) {
            $tok = $this->market->issue('btok-'.$lid, self::TGT, $lid, $signed);
            $children[] = ['license_id' => $lid, 'product_code' => 'pkg_safety', 'version_id' => 9, 'package_sha256' => $signed, 'mode' => 'COPY', 'install_token' => $tok, 'depends_on' => $deps];
        }
        // 子项 1 正常；子项 2 在建表单定义时失败（已建好系统 / 栏目 → 要补偿）；子项 3 依赖 2 → 不装
        $this->writers->failOnNth = [$this->writers->made + 2 => 'createDefinition'];
        $t = $this->run_('bundle_install', self::TGT, ['children' => $children, 'bindings' => $this->bindings(), 'license_id' => 100]);
        $this->assertSame('SUCCEEDED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('partial', $t->result['outcome']);
        $by = array_column($t->result['children'], null, 'license_id');
        $this->assertSame('succeeded', $by[1]['status']);
        $this->assertSame('failed', $by[2]['status'], json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($by[2]['rollback_ok']);
        $this->assertSame('skipped', $by[3]['status']);

        $ev = $this->market->ofType('installation.partial')[0];
        $evBy = array_column($ev['data']['children'], null, 'license_id');
        $this->assertSame('succeeded', $evBy[1]['status']);
        $this->assertSame('failed', $evBy[2]['status']);
        $this->assertSame('failed', $evBy[3]['status']);

        // 只补偿失败子项：子项 1 的系统和对象都在，子项 2 的半截被撤掉
        $this->assertSame('ACTIVE', DB::table('ins_installations')->find((int) $by[1]['installation_id'])->status);
        $this->assertSame('ROLLED_BACK', DB::table('ins_installations')->find((int) $by[2]['installation_id'])->status);
        $this->assertSame($apps0 + 1, (int) $this->tenants->db(self::TGT)->select('SELECT COUNT(*) AS n FROM system_apps')[0]['n']);
        $this->assertCount(1, $this->ports->rulesOf(self::TGT)->messages, '只剩子项 1 的消息');
        $this->assertCount(1, $this->ports->df(self::TGT)->flows);
        $this->assertSame(0, DB::table('ins_residuals')->count());
    }

    /** 组合重试只补没装上的子项；同一个任务重复点重试还回同一条，不会多装一套（product/fix-handoff/M1） */
    public function test_bundle_retry_installs_only_missing_children_once(): void
    {
        [, $signed] = $this->release();
        $apps = fn () => (int) $this->tenants->db(self::TGT)->select('SELECT COUNT(*) AS n FROM system_apps')[0]['n'];
        $apps0 = $apps();
        $children = [];
        foreach ([1 => [], 2 => [1]] as $lid => $deps) {
            $children[] = ['license_id' => $lid, 'product_code' => 'pkg_safety', 'version_id' => 9, 'package_sha256' => $signed, 'mode' => 'COPY',
                'install_token' => $this->market->issue('rtok-'.$lid, self::TGT, $lid, $signed), 'depends_on' => $deps];
        }
        // 先都装好，再把结果改成「子项 2 没装上」，只验证重试的范围
        $t = $this->run_('bundle_install', self::TGT, ['children' => $children, 'bindings' => $this->bindings(), 'license_id' => 100]);
        $this->assertSame('SUCCEEDED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $one = array_column($t->result['children'], null, 'license_id')[1];
        $result = ['outcome' => 'partial', 'children' => [$one, ['license_id' => 2, 'status' => 'failed', 'error' => 'x']]] + $t->result;
        $t->forceFill(['result' => $result])->save();
        $before = $apps();
        $svc = app(\App\Market\Services\MarketTasks::class);
        $r1 = $svc->retry($t);
        $this->assertSame($r1->id, $svc->retry($t->refresh())->id, '还在排队的重试直接还回');
        $this->assertSame([2], array_column($r1->payload['children'], 'license_id'));
        $this->work();
        $this->assertSame('SUCCEEDED', $r1->refresh()->status, json_encode($r1->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame($before + 1, $apps());
        $this->assertSame($r1->id, $svc->retry($t->refresh())->id, '已经重试成功的也不再新建');
        $this->assertGreaterThan($apps0, $before);
    }

    public function test_bundle_atomic_rolls_back_succeeded_children(): void
    {
        [, $signed] = $this->release();
        $children = [];
        foreach ([1, 2] as $lid) {
            $children[] = ['license_id' => $lid, 'package_sha256' => $signed, 'install_token' => $this->market->issue('atok-'.$lid, self::TGT, $lid, $signed), 'depends_on' => []];
        }
        $this->writers->failOnNth = [$this->writers->made + 2 => 'createDefinition'];
        $t = $this->run_('bundle_install', self::TGT, ['children' => $children, 'bindings' => $this->bindings(), 'atomic' => true]);
        $this->assertSame('FAILED', $t->status);
        $by = array_column($t->result['children'], null, 'license_id');
        $this->assertSame('rolled_back', $by[1]['status']);
        $this->assertSame([], $this->ports->rulesOf(self::TGT)->messages);
        $this->assertNotEmpty($this->market->ofType('installation.rolled_back'));
    }

    public function test_upgrade_then_rollback(): void
    {
        [, $v1] = $this->release('1.0.0');
        $ins = $this->installSigned($v1);
        $instId = (int) $ins->result['installation_id'];
        $sys = (int) DB::table('ins_installations')->find($instId)->system_id;

        // 厂商出 2.0.0（加字段、加栏目、删字段…）；沿用上一版业务键
        Fixture::partnerEdits($this->emu(self::SRC), $this->ids);
        [, $v2] = $this->release('2.0.0');
        $this->assertSame('BLOCKED', $this->market->ofType('build.done')[1]['data']['status'], '删字段的 major 没带迁移：版本 lint 拦下（人审可放行，这里照样签名演练）');

        // G7 升级演练（审核沙箱，演完撤干净）
        $unsignedV1 = (string) DB::table('pkg_signatures')->where('blob_sha256', $v1)->value('unsigned_sha256');
        $unsignedV2 = (string) DB::table('pkg_signatures')->where('blob_sha256', $v2)->value('unsigned_sha256');
        $drill = $this->run_('upgrade_drill', 0, ['previous_sha256' => $unsignedV1, 'package_sha256' => $unsignedV2, 'sandbox_company_id' => self::SBX]);
        $this->assertSame('SUCCEEDED', $drill->status, json_encode($drill->result, JSON_UNESCAPED_UNICODE));
        $dd = $this->market->ofType('drill.done')[0]['data'];
        $this->assertTrue($dd['passed'], json_encode($dd, JSON_UNESCAPED_UNICODE));
        $this->assertSame('succeeded', $dd['upgrade_status']);
        $this->assertTrue($dd['cleanup']['ok'], json_encode($dd['cleanup'], JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $this->ports->rulesOf(self::SBX)->messages);

        // 预览：不写库、不占企业锁
        $pid = $this->task('upgrade', self::TGT, ['installation_id' => $instId, 'preview' => true, 'package_sha256' => $v2]);
        $this->assertSame(0, (int) DB::table('installer_tasks')->where('id', $pid)->value('lock_company_id'));
        $this->work();
        $pv = DB::table('installer_tasks')->where('id', $pid)->first();
        $this->assertSame('SUCCEEDED', $pv->status, (string) $pv->result);
        $this->assertNotEmpty(json_decode((string) $pv->result, true)['changed']);
        $this->assertSame('1.0.0', DB::table('ins_installations')->find($instId)->version, '预览不改实例');

        $tok = $this->market->issue('up-1', self::TGT, 5, $v2, 'COPY', 10);
        $up = $this->run_('upgrade', self::TGT, ['installation_id' => $instId, 'install_token' => $tok], ['license_id' => 5, 'package_sha256' => $v2, 'version_id' => 10]);
        $this->assertSame('SUCCEEDED', $up->status, json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $ev = $this->market->ofType('installation.upgraded')[0];
        $this->assertSame('2.0.0', $ev['data']['version']);
        $this->assertSame(10, $ev['data']['version_id']);
        $inst = DB::table('ins_installations')->find($instId);
        $this->assertSame('2.0.0', $inst->version);
        $this->assertSame($v2, $inst->package_sha256);
        $hazardCol = (int) substr((string) DB::table('ins_objects')->where('installation_id', $instId)->where('object_key', 'col:yin_huan_deng_ji')->value('platform_id'), 4);
        $codes = array_column($this->read(self::TGT, $sys)->get('form:'.$hazardCol)['data']['fieldSchema'], 'code');
        $this->assertContains('deadline', $codes, json_encode(['codes' => $codes, 'up' => $up->result, 'logs' => DB::table('installer_task_logs')->where('task_id', $up->id)->pluck('msg')], JSON_UNESCAPED_UNICODE));
        $this->assertTrue(DB::table('ins_objects')->where('installation_id', $instId)->where('object_key', 'col:zheng_gai_yan_shou')->exists(), '新栏目登记');

        $rb = $this->run_('upgrade_rollback', self::TGT, ['installation_id' => $instId]);
        $this->assertSame('SUCCEEDED', $rb->status, json_encode($rb->result, JSON_UNESCAPED_UNICODE));
        $ev2 = $this->market->ofType('installation.upgraded')[1];
        $this->assertTrue($ev2['data']['rolled_back']);
        $this->assertSame(9, $ev2['data']['version_id']);
        $inst = DB::table('ins_installations')->find($instId);
        $this->assertSame('1.0.0', $inst->version);
        $this->assertSame($v1, $inst->package_sha256);
        $this->assertSame('ACTIVE', $inst->status);
        $this->assertFalse(DB::table('ins_objects')->where('installation_id', $instId)->where('object_key', 'col:zheng_gai_yan_shou')->exists());
        $codes = array_column($this->read(self::TGT, $sys)->get('form:'.$hazardCol)['data']['fieldSchema'], 'code');
        $this->assertNotContains('deadline', $codes, '回滚后回到 1.0.0 的表单');

        // 只能撤一次
        $again = $this->run_('upgrade_rollback', self::TGT, ['installation_id' => $instId]);
        $this->assertSame('FAILED', $again->status);
    }

    public function test_license_enforce_suspend_restore_and_record_only_mode(): void
    {
        [, $signed] = $this->release();
        $instId = (string) $this->installSigned($signed)->result['installation_id'];

        $off = $this->run_('license_enforce', self::TGT, ['action' => 'suspend', 'reason' => 'expired', 'installation_ids' => [$instId], 'enforce_mode' => 'shadow'], ['license_id' => 5]);
        $this->assertSame('SUCCEEDED', $off->status);
        $this->assertSame([], $this->ports->enforced, 'enforce_mode != on 只记录');
        $this->assertFalse($this->market->ofType('enforce.done')[0]['data']['executed']);

        $on = $this->run_('license_enforce', self::TGT, ['action' => 'suspend', 'reason' => 'expired', 'installation_ids' => [$instId], 'enforce_mode' => 'on'], ['license_id' => 5]);
        $this->assertSame('SUCCEEDED', $on->status, json_encode($on->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('SUSPENDED', DB::table('ins_installations')->find((int) $instId)->status);
        $objects = array_column($this->ports->enforced, 1);
        $this->assertContains('dataflow', $objects);
        $this->assertContains('message', $objects);
        $this->assertContains('docgen', $objects);
        $logged = DB::table('ins_suspend_log')->whereNull('restored_at')->count();
        $this->assertGreaterThanOrEqual(3, $logged);

        $this->run_('license_enforce', self::TGT, ['action' => 'restore', 'reason' => 'renewed', 'installation_ids' => [$instId], 'enforce_mode' => 'on'], ['license_id' => 5]);
        $this->assertSame('ACTIVE', DB::table('ins_installations')->find((int) $instId)->status);
        $this->assertSame(0, DB::table('ins_suspend_log')->whereNull('restored_at')->count());
        $resumed = array_values(array_filter($this->ports->enforced, static fn ($e) => $e[0] === 'resume'));
        $this->assertSame('on', $resumed[0][2][0]['prev_state'], '停用时服务端回的清单原样传回');
    }

    public function test_data_export_download_and_data_volume(): void
    {
        [, $signed] = $this->release();
        $instId = (int) $this->installSigned($signed)->result['installation_id'];
        $t = $this->run_('data_export', self::TGT, ['installation_id' => $instId]);
        $this->assertSame('SUCCEEDED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, (int) $t->lock_company_id, '只读任务不占企业锁');
        $this->assertSame(6, $t->result['export']['rows'], '两张表单 × 3 行');
        $r = $this->get('/api/v1/internal/installer/market/exports/'.$t->id.'?company_id='.self::TGT, $this->h());
        $r->assertOk();
        $this->get('/api/v1/internal/installer/market/exports/'.$t->id.'?company_id=33', $this->h())->assertStatus(404);
        $vol = $this->getJson('/api/v1/internal/installer/market/installations/'.$instId.'/data-volume?company_id='.self::TGT, $this->h())->assertOk()->json('data');
        $this->assertSame(6, $vol['total_rows']);
    }

    public function test_uninstall_delete_now_removes_installed_objects(): void
    {
        [, $signed] = $this->release();
        $instId = (int) $this->installSigned($signed)->result['installation_id'];
        $sys = (int) DB::table('ins_installations')->find($instId)->system_id;
        $t = $this->run_('uninstall', self::TGT, ['installation_id' => $instId, 'uninstall_mode' => 'delete_now']);
        $this->assertSame('SUCCEEDED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('UNINSTALLED', DB::table('ins_installations')->find($instId)->status);
        $this->assertSame([], $this->tenants->db(self::TGT)->select('SELECT id FROM system_apps WHERE id = '.$sys));
        $this->assertSame([], $this->ports->rulesOf(self::TGT)->messages);
        $this->assertSame('delete_now', $this->market->ofType('installation.uninstalled')[0]['data']['mode']);
    }
}
