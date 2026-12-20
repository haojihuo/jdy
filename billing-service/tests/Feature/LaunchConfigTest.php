<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** 上线准备 · 收款资料：不回显、权限、并发、回退、多机、没填时客户看不到（product/32 C1） */
class LaunchConfigTest extends TestCase
{
    use FakePayGateway;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.channels.BANK_TRANSFER.payee_name' => '', 'billing.channels.BANK_TRANSFER.payee_account' => '']);
        $this->bootGateway();
    }

    private function visible(): array
    {
        return array_column(array_filter($this->getJson('/api/v1/billing/catalog', $this->gw(5))->assertOk()->json('data.channels'), fn ($c) => $c['enabled']), 'code');
    }

    private function bank(array $o = []): array
    {
        return $o + ['payee_name' => '某某科技有限公司', 'payee_account' => '6222 0000 1234 5678', 'payee_account_confirm' => '6222000012345678', 'payee_bank' => '测试银行', 'payee_branch' => '总行营业部'];
    }

    public function test_nothing_filled_means_customer_sees_no_channel(): void
    {
        $this->assertSame([], $this->visible());
        foreach (['BANK_TRANSFER', 'WECHAT_PAY', 'ALIPAY'] as $c) {
            $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 100, 'channel' => $c], $this->gw(5))->assertStatus(400)->assertJsonPath('code', 'CHANNEL_NOT_ENABLED');
        }
        $this->getJson('/api/v1/launch', $this->admin())->assertOk()->assertJsonPath('data.items.0.state', 'EMPTY')->assertJsonPath('data.items.2.state', 'EMPTY');
        $this->assertSame(0, DB::table('recharges')->count());
    }

    public function test_bank_needs_two_equal_entries_and_review_before_customer_sees_it(): void
    {
        $this->putJson('/api/v1/launch/BANK_TRANSFER', ['version' => 0, 'values' => $this->bank(['payee_account_confirm' => '6222000012345679'])], $this->admin())
            ->assertStatus(422)->assertJsonPath('data.errors.payee_account_confirm', '两次输入的账号不一样，请重新核对');
        $v = $this->putJson('/api/v1/launch/BANK_TRANSFER', ['version' => 0, 'values' => $this->bank()], $this->admin())->assertOk()
            ->assertJsonPath('data.state', 'UNTESTED')->assertJsonPath('data.fields.payee_account.text', '••••••••5678')->json('data.version');
        $this->assertSame([], $this->visible());
        $this->postJson('/api/v1/launch/BANK_TRANSFER/test', ['version' => $v], $this->admin())->assertStatus(422);
        $this->postJson('/api/v1/launch/BANK_TRANSFER/preview', ['version' => $v], $this->admin())->assertOk()->assertJsonPath('data.values.payee_account', '6222000012345678');
        $this->postJson('/api/v1/launch/BANK_TRANSFER/test', ['version' => $v, 'confirmed' => true], $this->admin())->assertOk()->assertJsonPath('data.state', 'OK');
        $this->assertSame(['BANK_TRANSFER'], $this->visible());
        $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 100, 'channel' => 'BANK_TRANSFER'], $this->gw(5))->assertOk()->assertJsonPath('data.payee.account_no', '6222000012345678');
        $audit = DB::table('audit_logs')->where('action', 'like', 'launch.%')->get()->toJson();
        $this->assertStringNotContainsString('6222000012345678', $audit);
        $this->assertStringContainsString('5678', $audit);
        $this->assertDatabaseHas('alerts', ['type' => 'LAUNCH_BANK_CHANGED', 'company_id' => null]);

        // 只改支行、账号留空 = 账号不变；新的没核对之前客户看到的还是旧的
        $ver = (int) DB::table('launch_configs')->value('version');
        $this->putJson('/api/v1/launch/BANK_TRANSFER', ['version' => $ver, 'values' => $this->bank(['payee_account' => '', 'payee_account_confirm' => '', 'payee_name' => '改名公司'])], $this->admin())
            ->assertOk()->assertJsonPath('data.pending_change', true)->assertJsonPath('data.fields.payee_account.text', '••••••••5678');
        $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 100, 'channel' => 'BANK_TRANSFER'], $this->gw(5))->assertOk()->assertJsonPath('data.payee.account_name', '某某科技有限公司');
    }

    public function test_secrets_never_echoed_stored_plain_or_logged(): void
    {
        $lines = [];
        Log::listen(function ($m) use (&$lines): void {
            $lines[] = $m->message.json_encode($m->context, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
        $vals = $this->wxValues();
        $secrets = [$vals['api_v3_key'], substr(preg_replace('/-----[^-]+-----|\s+/', '', $vals['private_key']), 100, 40)];
        $out = $this->putJson('/api/v1/launch/WECHAT_PAY', ['version' => 0, 'values' => $vals], $this->admin())->assertOk();
        $body = $out->getContent();
        $ver = $out->json('data.version');
        // 填错的也不能在错误里带出来
        $body .= $this->putJson('/api/v1/launch/WECHAT_PAY', ['version' => $ver, 'values' => ['public_key' => $vals['private_key'], 'api_v3_key' => $vals['api_v3_key'].'1', 'mch_id' => 'x', 'app_id' => 'y']], $this->admin())->assertStatus(422)->getContent();
        $body .= $this->postJson('/api/v1/launch/WECHAT_PAY/test', ['version' => $ver], $this->admin())->assertJsonPath('data.passed', true)->getContent();
        $body .= $this->getJson('/api/v1/launch', $this->admin())->getContent();
        $this->gatewayDown = true;
        $body .= $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 100, 'channel' => 'WECHAT_PAY'], $this->gw(5))->assertStatus(502)->getContent();
        $db = DB::table('launch_config_revisions')->get()->toJson().DB::table('audit_logs')->get()->toJson().DB::table('alerts')->get()->toJson().DB::table('callback_logs')->get()->toJson();
        foreach ($secrets as $s) {
            $this->assertGreaterThan(20, strlen($s));
            $this->assertStringNotContainsString($s, str_replace(['\\n', '\\/'], ['', '/'], $body));
            $this->assertStringNotContainsString($s, str_replace(['\\n', '\\/'], ['', '/'], $db));
            $this->assertStringNotContainsString($s, str_replace(['\\n', '\\/'], ['', '/'], implode("\n", $lines)));
        }
        $this->assertStringContainsString('••••••••WXYZ', $out->json('data.fields.api_v3_key.text'));
        $this->postJson('/api/v1/launch/WECHAT_PAY/preview', ['version' => 2], $this->admin())->assertStatus(409);
    }

    public function test_only_platform_super_admin_can_change(): void
    {
        $ordinary = $this->gw(1, 901, 'admin', true);
        $this->getJson('/api/v1/launch', $ordinary)->assertOk();
        $this->putJson('/api/v1/launch/BANK_TRANSFER', ['version' => 0, 'values' => $this->bank()], $ordinary)->assertStatus(403);
        foreach (['test', 'preview', 'disable'] as $a) {
            $this->postJson('/api/v1/launch/BANK_TRANSFER/'.$a, ['version' => 0], $ordinary)->assertStatus(403);
        }
        $this->getJson('/api/v1/launch', $this->gw(5))->assertStatus(403);
        $this->getJson('/api/v1/launch')->assertStatus(403);
        $this->assertSame(0, DB::table('launch_config_revisions')->count());
    }

    public function test_two_editors_second_one_is_told_to_refresh(): void
    {
        $this->putJson('/api/v1/launch/BANK_TRANSFER', ['version' => 0, 'values' => $this->bank()], $this->admin(900))->assertOk();
        $this->putJson('/api/v1/launch/BANK_TRANSFER', ['version' => 0, 'values' => $this->bank(['payee_name' => '另一家公司'])], $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'LAUNCH_CONFLICT');
        $this->getJson('/api/v1/launch', $this->admin())->assertJsonPath('data.items.0.fields.payee_name.text', '某某科技有限公司');
        // 我核对的是旧的、别人刚换了新的：不能把没核对过的放出去
        $this->putJson('/api/v1/launch/BANK_TRANSFER', ['version' => 1, 'values' => $this->bank(['payee_name' => '第三家公司'])], $this->admin(901))->assertOk();
        $this->postJson('/api/v1/launch/BANK_TRANSFER/test', ['version' => 1, 'confirmed' => true], $this->admin(900))->assertStatus(409);
        $this->assertSame([], $this->visible());
    }

    public function test_failed_test_keeps_old_config_and_rejected_active_is_hidden(): void
    {
        $this->turnOn('WECHAT_PAY', $this->wxValues());
        $v = (int) DB::table('launch_configs')->where('item', 'WECHAT_PAY')->value('version');
        $active = DB::table('launch_configs')->where('item', 'WECHAT_PAY')->value('active_rev_id');
        $bad = $this->putJson('/api/v1/launch/WECHAT_PAY', ['version' => $v, 'values' => $this->wxValues(['private_key' => $this->keys['other']['private']])], $this->admin())->assertOk()->json('data.version');
        $this->postJson('/api/v1/launch/WECHAT_PAY/test', ['version' => $bad], $this->admin())->assertOk()->assertJsonPath('data.passed', false)->assertJsonPath('data.state', 'PROBLEM')->assertJsonPath('data.customer_visible', true);
        $this->assertEquals($active, DB::table('launch_configs')->where('item', 'WECHAT_PAY')->value('active_rev_id'));
        $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 100, 'channel' => 'WECHAT_PAY'], $this->gw(5))->assertOk();

        // 正在用的：连不上 → 不动；对方明确拒绝 → 先对客户隐藏；恢复后再测又出现
        $good = $this->putJson('/api/v1/launch/WECHAT_PAY', ['version' => $bad, 'values' => $this->wxValues()], $this->admin())->json('data.version');
        $this->postJson('/api/v1/launch/WECHAT_PAY/test', ['version' => $good], $this->admin())->assertJsonPath('data.state', 'OK');
        $good++;
        $this->gatewayDown = true;
        $this->postJson('/api/v1/launch/WECHAT_PAY/test', ['version' => $good], $this->admin())->assertJsonPath('data.state', 'PROBLEM')->assertJsonPath('data.customer_visible', true);
        $this->gatewayDown = false;
        $this->wxError = 'NO_AUTH';
        $this->postJson('/api/v1/launch/WECHAT_PAY/test', ['version' => $good], $this->admin())->assertJsonPath('data.customer_visible', false);
        $this->wxError = null;
        $this->postJson('/api/v1/launch/WECHAT_PAY/test', ['version' => $good], $this->admin())->assertJsonPath('data.customer_visible', true);
        $this->postJson('/api/v1/launch/WECHAT_PAY/disable', ['version' => $good + 1], $this->admin())->assertOk()->assertJsonPath('data.customer_visible', false)->assertJsonPath('data.state', 'UNTESTED');
        $this->assertSame([], $this->visible());
    }

    public function test_one_host_not_ready_rolls_back(): void
    {
        $this->turnOn('ALIPAY', $this->aliValues());
        $before = DB::table('launch_configs')->where('item', 'ALIPAY')->first();
        config(['billing.launch.peers' => ['http://app1.test', 'http://app2.test']]);
        // 第 2 台：切换前答应，切换后答不上来 → 必须回到原来那版
        $n = 0;
        $real = fn ($r) => $this->callPrivateAlipay($r);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function ($r) use (&$n, $real) {
            if (str_contains($r->url(), 'app2.test')) {
                $n++;

                return Http::response(['data' => ['ok' => $n === 1]]);
            }

            return str_contains($r->url(), 'app1.test') ? Http::response(['data' => ['ok' => true]]) : $real($r);
        });
        $v = $this->putJson('/api/v1/launch/ALIPAY', ['version' => $before->version, 'values' => $this->aliValues()], $this->admin())->json('data.version');
        $this->postJson('/api/v1/launch/ALIPAY/test', ['version' => $v], $this->admin())->assertOk()->assertJsonPath('data.passed', false)->assertJsonPath('data.code', 'ROLLED_BACK')->assertJsonPath('data.customer_visible', true);
        $now = DB::table('launch_configs')->where('item', 'ALIPAY')->first();
        $this->assertEquals($before->active_rev_id, $now->active_rev_id);
        $this->assertNotNull($now->candidate_rev_id, '填的内容还在，不用重新填');
        $this->assertSame(2, $n);
    }

    private function callPrivateAlipay($r)
    {
        return (fn () => $this->alipay($r))->call($this);
    }

    public function test_host_verify_is_internal_and_wrong_app_key_is_reported(): void
    {
        $this->turnOn('ALIPAY', $this->aliValues());
        $rev = (int) DB::table('launch_configs')->where('item', 'ALIPAY')->value('active_rev_id');
        $this->postJson('/api/v1/internal/billing/launch/verify', ['item' => 'ALIPAY', 'rev' => $rev])->assertStatus(403);
        $this->assertSame(['ok' => true], $this->postJson('/api/v1/internal/billing/launch/verify', ['item' => 'ALIPAY', 'rev' => $rev], $this->internal(0))->assertOk()->json('data'));
        // 密钥不同的机器：读不出来 → 不算数，客户侧也不显示
        DB::table('launch_config_revisions')->where('id', $rev)->update(['payload' => (new \Illuminate\Encryption\Encrypter(str_repeat('z', 32), 'AES-256-CBC'))->encryptString('{}')]);
        $this->postJson('/api/v1/internal/billing/launch/verify', ['item' => 'ALIPAY', 'rev' => $rev], $this->internal(0))->assertJsonPath('data.ok', false);
        $this->getJson('/api/v1/launch', $this->admin())->assertJsonPath('data.items.2.state', 'PROBLEM')->assertJsonPath('data.items.2.customer_visible', false);
    }

    public function test_common_mistakes_are_explained(): void
    {
        $this->putJson('/api/v1/launch/ALIPAY', ['version' => 0, 'values' => $this->aliValues(['alipay_public_key' => $this->keys['merchant']['public']])], $this->admin())
            ->assertStatus(422)->assertJsonPath('data.errors.alipay_public_key', '这是你自己的应用公钥，这里要填对方平台给你的那一把');
        $v = $this->putJson('/api/v1/launch/ALIPAY', ['version' => 0, 'values' => $this->aliValues(['alipay_public_key' => $this->keys['other']['public']])], $this->admin())->assertOk()->json('data.version');
        $this->postJson('/api/v1/launch/ALIPAY/test', ['version' => $v], $this->admin())->assertJsonPath('data.code', 'BAD_PUBLIC_KEY')->assertJsonPath('data.customer_visible', false);
    }
}
