<?php

namespace App\Market\Tests;

use Illuminate\Support\Facades\DB;

/** 升级只有两种结果：全升上去，或者整次撤回还是老版本。老版本里本来就缺的东西不算这次升级的错，能一键修复 */
final class UpgradeAllOrNothingTest extends MarketTestBase
{
    private function inst(int $id): array
    {
        $i = DB::table('ins_installations')->find($id);

        return [$i->status, $i->version];
    }

    private function upgrade(int $id, string $sha): \App\Models\Task
    {
        static $n = 0;
        $tok = $this->market->issue('aon-'.(++$n), self::TGT, 5, $sha, 'COPY', 10);

        return $this->run_('upgrade', self::TGT, ['installation_id' => $id, 'install_token' => $tok], ['license_id' => 5, 'package_sha256' => $sha, 'version_id' => 10]);
    }

    public function test_new_rule_not_created_undoes_the_whole_upgrade_and_a_second_try_works(): void
    {
        $src = $this->ports->rulesOf(self::SRC);
        $rule = $src->rules[9];
        unset($src->rules[9]);
        [, $v1] = $this->release('1.0.0');
        $id = (int) $this->installSigned($v1)->result['installation_id'];
        $sys = (int) DB::table('ins_installations')->find($id)->system_id;
        $src->rules[9] = $rule;
        $this->emu(self::SRC)->renameColumn($this->ids['app'], $this->ids['hazard'], '隐患排查登记');
        [, $v2] = $this->release('2.0.0');
        $before = json_encode($this->read(self::TGT, $sys)->objects, JSON_UNESCAPED_UNICODE);
        $keys = DB::table('ins_objects')->where('installation_id', $id)->orderBy('object_key')->pluck('platform_id', 'object_key')->all();

        $this->ports->docgenError = '单据服务没有响应';
        $up = $this->upgrade($id, $v2);
        $this->assertSame(['FAILED', 'failed', ['ACTIVE', '1.0.0']], [$up->status, $up->result['outcome'], $this->inst($id)], json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('升级没有成功，还是原来的 1.0.0 版，这次的改动已经全部撤回。没升上去的是「隐患转区域」：单据服务没有响应。处理好以后，回「我的应用」点「管理 → 检查更新 / 升级」再升一次', $up->result['message']);
        $this->assertSame($before, json_encode($this->read(self::TGT, $sys)->objects, JSON_UNESCAPED_UNICODE), '客户的系统跟升级前一样');
        $this->assertSame($keys, DB::table('ins_objects')->where('installation_id', $id)->orderBy('object_key')->pluck('platform_id', 'object_key')->all());
        $this->assertSame([], $this->market->ofType('installation.upgraded'));

        $this->ports->docgenError = null;
        $up = $this->upgrade($id, $v2);
        $this->assertSame(['SUCCEEDED', 'succeeded', ['ACTIVE', '2.0.0']], [$up->status, $up->result['outcome'], $this->inst($id)], json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertCount(1, $this->ports->rulesOf(self::TGT)->rules);
    }

    public function test_rule_missing_before_the_upgrade_does_not_block_it_and_repair_brings_it_back(): void
    {
        [, $v1] = $this->release('1.0.0');
        $this->emu(self::SRC)->renameColumn($this->ids['app'], $this->ids['hazard'], '隐患排查登记');
        [, $v2] = $this->release('2.0.0');
        $this->ports->docgenError = '单据服务没有响应';
        $ins = $this->installSigned($v1);
        $id = (int) $ins->result['installation_id'];
        $this->assertSame(['PARTIAL', '1.0.0'], $this->inst($id), json_encode($ins->result, JSON_UNESCAPED_UNICODE));

        $up = $this->upgrade($id, $v2);
        $this->assertSame(['SUCCEEDED', 'partial', ['PARTIAL', '2.0.0']], [$up->status, $up->result['outcome'], $this->inst($id)], json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(['「隐患转区域」升级前就没装上，这次也没装上。请回「我的应用」点「管理 → 修复」补装'], $up->result['notices']);
        $this->assertSame([], $this->market->ofType('installation.upgraded'), '应用市场那边收到的是「部分成功」，不是升好了');
        $this->assertSame('2.0.0', array_values(array_filter($this->market->ofType('installation.partial'), static fn ($e) => isset($e['data']['from_version'])))[0]['data']['version']);

        $this->ports->docgenError = null;
        $fix = $this->run_('repair', self::TGT, ['installation_id' => $id], ['license_id' => 5]);
        $this->assertSame(['SUCCEEDED', 'succeeded', ['ACTIVE', '2.0.0']], [$fix->status, $fix->result['outcome'], $this->inst($id)], json_encode($fix->result, JSON_UNESCAPED_UNICODE));
        $this->assertCount(1, $this->ports->rulesOf(self::TGT)->rules);
    }
}
