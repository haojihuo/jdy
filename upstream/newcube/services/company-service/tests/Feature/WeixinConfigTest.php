<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyWeixinConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WeixinConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_get_config_requires_company_header(): void
    {
        $this->getJson('/api/v1/weixin/config')
            ->assertStatus(422)
            ->assertJsonPath('message', "\u{8bf7}\u{6c42}\u{5934}\u{7f3a}\u{5c11}\u{4f01}\u{4e1a} ID");
    }

    public function test_get_config_returns_defaults_and_callback_url(): void
    {
        config(['weixin.callback_base_url' => 'https://mp.example.com']);

        $company = Company::query()->create([
            'name' => 'Weixin Config Co',
            'code' => 'WX-CFG-001',
            'wechat_appid' => 'wx_legacy_appid',
            'wechat_appsecret' => 'wx_legacy_secret',
            'wechat_token' => 'wx_legacy_token',
        ]);

        $response = $this->withHeader('X-Company-Id', (string) $company->id)
            ->getJson('/api/v1/weixin/config');

        $response->assertOk()
            ->assertJsonPath('company_id', $company->id)
            ->assertJsonPath('company_name', 'Weixin Config Co')
            ->assertJsonPath('callback_url', 'https://mp.example.com/api/v1/weixin/callback?cid='.$company->id)
            ->assertJsonPath('appid', 'wx_legacy_appid')
            ->assertJsonPath('enable_visitor', false)
            ->assertJsonPath('enable_cube', false);
    }

    public function test_put_config_persists_and_dual_writes_legacy_columns(): void
    {
        config(['weixin.callback_base_url' => 'https://mp.example.com']);

        $company = Company::query()->create([
            'name' => 'Weixin Save Co',
            'code' => 'WX-CFG-002',
        ]);

        $response = $this->withHeader('X-Company-Id', (string) $company->id)
            ->putJson('/api/v1/weixin/config', [
                'appid' => 'wx_new_appid',
                'appsecret' => 'wx_new_secret',
                'token' => 'wx_new_token',
                'msg_template_id' => 'tpl_001',
                'enable_visitor' => true,
                'enable_cube' => true,
                'address' => 'Tiantie Building',
                'lng' => 117.15435,
                'lat' => 39.105882,
            ]);

        $response->assertOk()
            ->assertJsonPath('appid', 'wx_new_appid')
            ->assertJsonPath('msg_template_id', 'tpl_001')
            ->assertJsonPath('enable_visitor', true)
            ->assertJsonPath('enable_cube', true)
            ->assertJsonPath('address', 'Tiantie Building');

        $this->assertDatabaseHas('company_weixin_config', [
            'company_id' => $company->id,
            'appid' => 'wx_new_appid',
            'appsecret' => 'wx_new_secret',
            'token' => 'wx_new_token',
            'msg_template_id' => 'tpl_001',
        ]);

        $this->assertDatabaseHas('companies', [
            'id' => $company->id,
            'wechat_appid' => 'wx_new_appid',
            'wechat_appsecret' => 'wx_new_secret',
            'wechat_token' => 'wx_new_token',
        ]);
    }

    public function test_companies_update_syncs_into_weixin_config_table(): void
    {
        $company = Company::query()->create([
            'name' => 'Weixin DualWrite Co',
            'code' => 'WX-CFG-003',
        ]);

        $this->putJson('/api/v1/companies/'.$company->id, [
            'wechat_appid' => 'wx_from_companies',
            'wechat_appsecret' => 'secret_from_companies',
            'wechat_token' => 'token_from_companies',
        ])->assertOk();

        $this->assertDatabaseHas('company_weixin_config', [
            'company_id' => $company->id,
            'appid' => 'wx_from_companies',
            'appsecret' => 'secret_from_companies',
            'token' => 'token_from_companies',
        ]);
    }

    public function test_internal_credentials_endpoint(): void
    {
        $company = Company::query()->create([
            'name' => 'Weixin Cred Co',
            'code' => 'WX-CFG-004',
        ]);

        CompanyWeixinConfig::query()->create([
            'company_id' => $company->id,
            'appid' => 'wx_cred',
            'appsecret' => 'sec_cred',
            'token' => 'tok_cred',
            'enable_visitor' => false,
            'enable_cube' => false,
        ]);

        $this->withHeader('X-Company-Id', (string) $company->id)
            ->getJson('/api/v1/internal/weixin-credentials')
            ->assertOk()
            ->assertJsonPath('company_id', $company->id)
            ->assertJsonPath('appid', 'wx_cred')
            ->assertJsonPath('appsecret', 'sec_cred')
            ->assertJsonPath('token', 'tok_cred');
    }

    public function test_callback_requires_cid(): void
    {
        $this->get('/api/v1/weixin/callback?echostr=hello_echo')
            ->assertStatus(422);
    }
}
