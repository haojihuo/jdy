<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 企业名最多 128 个字：建企业、改名、企业认证都检查；名字没改的老企业不受影响 */
class Jdy2CompanyNameLimitTest extends TestCase
{
    use RefreshDatabase;

    private const TIP = '企业名称最多 128 个字，请改短一点';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('service.platform_company_id', 0);
        // 只测名字长度；谁能改由 Jdy2OrgGuard 自己的测试管
        $this->withoutMiddleware(\App\Http\Middleware\Jdy2OrgGuard::class);
    }

    private function company(string $name): Company
    {
        return Company::query()->create(['name' => $name, 'code' => 'NL-'.uniqid(), 'status' => Company::STATUS_ACTIVE]);
    }

    public function test_create_counts_characters_not_bytes(): void
    {
        $post = fn (string $n, string $c) => $this->postJson('/api/v1/companies', ['name' => $n, 'code' => $c, 'creator_user_id' => 42]);
        $post(str_repeat('企', 128), 'NL-1')->assertCreated();
        foreach (['企', 'a'] as $i => $ch) {
            $post(str_repeat($ch, 129), 'NL-2'.$i)->assertStatus(422)->assertJsonPath('errors.name.0', self::TIP);
        }
        $this->assertSame(1, Company::query()->count());
    }

    public function test_rename_is_limited(): void
    {
        $c = $this->company('短名字');
        $this->putJson('/api/v1/companies/'.$c->id, ['name' => str_repeat('企', 129)])->assertStatus(422)->assertJsonPath('errors.name.0', self::TIP);
        $this->assertSame('短名字', $c->fresh()->name);
        $this->putJson('/api/v1/companies/'.$c->id, ['name' => str_repeat('企', 128)])->assertOk();
    }

    public function test_company_with_old_long_name_can_still_edit_other_fields(): void
    {
        $long = str_repeat('a', 255);
        $c = $this->company($long);
        $this->putJson('/api/v1/companies/'.$c->id, ['contact' => '张三'])->assertOk();
        $this->putJson('/api/v1/companies/'.$c->id, ['name' => $long, 'address' => '某地'])->assertOk();
        $this->assertSame(['张三', '某地', $long], [$c->fresh()->contact, $c->fresh()->address, $c->fresh()->name]);
        // 换成另一个超长的不行，改短可以
        $this->putJson('/api/v1/companies/'.$c->id, ['name' => str_repeat('b', 200)])->assertStatus(422);
        $this->putJson('/api/v1/companies/'.$c->id, ['name' => '改短了'])->assertOk();
    }

    public function test_certification_name_is_limited_unless_unchanged(): void
    {
        $long = str_repeat('a', 200);
        $c = $this->company($long);
        $this->partialMock(\App\Domain\CompanyCert\CompanyCertService::class, fn ($m) => $m->shouldReceive('resolveAccess')->andReturn('edit'));
        $send = fn (string $n) => $this->withHeaders(['X-Company-Id' => (string) $c->id, 'X-User-Id' => '42'])
            ->postJson('/api/v1/company-cert/applications', ['action' => 'first_cert', 'source' => 'manual', 'company_name' => $n]);
        $send(str_repeat('企', 129))->assertStatus(422)->assertJsonPath('errors.company_name.0', self::TIP);
        $send($long)->assertStatus(422)->assertJsonMissingPath('errors.company_name');
        $send(str_repeat('企', 128))->assertStatus(422)->assertJsonMissingPath('errors.company_name');
    }
}
