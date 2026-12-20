<?php

namespace App\Billing\Payments;

use App\Billing\Launch\LaunchService;
use App\Billing\Support\BillingException;
use Illuminate\Support\Facades\DB;

/**
 * 在线渠道（微信、支付宝扫码付）的公共部分。
 * 收款资料来自平台端「上线准备」（加密存库）；没填、没测试通过、被停用 → enabled()=false，客户侧看不到这种付款方式。
 * 查单、退款、关单按下单时那一版资料（payments.channel_rev）走，换商户号不影响老单子。
 */
abstract class OnlineChannel implements PaymentChannel
{
    public function __construct(protected readonly LaunchService $launch) {}

    public function enabled(): bool
    {
        return $this->launch->active($this->code()) !== null && $this->notifyUrl() !== '';
    }

    public function create(array $payment): array
    {
        $cfg = $this->launch->active($this->code());
        if ($cfg === null) {
            throw BillingException::channelNotEnabled($this->code());
        }
        try {
            $qr = $this->place($cfg['values'], $payment);
        } catch (ChannelException $e) {
            throw new BillingException('CHANNEL_ERROR', $this->name().'暂时下不了单，请稍后再试或换一种付款方式', 502, ['channel' => $this->code(), 'reason' => $e->reason]);
        }

        return ['mode' => 'QR', 'qr_text' => $qr, 'channel' => $this->code(), 'channel_rev' => $cfg['rev'], 'expires_at' => $payment['expires_at']];
    }

    public function query(string $payNo): array
    {
        return $this->lookup($this->valuesFor($payNo), $payNo);
    }

    /** 关单前先问一句付没付：客户赶在最后一刻付了、回调又没到的，先入账，就不会被当成没付关掉 */
    public function close(string $payNo): bool
    {
        if (app(OnlinePayments::class)->sync($payNo) === 'PAID') {
            return false;
        }
        $this->cancel($this->valuesFor($payNo), $payNo);

        return true;
    }

    public function refund(string $payNo, string $refundNo, int $amountCents, string $reason): array
    {
        $total = (int) DB::table('payments')->where('pay_no', $payNo)->value('amount_cents');

        return ['mode' => 'ONLINE', 'refund_no' => $refundNo, 'amount_cents' => $amountCents]
            + $this->sendRefund($this->valuesFor($payNo), $payNo, $refundNo, $amountCents, $total, $reason);
    }

    /** @return array{status: string, error: ?string} */
    public function queryRefund(string $payNo, string $refundNo): array
    {
        return $this->lookupRefund($this->valuesFor($payNo), $payNo, $refundNo);
    }

    public function verifyNotify(array $headers, string $body): ?array
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        foreach ($this->launch->everActive($this->code()) as $cfg) {
            $r = $this->parseNotify($cfg['values'], $headers, $body);
            if ($r !== null) {
                return $r;
            }
        }

        return null;
    }

    /** 收过款（哪怕现在停用了）就还要认回调 */
    public function acceptsNotify(): bool
    {
        return $this->launch->everActive($this->code()) !== [];
    }

    public function downloadBill(string $date): array
    {
        return [];
    }

    public function notifyUrl(): string
    {
        $base = rtrim((string) config('billing.launch.public_base_url'), '/');

        return $base === '' ? '' : $base.'/api/v1/pay/notify/'.strtolower($this->code());
    }

    /** 只有非正式环境能改接口地址（模拟网关）；正式环境永远是官方地址 */
    protected function baseUrl(string $official): string
    {
        $override = (string) config('billing.channels.'.$this->code().'.base_url', '');

        return $override !== '' && ! app()->isProduction() ? rtrim($override, '/') : $official;
    }

    /** @return array<string, string> */
    private function valuesFor(string $payNo): array
    {
        $rev = (int) DB::table('payments')->where('pay_no', $payNo)->value('channel_rev');
        $cfg = $rev > 0 ? $this->launch->revision($rev, $this->code()) : $this->launch->active($this->code());
        if ($cfg === null) {
            throw new ChannelException('CONFIG_UNREADABLE', $this->name().'的收款资料读不出来', false);
        }

        return $cfg['values'];
    }

    abstract public function name(): string;

    /**
     * 测试这份资料能不能收款：真的下一张 1 分钱的单（不给任何人看二维码，没人能付），再马上关掉。不会产生扣款。
     *
     * @param  array<string, string>  $v
     */
    abstract public function probe(#[\SensitiveParameter] array $v): string;

    /** @return string 二维码内容 */
    abstract protected function place(#[\SensitiveParameter] array $v, array $payment): string;

    /** @return array{paid: bool, channel_trade_no: ?string, amount_cents: ?int} */
    abstract protected function lookup(#[\SensitiveParameter] array $v, string $payNo): array;

    abstract protected function cancel(#[\SensitiveParameter] array $v, string $payNo): void;

    /** @return array{status: string, error: ?string} SUCCESS / PROCESSING / CLOSED（没退成，钱没动）/ ABNORMAL（要人工处理） */
    abstract protected function sendRefund(#[\SensitiveParameter] array $v, string $payNo, string $refundNo, int $amount, int $total, string $reason): array;

    /** @return array{status: string, error: ?string} 查不到这笔退款时 status = NOT_FOUND */
    abstract protected function lookupRefund(#[\SensitiveParameter] array $v, string $payNo, string $refundNo): array;

    /** @param array<string, string> $headers 小写头名 */
    abstract protected function parseNotify(#[\SensitiveParameter] array $v, array $headers, string $body): ?array;
}
