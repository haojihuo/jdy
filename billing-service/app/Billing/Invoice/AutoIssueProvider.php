<?php

namespace App\Billing\Invoice;

/** 自动开票服务商接口（占位，H5 未接入任何一家；见 AutoIssuers） */
interface AutoIssueProvider
{
    /** 密钥、开票员登录等是否都已配好 */
    public function ready(): bool;

    /**
     * 开蓝票。成功返回 [invoice_no, issue_date(Y-m-d), total_cents, tax_cents, pdf(bytes|null), xml(bytes|null)]。
     *
     * @param  object  $application  invoice_applications 一行
     * @param  list<object>  $items  invoice_application_items
     * @return array<string, mixed>
     */
    public function issue(object $application, array $items): array;

    /** 全额红冲。返回红票信息，格式同 issue() @return array<string, mixed> */
    public function red(object $invoice, string $reason): array;
}
