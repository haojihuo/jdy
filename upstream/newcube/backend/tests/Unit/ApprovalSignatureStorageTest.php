<?php

namespace Tests\Unit;

use App\LowCode\OssEngine\OssFileService;
use Tests\TestCase;

class ApprovalSignatureStorageTest extends TestCase
{
    public function test_new_signature_uses_private_disk_and_hides_permanent_url(): void
    {
        $service = new OssFileService;

        $this->assertSame('local', $service->resolveStorageDisk('local', 'approval-signature'));
        $this->assertTrue($service->hidesPermanentAccessUrl('approval-signature'));
    }

    public function test_other_uploads_stay_on_the_public_disk(): void
    {
        $service = new OssFileService;

        $this->assertSame('public', $service->resolveStorageDisk('local', 'cube-form'));
        $this->assertFalse($service->hidesPermanentAccessUrl('cube-form'));
    }
}
