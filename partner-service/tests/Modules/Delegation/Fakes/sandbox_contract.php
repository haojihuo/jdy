<?php

// G 包的 SandboxGateway 接口（契约 §7）还没交付时，测试用同签名的占位接口；G 交付后这里自动跳过。
namespace App\Modules\Sandbox\Contracts;

if (! interface_exists(SandboxGateway::class)) {
    interface SandboxGateway
    {
        public function create(int $delegationId, int $customerCompanyId, array $systemIds, bool $withSampleData): array;

        public function status(int $delegationId): array;

        public function snapshotForReview(int $delegationId, int $submissionId): array;

        public function precheckPublish(int $delegationId, int $submissionId): array;

        public function publish(int $delegationId, int $submissionId, array $options): array;

        public function rollback(int $delegationId): array;

        public function destroy(int $delegationId): void;
    }
}
