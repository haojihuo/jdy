<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OssUploadSizeLimitTest extends TestCase
{
    public function test_voucher_over_10mb_is_rejected_without_forwarding(): void
    {
        $this->fakeRemotes();

        $this->upload('company-contract-voucher', 10241)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'oss.stub'));
    }

    public function test_contract_over_20mb_is_rejected_without_forwarding(): void
    {
        $this->fakeRemotes();

        $this->upload('company-contract', 20481)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'oss.stub'));
    }

    public function test_files_over_40mb_are_rejected_for_contract_and_voucher(): void
    {
        $this->fakeRemotes();

        $this->upload('company-contract', 40961)->assertStatus(422);
        $this->upload('company-contract-voucher', 40961)->assertStatus(422);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'oss.stub'));
    }

    public function test_voucher_at_10mb_is_forwarded(): void
    {
        $this->fakeRemotes();

        $this->upload('company-contract-voucher', 10240)->assertStatus(201);

        $this->assertOssForwarded();
    }

    public function test_contract_at_20mb_is_forwarded(): void
    {
        $this->fakeRemotes();

        $this->upload('company-contract', 20480)->assertStatus(201);

        $this->assertOssForwarded();
    }

    public function test_other_biz_domain_keeps_the_20mb_limit(): void
    {
        $this->fakeRemotes();

        $this->upload('cube-form', 15 * 1024)->assertStatus(201);

        $this->assertOssForwarded();
    }

    private function fakeRemotes(): void
    {
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.oss_url' => 'http://oss.stub',
        ]);

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();

            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response([
                    'user_id' => 5,
                    'company_id' => 12,
                    'username' => 'ops',
                ], 200);
            }

            if (str_contains($url, 'oss.stub') && str_contains($url, '/api/v1/oss/files')) {
                return Http::response(['id' => 91], 201);
            }

            return Http::response(['message' => 'upstream down'], 500);
        });
    }

    private function upload(string $bizDomain, int $kilobytes): \Illuminate\Testing\TestResponse
    {
        $file = UploadedFile::fake()->createWithContent('attachment.pdf', '%PDF-1.4');
        $file->sizeToReport = $kilobytes * 1024;

        return $this->post('/api/v1/oss/files', [
            'biz_domain' => $bizDomain,
            'file' => $file,
        ], [
            'Authorization' => 'Bearer oss-size-'.$bizDomain,
            'Accept' => 'application/json',
        ]);
    }

    private function assertOssForwarded(): void
    {
        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            return $request->method() === 'POST'
                && str_contains($request->url(), 'http://oss.stub/api/v1/oss/files');
        });
    }
}
