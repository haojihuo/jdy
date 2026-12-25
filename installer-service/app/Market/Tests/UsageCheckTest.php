<?php

namespace App\Market\Tests;

use App\Market\Support\UsageCheck;
use App\Support\InstallerException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * 安装前用量自检：正好放得下能装；差一点就不能装、说清差多少；直接建任务也拦；两个安装排队只过一个；
 * 查不到用量不装；装一半被拦要撤干净；卸载后能再装；升级只算多出来的；沙箱不受限。
 * 测试包（Fixture）：表单、1 条数据流、1 条单据规则、1 个消息、1 张看板。
 */
final class UsageCheckTest extends MarketTestBase
{
    private array $limits = [];

    private array $features = [];

    private bool $down = false;

    private ?array $fit = ['code' => 'BASIC', 'name' => '企业基础版'];

    private array $needs = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['installer_market.billing' => ['url' => 'http://billing.test', 'token' => 't']]);
        $this->features = ['f_data_factory' => 1, 'f_docgen' => 1, 'f_message_push' => 1, 'f_ai_tools' => 1];
        Http::fake(['http://billing.test/*' => function ($r) {
            if ($this->down) {
                return Http::response([], 503);
            }
            if (str_ends_with($r->url(), '/fit')) {
                $this->needs = $r['needs'];

                return Http::response(['code' => 'OK', 'data' => ['edition' => $this->fit]]);
            }

            return Http::response(['code' => 'OK', 'data' => ['exempt' => false, 'enforce' => true, 'edition_name' => '企业免费版', 'features' => $this->features,
                'meters' => array_map(fn ($v) => ['limit' => $v, 'used' => 0, 'enforce' => true], $this->limits)]]);
        }]);
    }

    /** 包要多少，正好给多少（企业 22 已有 1 个占位系统） */
    private function exact(string $sha): array
    {
        $d = app(UsageCheck::class)->demand(app(\App\Market\Support\PackageRepository::class)->inspect($sha)['package'], 'new_system');
        $this->limits = $d['meters'];
        $this->limits['max_cube_systems'] = 2;

        return $d;
    }

    private function precheck(string $sha, array $target = [], int $company = self::TGT, bool $sandbox = false): array
    {
        return $this->postJson('/api/v1/internal/installer/market/precheck', ['company_id' => $company, 'user_id' => 0, 'package_sha256' => $sha, 'target' => $target, 'sandbox' => $sandbox], $this->h())->assertOk()->json('data');
    }

    private function systems(): int
    {
        return (int) $this->tenants->db(self::TGT)->select('SELECT COUNT(*) AS n FROM system_apps')[0]['n'];
    }

    public function test_exact_fit_installs_and_then_a_second_one_is_refused_with_numbers(): void
    {
        [, $signed] = $this->release();
        $d = $this->exact($signed);
        $this->assertSame([1, 1, 1], [$d['meters']['data_factory_cards'], $d['meters']['max_docgen_rules'], $d['meters']['max_reports']]);

        // 详情页不带安装位置，也要给出需要量
        $p = $this->precheck($signed);
        $this->assertTrue($p['ok'], json_encode($p['items'], JSON_UNESCAPED_UNICODE));
        $rows = array_column($p['usage']['rows'], null, 'key');
        $this->assertSame([1, 0, 1, true], [$rows['max_docgen_rules']['need'], $rows['max_docgen_rules']['used'], $rows['max_docgen_rules']['remain'], $rows['max_docgen_rules']['ok']]);
        $this->assertTrue($rows['max_forms_per_system']['per_app']);

        $t = $this->installSigned($signed, 5);
        $this->assertSame('succeeded', $t->result['outcome'], json_encode($t->result, JSON_UNESCAPED_UNICODE));

        $p = $this->precheck($signed, ['kind' => 'new_system']);
        $this->assertFalse($p['ok']);
        $rows = array_column($p['usage']['rows'], null, 'key');
        $this->assertSame([1, 0, 1], [$rows['max_docgen_rules']['used'], $rows['max_docgen_rules']['remain'], $rows['max_docgen_rules']['short']]);
        $this->assertTrue($rows['max_forms_per_system']['ok'], '表单按每个应用算');
        $this->assertSame('BASIC', $p['usage']['upgrade_to']['code']);
        $this->assertSame([3, 2], [$this->needs['max_cube_systems'], $this->needs['max_docgen_rules']], '按装完以后的总量找套餐');
        $msg = implode(' ', array_column($p['items'], 'msg'));
        $this->assertStringContainsString('自动生成规则要 1 条，「企业免费版」最多 1 条，已用 1 条，还差 1 条', $msg);

        // 绕过页面直接建任务：当场 412，不留任务、不留半成品
        $before = [$this->systems(), DB::table('ins_installations')->count()];
        $tok = $this->market->issue('x', self::TGT, 6, $signed);
        $r = $this->postJson('/api/v1/internal/installer/market/tasks', ['task_type' => 'install', 'company_id' => self::TGT, 'license_id' => 6, 'version_id' => 9, 'package_sha256' => $signed,
            'payload' => ['install_token' => $tok, 'target' => ['kind' => 'new_system'], 'operator_id' => 0], 'idempotency_key' => 'direct'], $this->h());
        $r->assertStatus(412)->assertJsonPath('code', 'INSTALL_PRECHECK_FAILED');
        $this->assertStringStartsWith('装不下：', $r->json('message'));
        $this->assertStringContainsString('升级到「企业基础版」', $r->json('message'));
        $this->assertSame($before, [$this->systems(), DB::table('ins_installations')->count()]);
    }

    public function test_two_installs_queued_together_only_one_gets_in(): void
    {
        [, $signed] = $this->release();
        $this->exact($signed);
        $ids = [];
        foreach ([5, 6] as $lid) { // 两个任务都在还没装的时候通过了快查
            $ids[] = $this->task('install', self::TGT, ['install_token' => $this->market->issue('q'.$lid, self::TGT, $lid, $signed), 'target' => ['kind' => 'new_system'], 'bindings' => $this->bindings(), 'operator_id' => 0],
                ['license_id' => $lid, 'package_sha256' => $signed, 'version_id' => 9]);
        }
        $this->work();
        $st = DB::table('installer_tasks')->whereIn('id', $ids)->orderBy('id')->pluck('status')->all();
        $this->assertSame(['SUCCEEDED', 'FAILED'], $st);
        $this->assertSame(2, $this->systems());
        $this->assertCount(1, $this->ports->rulesOf(self::TGT)->rules);
        $this->assertStringStartsWith('装不下：', $this->market->ofType('installation.failed')[0]['data']['error']);
    }

    public function test_unknown_usage_or_billing_down_refuses_but_precheck_only_warns(): void
    {
        [, $signed] = $this->release();
        $d = $this->exact($signed);
        $this->ports->usageDown = true;
        $p = $this->precheck($signed);
        $this->assertTrue($p['ok']);
        $this->assertContains('usage_unknown', array_column($p['items'], 'key'));
        foreach (['usage', 'billing'] as $what) {
            $this->down = $what === 'billing';
            try {
                app()->forgetInstance(UsageCheck::class);
                app(UsageCheck::class)->guard(self::TGT, $d);
                $this->fail('应该拒绝');
            } catch (InstallerException $e) {
                $this->assertSame(503, $e->status);
            }
        }
    }

    public function test_partial_install_caused_by_quota_is_fully_undone(): void
    {
        [, $signed] = $this->release();
        $this->exact($signed);
        $this->ports->docgenError = 'docgen 返回 HTTP 402：额度不足';
        $t = $this->installSigned($signed, 5);
        $this->assertSame('FAILED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $this->systems(), '装了一半的系统撤掉了');
        $this->assertCount(0, $this->ports->df(self::TGT)->flows);
        $this->assertCount(0, $this->ports->rulesOf(self::TGT)->messages);
        $this->assertSame(0, DB::table('ins_residuals')->count());
    }

    public function test_uninstall_frees_room_and_upgrade_counts_only_new_objects(): void
    {
        [, $v1] = $this->release('1.0.0');
        $this->exact($v1);
        $a = $this->installSigned($v1, 5);
        $inst = (int) $a->result['installation_id'];
        $keys = app(\App\Market\Services\Installations::class)->keys($inst);
        $pkg = app(\App\Market\Support\PackageRepository::class)->inspect($v1)['package'];
        $u = app(UsageCheck::class);
        $this->assertSame([], $u->demand($pkg, 'into_system', $keys)['meters'], '同版本升级 / 补装：一点都不多占');
        foreach ($pkg->objects as $k => $o) {
            if ($o['type'] === 'docgen') {
                unset($keys[$k]);
            }
        }
        $this->assertSame(['max_docgen_rules' => 1], $u->demand($pkg, 'into_system', $keys)['meters'], '缺一条就只算一条');

        $un = $this->run_('uninstall', self::TGT, ['installation_id' => $inst, 'uninstall_mode' => 'delete_now'], ['license_id' => 5]);
        $this->assertSame('SUCCEEDED', $un->status, json_encode($un->result, JSON_UNESCAPED_UNICODE));
        $b = $this->installSigned($v1, 7);
        $this->assertSame('succeeded', $b->result['outcome'], json_encode($b->result, JSON_UNESCAPED_UNICODE));
    }

    public function test_missing_feature_blocks_and_advice_never_suggests_impossible_ways(): void
    {
        [, $signed] = $this->release();
        $this->exact($signed);
        $this->features['f_docgen'] = 0;
        $p = $this->precheck($signed, ['kind' => 'new_system']);
        $this->assertFalse($p['ok']);
        $this->assertStringNotContainsString('删掉', (string) $p['usage']['advice']);
        $this->features['f_docgen'] = 1;
        $this->limits['max_forms_per_system'] = 1;
        $this->fit = null;
        $p = $this->precheck($signed, ['kind' => 'new_system']);
        $this->assertSame('目前在售的套餐都放不下，请联系平台。', $p['usage']['advice']);
        $this->assertStringContainsString('每个应用最多 1 张', implode(' ', array_column($p['items'], 'msg')));
        $this->assertNull($this->precheck($signed, ['kind' => 'new_system'], self::TGT, true)['usage'], '沙箱不查');
    }

    public function test_bundle_adds_up_but_forms_stay_per_app(): void
    {
        $s = UsageCheck::sum([['meters' => ['max_forms_per_system' => 3, 'max_docgen_rules' => 2], 'counts' => ['print' => 1], 'features' => ['docgen']],
            ['meters' => ['max_forms_per_system' => 5, 'max_docgen_rules' => 4], 'counts' => ['print' => 2], 'features' => ['docgen']]]);
        $this->assertSame(['max_forms_per_system' => 5, 'max_docgen_rules' => 6], $s['meters']);
        $this->assertSame([['print' => 3], ['docgen']], [$s['counts'], $s['features']]);
    }

    public function test_billing_reads_live_counts_and_unknown_is_null(): void
    {
        $ask = fn (array $h) => $this->getJson("/api/v1/internal/installer/live-usage", $h);
        $ask(["X-Company-Id" => (string) self::TGT])->assertStatus(403);
        $ask(["X-Company-Id" => (string) self::TGT, "X-Billing-Internal-Token" => "x"])->assertStatus(403);
        $ask(["X-Billing-Internal-Token" => "t"])->assertStatus(422);
        $h = ["X-Company-Id" => (string) self::TGT, "X-Billing-Internal-Token" => "t"];
        $this->assertSame(["max_reports" => 0, "data_factory_cards" => 0, "max_docgen_rules" => 0], $ask($h)->assertOk()->json("data.used"));
        $this->ports->usageDown = true;
        $this->assertSame(["max_reports" => 0, "data_factory_cards" => null, "max_docgen_rules" => null], $ask($h)->assertOk()->json("data.used"));
    }
}
