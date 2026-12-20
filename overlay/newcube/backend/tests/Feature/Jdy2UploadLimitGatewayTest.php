<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 网关单文件上限（overlay 新增文件）：默认按平台硬上限放行给 oss-service 判套餐；合同附件仍 20MB；转发内容不走样。
 * 跑法（网关目录下）：php artisan test --filter=Jdy2UploadLimitGatewayTest
 */
class Jdy2UploadLimitGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.oss_url' => 'http://oss.stub',
            'jdy2_dataplane.upload_max_mb' => 1024,
        ]);
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), 'users.stub')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'ops'], 200);
            }
            if (str_contains($request->url(), 'oss.stub')) {
                return Http::response(['id' => 91], 201);
            }

            return Http::response(['message' => 'down'], 500);
        });
    }

    private function upload(string $bizDomain, int $megabytes): TestResponse
    {
        $file = UploadedFile::fake()->createWithContent('attachment.pdf', '%PDF-1.4 jdy2-upload-body');
        $file->sizeToReport = $megabytes * 1048576;

        return $this->post('/api/v1/oss/files', ['biz_domain' => $bizDomain, 'file' => $file], ['Authorization' => 'Bearer up', 'Accept' => 'application/json']);
    }

    public function test_large_file_reaches_oss_with_its_content(): void
    {
        $this->upload('cube-form', 900)->assertStatus(201)->assertJsonPath('id', 91);
        Http::assertSent(fn (ClientRequest $r): bool => str_contains($r->url(), 'oss.stub')
            && str_contains($r->body(), 'jdy2-upload-body') && str_contains($r->body(), 'attachment.pdf'));
    }

    public function test_platform_cap_is_enforced_with_chinese_message(): void
    {
        $this->upload('cube-form', 1025)->assertStatus(422)->assertJsonPath('errors.file.0', '单个文件不能超过 1024MB');
        Http::assertNotSent(fn (ClientRequest $r): bool => str_contains($r->url(), 'oss.stub'));
    }

    public function test_contract_attachment_keeps_20mb(): void
    {
        $this->upload('company-contract', 21)->assertStatus(422);
        Http::assertNotSent(fn (ClientRequest $r): bool => str_contains($r->url(), 'oss.stub'));
    }
}
