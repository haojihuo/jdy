<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyWeixinDomainVerify;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WeixinDomainVerifyTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_requires_company_header(): void
    {
        $this->getJson('/api/v1/weixin/domain-verify')
            ->assertStatus(422)
            ->assertJsonPath('message', "\u{8bf7}\u{6c42}\u{5934}\u{7f3a}\u{5c11}\u{4f01}\u{4e1a} ID");
    }

    public function test_save_persists_and_returns_public_url(): void
    {
        config(['weixin.domain_verify_base_url' => 'https://cloud.example.com']);
        $company = $this->makeCompany('WX-DV-001');

        $this->withHeader('X-Company-Id', (string) $company->id)
            ->putJson('/api/v1/weixin/domain-verify', [
                'filename' => 'MP_verify_Ab12Cd34.txt',
                'content' => 'Ab12Cd34',
                'biz_type' => 'js_safe',
            ])
            ->assertOk()
            ->assertJsonPath('filename', 'MP_verify_Ab12Cd34.txt')
            ->assertJsonPath('content', 'Ab12Cd34')
            ->assertJsonPath('biz_type', 'js_safe')
            ->assertJsonPath('public_url', 'https://cloud.example.com/MP_verify_Ab12Cd34.txt');

        $this->assertDatabaseHas('company_weixin_domain_verify', [
            'company_id' => $company->id,
            'filename' => 'MP_verify_Ab12Cd34.txt',
            'content' => 'Ab12Cd34',
        ]);

        $this->withHeader('X-Company-Id', (string) $company->id)
            ->getJson('/api/v1/weixin/domain-verify')
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.filename', 'MP_verify_Ab12Cd34.txt');
    }

    public function test_save_overwrites_same_filename_for_same_company(): void
    {
        $company = $this->makeCompany('WX-DV-002');

        $payload = ['filename' => 'MP_verify_Same01.txt', 'content' => 'first'];
        $this->withHeader('X-Company-Id', (string) $company->id)
            ->putJson('/api/v1/weixin/domain-verify', $payload)
            ->assertOk();

        $this->withHeader('X-Company-Id', (string) $company->id)
            ->putJson('/api/v1/weixin/domain-verify', [...$payload, 'content' => 'second'])
            ->assertOk()
            ->assertJsonPath('content', 'second');

        $this->assertSame(1, CompanyWeixinDomainVerify::query()->count());
    }

    public function test_filename_taken_by_another_company_is_rejected(): void
    {
        $owner = $this->makeCompany('WX-DV-003');
        $other = $this->makeCompany('WX-DV-004');

        $this->withHeader('X-Company-Id', (string) $owner->id)
            ->putJson('/api/v1/weixin/domain-verify', [
                'filename' => 'MP_verify_Taken01.txt',
                'content' => 'owner-content',
            ])
            ->assertOk();

        $this->withHeader('X-Company-Id', (string) $other->id)
            ->putJson('/api/v1/weixin/domain-verify', [
                'filename' => 'MP_verify_Taken01.txt',
                'content' => 'other-content',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('filename');

        $this->assertDatabaseHas('company_weixin_domain_verify', [
            'company_id' => $owner->id,
            'content' => 'owner-content',
        ]);
    }

    public function test_invalid_filename_is_rejected(): void
    {
        $company = $this->makeCompany('WX-DV-005');

        $this->withHeader('X-Company-Id', (string) $company->id)
            ->putJson('/api/v1/weixin/domain-verify', [
                'filename' => 'verify.txt',
                'content' => 'whatever',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('filename');
    }

    public function test_public_file_returns_plain_text_without_auth(): void
    {
        $company = $this->makeCompany('WX-DV-006');

        CompanyWeixinDomainVerify::query()->create([
            'company_id' => $company->id,
            'filename' => 'MP_verify_Public01.txt',
            'content' => 'public-body',
            'biz_type' => 'general',
        ]);

        $response = $this->get('/api/v1/weixin/domain-verify/file/MP_verify_Public01.txt');

        $response->assertOk();
        $this->assertStringContainsString('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertSame('public-body', $response->getContent());
    }

    public function test_public_file_returns_404_for_unknown_filename(): void
    {
        $this->get('/api/v1/weixin/domain-verify/file/MP_verify_Missing01.txt')
            ->assertStatus(404);
    }

    public function test_delete_removes_only_own_record(): void
    {
        $company = $this->makeCompany('WX-DV-007');
        $other = $this->makeCompany('WX-DV-008');

        $row = CompanyWeixinDomainVerify::query()->create([
            'company_id' => $company->id,
            'filename' => 'MP_verify_Delete01.txt',
            'content' => 'to-delete',
            'biz_type' => 'general',
        ]);

        $this->withHeader('X-Company-Id', (string) $other->id)
            ->deleteJson('/api/v1/weixin/domain-verify/'.$row->id)
            ->assertStatus(404);

        $this->withHeader('X-Company-Id', (string) $company->id)
            ->deleteJson('/api/v1/weixin/domain-verify/'.$row->id)
            ->assertOk();

        $this->assertDatabaseMissing('company_weixin_domain_verify', ['id' => $row->id]);
    }

    private function makeCompany(string $code): Company
    {
        return Company::query()->create([
            'name' => 'Domain Verify Co '.$code,
            'code' => $code,
        ]);
    }
}
