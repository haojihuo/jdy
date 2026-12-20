<?php

namespace App\Http\Controllers;

use App\Billing\AuditLogger;
use App\Billing\Invoice\InvoiceService;
use App\Billing\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 企业端开票（费用中心 → 发票）。路由挂 billing.finance：企业超级管理员，或超管在费用中心设置里指定的财务管理员。
 * 企业号只从网关盖的 X-Company-Id 取，请求体里的一概不看；别家企业的抬头、申请、发票一律按「不存在」处理。
 */
class InvoiceController extends Controller
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly AuditLogger $audit,
    ) {}

    public function summary(Request $request): JsonResponse
    {
        return Api::ok($this->invoices->enterpriseSummary($this->cid($request)));
    }

    public function sources(Request $request): JsonResponse
    {
        return Api::ok(['items' => $this->invoices->sources($this->cid($request))]);
    }

    public function titles(Request $request): JsonResponse
    {
        return Api::ok(['items' => $this->invoices->titles($this->cid($request))]);
    }

    public function storeTitle(Request $request): JsonResponse
    {
        $t = $this->invoices->saveTitle($this->cid($request), null, $this->titleInput($request), $this->uid($request));
        $this->audit->log($request, 'invoice.title.create', 'invoice_title', $t['id'], null, $t);

        return Api::ok($t);
    }

    public function updateTitle(Request $request, int $id): JsonResponse
    {
        $t = $this->invoices->saveTitle($this->cid($request), $id, $this->titleInput($request), $this->uid($request));
        $this->audit->log($request, 'invoice.title.update', 'invoice_title', $id, null, $t);

        return Api::ok($t);
    }

    public function deleteTitle(Request $request, int $id): JsonResponse
    {
        $this->invoices->deleteTitle($this->cid($request), $id);
        $this->audit->log($request, 'invoice.title.delete', 'invoice_title', $id, null, null);

        return Api::ok(['deleted' => true]);
    }

    public function defaultTitle(Request $request, int $id): JsonResponse
    {
        $this->invoices->makeDefault($this->cid($request), $id);

        return Api::ok(['items' => $this->invoices->titles($this->cid($request))]);
    }

    public function applications(Request $request): JsonResponse
    {
        return Api::ok($this->invoices->list($this->cid($request), $request->only(['status', 'page', 'per_page', 'keyword'])));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return Api::ok($this->invoices->show($this->cid($request), $id));
    }

    public function apply(Request $request): JsonResponse
    {
        $in = $request->validate([
            'title_id' => 'required|integer|min:1',
            'invoice_type' => 'required|string|max:24',
            'source_nos' => 'required|array|min:1|max:100',
            'source_nos.*' => 'required|string|max:40',
            'email' => 'sometimes|nullable|string|max:120',
            'remark' => 'sometimes|nullable|string|max:200',
        ]);
        $key = trim((string) $request->headers->get('Idempotency-Key', ''));
        $out = $this->invoices->apply($this->cid($request), $this->uid($request), $in, $key !== '' ? 'ent:'.$this->cid($request).':'.mb_substr($key, 0, 100) : null);
        $this->audit->log($request, 'invoice.apply', 'invoice_application', $out['application_no'], null, ['amount_cents' => $out['amount_cents'], 'type' => $out['invoice_type'], 'status' => $out['status'], 'sources' => array_column($out['items'] ?? [], 'source_no')]);

        return Api::ok($out);
    }

    public function withdraw(Request $request, int $id): JsonResponse
    {
        $out = $this->invoices->withdraw($this->cid($request), $id, $this->uid($request));
        $this->audit->log($request, 'invoice.withdraw', 'invoice_application', $out['application_no'], null, ['status' => $out['status']]);

        return Api::ok($out);
    }

    public function file(Request $request, int $id, string $kind): Response
    {
        [$bytes, $type, $name] = $this->invoices->file($this->cid($request), $id, $kind);
        $this->audit->log($request, 'invoice.download', 'invoice', $id, null, ['kind' => $kind]);

        return self::download($bytes, $type, $name);
    }

    public static function download(string $bytes, string $type, string $name): Response
    {
        return response($bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => 'attachment; filename="invoice.'.pathinfo($name, PATHINFO_EXTENSION).'"; filename*=UTF-8\'\''.rawurlencode($name),
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, mixed> */
    private function titleInput(Request $request): array
    {
        return $request->validate([
            'title_type' => 'required|string|in:enterprise,personal',
            'name' => 'required|string|max:128',
            'tax_no' => 'sometimes|nullable|string|max:32',
            'address' => 'sometimes|nullable|string|max:200',
            'phone' => 'sometimes|nullable|string|max:40',
            'bank_name' => 'sometimes|nullable|string|max:100',
            'bank_account' => 'sometimes|nullable|string|max:40',
            'email' => 'sometimes|nullable|string|max:120',
            'is_default' => 'sometimes|boolean',
        ]);
    }

    private function cid(Request $request): int
    {
        return (int) $request->attributes->get('company_id');
    }

    private function uid(Request $request): int
    {
        return (int) $request->attributes->get('user_id');
    }
}
