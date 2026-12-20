<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ContractAttachmentTypeTest extends TestCase
{
    public function test_executable_renamed_to_pdf_jpg_or_png_is_rejected(): void
    {
        $exe = "MZ\x90\x00\x03\x00\x00\x00";

        $this->upload('company-contract', 'test.pdf', $exe)->assertStatus(422)->assertJsonValidationErrors(['file']);
        $this->upload('company-contract-voucher', 'test.jpg', $exe)->assertStatus(422);
        $this->upload('company-contract', 'test.png', $exe)->assertStatus(422);
    }

    public function test_text_renamed_to_pdf_is_rejected(): void
    {
        $this->upload('company-contract', 'notes.pdf', 'hello plain text')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    private function upload(string $bizDomain, string $name, string $content): \Illuminate\Testing\TestResponse
    {
        return $this->post('/api/v1/oss/files', [
            'enterprise_id' => 1,
            'biz_domain' => $bizDomain,
            'file' => UploadedFile::fake()->createWithContent($name, $content),
        ], [
            'Accept' => 'application/json',
        ]);
    }
}
