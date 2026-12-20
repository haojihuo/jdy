<?php

namespace App\Modules\Coop\Services;

/**
 * 给 A 的文件代理（/api/v1/partner/files/{id}）用的判定入口：D 模块里的文件（主页、资质、案例、需求附件、合同、会话文件）能不能看、要不要水印。
 * A 在自己的归属校验没命中时调用：app(CoopFileAccess::class)->canView($fileId, $companyId, $userId, $platformAdmin)。
 */
final class CoopFileAccess
{
    /** @return array{allowed:bool, watermark:bool} */
    public function canView(string $fileId, int $companyId, int $userId, bool $platformAdmin): array
    {
        return app(LinkageService::class)->fileAccess($fileId, $companyId, $platformAdmin);
    }
}
