<?php

namespace App\Http\Controllers\Admin;

use App\Billing\AuditLogger;
use App\Billing\Invoice\InvoiceService;
use App\Billing\Invoice\InvoiceSettings;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\InvoiceController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * 平台端开票（平台管理 → 财务审核 → 开票）：开票配置、审核台（通过 / 驳回）、上传发票（XML 核对）、红冲、下载。
 * 权限见 RequireInvoicePlatform；所有写操作记审计。
 */
class InvoiceAdminController extends Controller
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly InvoiceSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    public function settings(): JsonResponse
    {
        return Api::ok($this->settings->present());
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $version = $request->input('version');
        if (! is_int($version) || $version < 0) {
            throw BillingException::invalid('VERSION_REQUIRED', '请刷新页面后再保存');
        }
        $values = $request->input('values');
        if (! is_array($values)) {
            throw BillingException::invalid('INVOICE_SETTINGS_INVALID', '配置内容不对');
        }
        $name = mb_substr(trim(rawurldecode((string) $request->headers->get('X-Operator-Name', ''))), 0, 64);
        [$before, $after] = $this->settings->save($version, $values, (int) $request->attributes->get('user_id'), $name);
        $this->audit->log($request, 'invoice.settings.save', 'invoice_settings', 1, $before, $after);

        return Api::ok($this->settings->present());
    }

    public function counts(): JsonResponse
    {
        return Api::ok($this->invoices->adminCounts());
    }

    public function applications(Request $request): JsonResponse
    {
        return Api::ok($this->invoices->list(null, $request->only(['status', 'page', 'per_page', 'keyword', 'company_id'])));
    }

    public function show(int $id): JsonResponse
    {
        return Api::ok($this->invoices->show(null, $id));
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $out = $this->invoices->approve($id, (int) $request->attributes->get('user_id'));
        $this->audit->log($request, 'invoice.approve', 'invoice_application', $out['application_no'], null, ['status' => $out['status']]);

        return Api::ok($out);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $out = $this->invoices->reject($id, (int) $request->attributes->get('user_id'), (string) $request->input('reason', ''));
        $this->audit->log($request, 'invoice.reject', 'invoice_application', $out['application_no'], null, ['status' => $out['status'], 'reason' => $out['reject_reason']]);

        return Api::ok($out);
    }

    public function issue(Request $request, int $id): JsonResponse
    {
        $pdf = $this->bytes($request->file('pdf'), 'PDF');
        $xml = $this->bytes($request->file('xml'), 'XML');
        try {
            $out = $this->invoices->issue($id, (int) $request->attributes->get('user_id'), $pdf, $xml);
        } catch (BillingException $e) {
            $this->audit->log($request, 'invoice.issue.rejected', 'invoice_application', $id, null, ['code' => $e->errorCode, 'checks' => $e->data['checks'] ?? null]);
            throw $e;
        }
        $inv = $out['invoices'][0] ?? null;
        $this->audit->log($request, 'invoice.issue', 'invoice_application', $out['application_no'], null, ['invoice_no' => $inv['invoice_no'] ?? null, 'total_cents' => $inv['total_cents'] ?? null]);

        return Api::ok($out);
    }

    public function red(Request $request, int $id): JsonResponse
    {
        $in = $request->validate([
            'red_invoice_no' => 'sometimes|nullable|string|max:32',
            'red_confirm_no' => 'sometimes|nullable|string|max:64',
            'red_issue_date' => 'sometimes|nullable|date_format:Y-m-d',
            'reason' => 'required|string|max:255',
        ]);
        $xml = $request->file('xml') !== null ? $this->bytes($request->file('xml'), 'XML') : null;
        $pdf = $request->file('pdf') !== null ? $this->bytes($request->file('pdf'), 'PDF') : null;
        $out = $this->invoices->red($id, (int) $request->attributes->get('user_id'), $in, $xml, $pdf);
        $this->audit->log($request, 'invoice.red', 'invoice', $id, null, ['application_no' => $out['application_no'], 'red_invoice_no' => $in['red_invoice_no'] ?? null, 'reason' => $in['reason']]);

        return Api::ok($out);
    }

    public function file(Request $request, int $id, string $kind): Response
    {
        [$bytes, $type, $name] = $this->invoices->file(null, $id, $kind);
        $this->audit->log($request, 'invoice.download', 'invoice', $id, null, ['kind' => $kind, 'side' => 'platform']);

        return InvoiceController::download($bytes, $type, $name);
    }

    private function bytes(mixed $file, string $what): string
    {
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            throw BillingException::invalid('INVOICE_FILE_REQUIRED', '请上传发票 '.$what.' 文件');
        }
        if ($file->getSize() > 10 * 1024 * 1024) {
            throw BillingException::invalid('INVOICE_FILE_TOO_LARGE', $what.' 文件不能超过 10MB');
        }

        return (string) file_get_contents($file->getRealPath());
    }
}
