<?php

namespace App\Http\Middleware;

use App\Jdy2Billing\BillingDenied;
use App\Jdy2Billing\StorageQuota;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：上传前按 billing 权益检查单文件大小、企业总存储（契约 §3 single_file_mb、storage_mb）。
 * 由 Jdy2BillingServiceProvider 挂到 POST /api/v1/oss/files，排在 Jdy2OssServiceGuard（api 组）之后：
 * 那里已经核对过 enterprise_id 与 X-Company-Id 一致，这里直接用 enterprise_id（内部调用没有企业头时也能算到企业上）。
 * 拒绝时原样回 billing 的状态码和 body（402 QUOTA_EXCEEDED），前端弹「额度不足」。
 */
class Jdy2BillingOssQuota
{
    public function handle(Request $request, Closure $next): Response
    {
        $file = $request->file('file');
        $companyId = (int) $request->input('enterprise_id', 0);
        if ($file instanceof UploadedFile && $file->isValid() && $companyId > 0) {
            try {
                StorageQuota::check($file, $companyId, (int) $request->headers->get('X-User-Id', 0));
            } catch (BillingDenied $e) {
                return $e->render();
            }
        }

        return $next($request);
    }
}
