<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompaniesWechatConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_show_without_token_does_not_return_wechat_secrets(): void
    {
        $company = Company::query()->create([
            'name' => 'Wechat Co',
            'code' => 'WECHAT-001',
            'wechat_appid' => 'wx_test_appid',
            'wechat_appsecret' => 'wx_test_secret',
            'wechat_token' => 'wx_test_token',
        ]);

        $response = $this->getJson('/api/v1/companies/'.$company->id);

        $response->assertUnauthorized();
        $body = $response->getContent();
        $this->assertStringNotContainsString('wx_test_appid', $body);
        $this->assertStringNotContainsString('wx_test_secret', $body);
        $this->assertStringNotContainsString('wx_test_token', $body);
    }

    public function test_update_persists_wechat_config_fields(): void
    {
        $company = Company::query()->create([
            'name' => '待配置公司',
            'code' => 'WECHAT-002',
        ]);

        $response = $this->putJson('/api/v1/companies/'.$company->id, [
            'wechat_appid' => 'wx_updated_appid',
            'wechat_appsecret' => 'wx_updated_secret',
            'wechat_token' => 'wx_updated_token',
        ]);

        $response->assertOk()
            ->assertJsonPath('wechat_appid', 'wx_updated_appid')
            ->assertJsonPath('wechat_appsecret', 'wx_updated_secret')
            ->assertJsonPath('wechat_token', 'wx_updated_token');

        $this->assertDatabaseHas('companies', [
            'id' => $company->id,
            'wechat_appid' => 'wx_updated_appid',
            'wechat_appsecret' => 'wx_updated_secret',
            'wechat_token' => 'wx_updated_token',
        ]);
    }
}
