<?php

namespace Tests\Feature;

use App\Domain\Weixin\WeixinMemberBindService;
use App\Models\Company;
use App\Models\CompanyWeixinConfig;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\WeixinMemberBind;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Tests\TestCase;

class WeixinMemberBindTest extends TestCase
{
    use RefreshDatabase;

    private function prepareTenantSqlite(): void
    {
        config(['weixin.domain_verify_base_url' => 'https://app.example.com']); // jdy2-xg: own site
        config(['database.connections.'.TenantConnectionManager::MYSQL_CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);
        Cache::flush();
        \Illuminate\Support\Facades\DB::purge(TenantConnectionManager::MYSQL_CONNECTION);

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create('iam_user', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('user_id');
                $table->string('employee_no', 64)->nullable();
                $table->string('display_name', 64);
                $table->string('email', 128)->nullable();
                $table->string('permission_level', 32)->default('employee');
                $table->unsignedBigInteger('primary_dept_id')->nullable();
                $table->unsignedTinyInteger('employment_status')->default(1);
                $table->string('remark', 255)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create('weixin_member_bind', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('iam_user_id')->nullable();
                $table->string('openid', 128);
                $table->string('unionid', 128)->nullable();
                $table->string('nickname', 64)->nullable();
                $table->string('avatar_url', 512)->nullable();
                $table->string('member_name', 64)->nullable();
                $table->string('bind_source', 16)->default('self');
                $table->unsignedBigInteger('bound_by_user_id')->nullable();
                $table->dateTime('bound_at')->nullable();
                $table->timestamps();
                $table->unique('user_id');
                $table->unique('openid');
            });

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create('weixin_follower', function (Blueprint $table): void {
                $table->id();
                $table->string('openid', 128);
                $table->string('unionid', 128)->nullable();
                $table->string('nickname', 64)->nullable();
                $table->string('avatar_url', 512)->nullable();
                $table->string('remark_name', 64)->nullable();
                $table->string('subscribe_status', 16)->default('subscribed');
                $table->string('source', 32)->default('inbound');
                $table->dateTime('last_interact_at')->nullable();
                $table->dateTime('profile_synced_at')->nullable();
                $table->timestamps();
                $table->unique('openid');
            });
    }

    public function test_confirm_binds_openid_to_member_without_touching_users_wechat(): void
    {
        $this->prepareTenantSqlite();

        $company = Company::query()->create([
            'name' => 'OA Bind Co',
            'code' => 'WX-OA-BIND-001',
            'provision_status' => 'ready',
        ]);
        CompanyWeixinConfig::query()->create([
            'company_id' => $company->id,
            'appid' => 'wx_app',
            'appsecret' => 'wx_secret',
            'token' => 'tok',
            'enable_visitor' => false,
            'enable_cube' => false,
        ]);

        IamUser::query()->create([
            'company_id' => $company->id,
            'user_id' => 88,
            'display_name' => 'Zhang San',
            'permission_level' => IamUser::PERMISSION_EMPLOYEE,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);

        Http::fake([
            'https://api.weixin.qq.com/sns/oauth2/access_token*' => Http::response([
                'access_token' => 'sns_token',
                'openid' => 'oa_openid_88',
                'scope' => 'snsapi_base',
            ], 200),
        ]);

        $ticket = app(WeixinMemberBindService::class)->createTicket(
            (int) $company->id,
            88,
            'https://app.example.com/user-center/weixin-oa-bind-callback',
        );

        $result = app(WeixinMemberBindService::class)->confirmByState($ticket['state'], 'code_abc');

        $this->assertTrue($result['bound']);
        $this->assertSame('oa_openid_88', $result['openid']);
        $this->assertSame('Zhang San', $result['member_name']);

        $this->assertTrue(
            WeixinMemberBind::query()->where('user_id', 88)->where('openid', 'oa_openid_88')->exists()
        );

        $names = app(WeixinMemberBindService::class)->mapMemberNamesByOpenids(['oa_openid_88']);
        $this->assertSame('Zhang San', $names['oa_openid_88']);
    }
}
