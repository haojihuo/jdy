<?php

namespace App\Http\Controllers;

use App\Tenant\SandboxGrant;
use Illuminate\Http\JsonResponse;

/**
 * 沙箱销毁后收回 jdy2_installer_rw 对该沙箱租户库的逐库授权（K 包；G.md「销毁后授权不会撤销」）。
 * partner-service 的 SandboxService::destroy 在 company-service 删库之后调。授权助手的 revoke 不查沙箱登记
 * （销毁后登记行已带 destroyed_at），对没有逐库授权的库也返回 OK，所以重复调用幂等。
 */
class SandboxGrantController
{
    public function __construct(private readonly SandboxGrant $grants) {}

    public function revoke(int $companyId): JsonResponse
    {
        $this->grants->revoke($companyId);

        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => ['company_id' => $companyId, 'revoked' => true]]);
    }
}
