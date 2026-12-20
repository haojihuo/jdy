<?php

namespace App\Domain\Guide\Config;

use App\Domain\PlatformContent\ContentAudit;
use Illuminate\Http\Request;

/** 发起这次请求的人。staffId 只在网关验过他本人的二次验证后才有（X-Ops-Verified 由网关重写，浏览器带的会被丢掉）。 */
final class Caller
{
    private function __construct(
        public readonly int $companyId,
        public readonly int $userId,
        public readonly ?string $name,
        public readonly ?int $verifiedStaffId,
        public readonly PlatformApi $api,
        public readonly Request $request,
    ) {}

    public static function from(Request $request): self
    {
        $staff = (int) $request->headers->get('X-Ops-Verified', 0);

        return new self((int) $request->headers->get('X-Company-Id', 0), max(0, (int) $request->headers->get('X-User-Id', 0)), ContentAudit::userName($request), $staff > 0 ? $staff : null, PlatformApi::from($request), $request);
    }
}
