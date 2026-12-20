<?php

namespace Tests\Feature;

use App\Domain\Oss\OssFileService;
use App\Models\OssFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 转账回单：不给永久地址、不落公开目录、凭口令走 raw；老文件（已在公开盘）照样读得到 */
class Jdy2BillingReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_receipt_is_private_and_readable_by_raw(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        config(['oss.raw_token' => 'rt']);
        $svc = app(OssFileService::class);
        $new = $svc->upload(['enterprise_id' => 33, 'biz_domain' => 'billing-receipt', 'biz_id' => 'RC1'], UploadedFile::fake()->image('a.png'));
        $this->assertSame('local', $new->bucket);
        $this->assertNull($svc->detail($new->id)['access_url']);
        Storage::disk('public')->put('33/old.png', 'OLD');
        $old = OssFile::query()->create(['bucket' => 'public', 'object_key' => '33/old.png', 'origin_filename' => 'old.png', 'mime_type' => 'image/png'] + $new->only(['enterprise_id', 'biz_domain', 'driver', 'size', 'checksum', 'visibility', 'status']));

        $this->get("/api/v1/oss/files/{$new->id}/raw", ['X-Oss-Raw-Token' => 'rt'])->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('OLD', $this->get("/api/v1/oss/files/{$old->id}/raw", ['X-Oss-Raw-Token' => 'rt'])->assertOk()->getContent());
        $this->get("/api/v1/oss/files/{$new->id}/raw")->assertStatus(403);
        $this->getJson("/api/v1/oss/files/{$new->id}/content")->assertStatus(403);

        // 别的文件不变：表单附件照样有静态地址、不走 raw
        $form = $svc->upload(['enterprise_id' => 33, 'biz_domain' => 'form', 'biz_id' => '1'], UploadedFile::fake()->image('b.png'));
        $this->assertNotNull($svc->detail($form->id)['access_url']);
        $this->get("/api/v1/oss/files/{$form->id}/raw", ['X-Oss-Raw-Token' => 'rt'])->assertStatus(404);
    }
}
