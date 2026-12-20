<?php

namespace App\Billing\Payments;

/**
 * 支付渠道插件接口（§6）。主流程只认这个接口，新增渠道只加插件和配置，不改主流程（09 §7）。
 */
interface PaymentChannel
{
    public function code(): string;

    /** 配置齐了没有。没配齐的渠道下单时返回 CHANNEL_NOT_ENABLED（D9） */
    public function enabled(): bool;

    /**
     * 创建支付：对公转账返回收款账户；在线渠道返回前端拉起支付要的参数。
     *
     * @param  array{pay_no:string, amount_cents:int, subject:string, company_id:int, expires_at:string}  $payment
     * @return array<string, mixed>
     */
    public function create(array $payment): array;

    /**
     * 主动查单。返回 ['paid'=>bool, 'channel_trade_no'=>?string, 'amount_cents'=>?int]
     *
     * @return array<string, mixed>
     */
    public function query(string $payNo): array;

    /**
     * 验回调签名并解析。验不过返回 null；验过返回 ['pay_no'=>, 'channel_trade_no'=>, 'amount_cents'=>, 'paid'=>bool, 'ack'=>回给渠道的报文]
     *
     * @param  array<string, string>  $headers
     * @return array<string, mixed>|null
     */
    public function verifyNotify(array $headers, string $body): ?array;

    public function close(string $payNo): bool;

    /**
     * 退款。线下渠道（对公转账 / 后台入账）由财务人工原路退回，返回 ['mode'=>'MANUAL']。
     *
     * @return array<string, mixed>
     */
    public function refund(string $payNo, string $refundNo, int $amountCents, string $reason): array;

    /** 下载对账单（某天）。线下渠道没有，返回空数组 */
    public function downloadBill(string $date): array;
}
