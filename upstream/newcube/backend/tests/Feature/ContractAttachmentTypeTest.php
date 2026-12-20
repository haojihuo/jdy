<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContractAttachmentTypeTest extends TestCase
{
    private const TYPE_MESSAGE = "\u{6587}\u{4EF6}\u{683C}\u{5F0F}\u{4E0E}\u{5B9E}\u{9645}\u{5185}\u{5BB9}\u{4E0D}\u{4E00}\u{81F4}\u{FF0C}\u{8BF7}\u{4E0A}\u{4F20}\u{6709}\u{6548}\u{7684} PDF\u{3001}JPG\u{3001}PNG \u{6216} WEBP \u{6587}\u{4EF6}";

    public function test_real_pdf_jpeg_and_png_are_forwarded(): void
    {
        $this->fakeRemotes();

        $this->upload('company-contract', 'contract.pdf', "%PDF-1.4\n")->assertStatus(201);
        $this->upload('company-contract-voucher', 'photo.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00")->assertStatus(201);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $this->upload('company-contract', 'photo.png', $png)->assertStatus(201);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'oss.stub'));
    }

    public function test_executable_renamed_to_pdf_jpg_or_png_is_rejected_without_forwarding(): void
    {
        $this->fakeRemotes();
        $exe = "MZ\x90\x00\x03\x00\x00\x00";

        $this->upload('company-contract', 'test.pdf', $exe, 'application/pdf')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file'])
            ->assertJsonPath('errors.file.0', self::TYPE_MESSAGE);
        $this->upload('company-contract-voucher', 'test.jpg', $exe, 'image/jpeg')->assertStatus(422);
        $this->upload('company-contract', 'test.png', $exe, 'image/png')->assertStatus(422);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'oss.stub'));
    }

    public function test_text_renamed_to_pdf_and_empty_pdf_are_rejected(): void
    {
        $this->fakeRemotes();

        $this->upload('company-contract', 'notes.pdf', 'hello plain text')->assertStatus(422);
        $this->upload('company-contract-voucher', 'empty.pdf', '')->assertStatus(422);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'oss.stub'));
    }

    public function test_oversize_real_pdf_is_still_rejected_by_the_size_rule(): void
    {
        $this->fakeRemotes();

        $file = UploadedFile::fake()->createWithContent('contract.pdf', "%PDF-1.4\n");
        $file->sizeToReport = 20481 * 1024;

        $this->post('/api/v1/oss/files', [
            'biz_domain' => 'company-contract',
            'file' => $file,
        ], [
            'Authorization' => 'Bearer contract-type',
            'Accept' => 'application/json',
        ])->assertStatus(422)->assertJsonValidationErrors(['file']);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'oss.stub'));
    }

    public function test_other_biz_domain_does_not_require_contract_mime(): void
    {
        $this->fakeRemotes();

        $this->upload('cube-form', 'sheet.bin', "MZ\x90\x00")->assertStatus(201);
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

    private function upload(
        string $bizDomain,
        string $name,
        string $content,
        ?string $clientMime = null,
    ): \Illuminate\Testing\TestResponse {
        $file = UploadedFile::fake()->createWithContent($name, $content);
        if ($clientMime !== null) {
            $file->mimeType($clientMime);
        }

        return $this->post('/api/v1/oss/files', [
            'biz_domain' => $bizDomain,
            'file' => $file,
        ], [
            'Authorization' => 'Bearer contract-type-'.$bizDomain,
            'Accept' => 'application/json',
        ]);
    }
}
