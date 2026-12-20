<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class OssUploadSizeLimitTest extends TestCase
{
    public function test_voucher_over_10mb_is_rejected(): void
    {
        $this->upload('company-contract-voucher', 10241)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    public function test_contract_over_20mb_is_rejected(): void
    {
        $this->upload('company-contract', 20481)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    public function test_files_over_40mb_are_rejected_for_contract_and_voucher(): void
    {
        $this->upload('company-contract', 40961)->assertStatus(422);
        $this->upload('company-contract-voucher', 40961)->assertStatus(422);
    }

    private function upload(string $bizDomain, int $kilobytes): \Illuminate\Testing\TestResponse
    {
        return $this->post('/api/v1/oss/files', [
            'enterprise_id' => 1,
            'biz_domain' => $bizDomain,
            'file' => UploadedFile::fake()->create('attachment.pdf', $kilobytes, 'application/pdf'),
        ], [
            'Accept' => 'application/json',
        ]);
    }
}
