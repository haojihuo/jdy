<?php

namespace App\Billing\Invoice;

use App\Billing\Support\BillingException;
use Illuminate\Support\Facades\Storage;

/**
 * 发票文件（PDF / XML）：存本服务私有目录 storage/app/private/invoices/<企业>/<申请号>/，不走 oss-service
 * （product/06 P0：oss 按自增 id 读文件、不校验企业）。下载只经本服务的接口，按企业鉴权，文件名和路径都不对外暴露。
 * 注意：正式站是多台机器，上正式前要换成共享存储（见交接单）。
 */
final class InvoiceFiles
{
    public const MAX_PDF = 10 * 1024 * 1024;

    public static function assertPdf(string $bytes): void
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_PDF) {
            throw BillingException::invalid('INVOICE_PDF_INVALID', 'PDF 文件为空或超过 10MB');
        }
        if (! str_starts_with($bytes, '%PDF-')) {
            throw BillingException::invalid('INVOICE_PDF_INVALID', '上传的不是 PDF 文件');
        }
    }

    /** @return array{0: string, 1: string} [相对路径, sha256] */
    public static function put(int $companyId, string $applicationNo, string $kind, string $bytes): array
    {
        $sha = hash('sha256', $bytes);
        $ext = $kind === 'pdf' ? 'pdf' : 'xml';
        $no = preg_replace('/[^A-Za-z0-9]/', '', $applicationNo);
        $path = 'invoices/'.$companyId.'/'.$no.'/'.$kind.'-'.substr($sha, 0, 16).'.'.$ext;
        if (! Storage::disk('local')->put($path, $bytes)) {
            throw new BillingException('INVOICE_STORAGE_FAILED', '发票文件保存失败，请稍后重试', 500);
        }

        return [$path, $sha];
    }

    public static function get(string $path): ?string
    {
        if ($path === '' || str_contains($path, '..') || ! str_starts_with($path, 'invoices/')) {
            return null;
        }
        $disk = Storage::disk('local');

        return $disk->exists($path) ? $disk->get($path) : null;
    }

    public static function delete(?string $path): void
    {
        if ($path !== null && $path !== '' && str_starts_with($path, 'invoices/') && ! str_contains($path, '..')) {
            Storage::disk('local')->delete($path);
        }
    }
}
