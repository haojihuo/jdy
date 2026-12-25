<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 桥建企业：名字超过 128 个字，在建负责人账号之前就拦下 */
class Jdy2BridgeCompanyNameTest extends TestCase
{
    use RefreshDatabase;

    public function test_long_name_is_rejected_before_account_is_created(): void
    {
        config(['jdy2.bridge_internal_token' => 'fake-bridge']);
        Http::preventStrayRequests();
        $send = fn (array $x) => $this->withHeaders(['X-Internal-Token' => 'fake-bridge'])->postJson('/api/v1/internal/bridge/provision-enterprise',
            $x + ['owner_mobile' => '13800000000', 'owner_name' => '测试', 'company_name' => '名字', 'company_code' => 'BN-1']);
        $send(['company_name' => str_repeat('企', 129)])->assertStatus(422)->assertJsonPath('message', '企业名称最多 128 个字，请改短一点');
        $this->assertSame(0, User::query()->count());
        $send(['company_code' => '有 空格'])->assertStatus(422)->assertJsonPath('message', '参数错误');
    }
}
