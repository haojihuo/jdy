<?php

namespace Tests\Unit;

use App\Domain\Oss\OssFileService;
use App\Domain\Oss\StoragePolicyResolver;
use Tests\TestCase;

class ApprovalSignatureStorageTest extends TestCase
{
    public function test_new_signature_uses_private_disk_and_hides_permanent_url(): void
    {
        $service = new OssFileService(new StoragePolicyResolver);

        $this->assertSame('local', $service->resolveStorageDisk('local', 'approval-signature'));
        $this->assertTrue($service->hidesPermanentAccessUrl('approval-signature'));
    }

    public function test_other_uploads_stay_on_the_public_disk(): void
    {
        $service = new OssFileService(new StoragePolicyResolver);

        $this->assertSame('public', $service->resolveStorageDisk('local', 'cube-form'));
        $this->assertFalse($service->hidesPermanentAccessUrl('cube-form'));
        $this->assertTrue($service->hidesPermanentAccessUrl('company-contract'));
    }

    public function test_object_driver_keeps_object_disk(): void
    {
        $service = new OssFileService(new StoragePolicyResolver);

        $this->assertSame('s3', $service->resolveStorageDisk('object', 'approval-signature'));
    }
}
