<?php

namespace App\Billing\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * ALIPAY：支付宝开放平台 · 当面付（扫码付，alipay.trade.precreate），RSA2 + 公钥模式。
 * 资料：app_id、private_key（应用私钥）、alipay_public_key（支付宝公钥，不是应用公钥）。
 */
class AlipayChannel extends OnlineChannel
{
    private const GATEWAY = 'https://openapi.alipay.com/gateway.do';

    public function code(): string
    {
        return 'ALIPAY';
    }

    public function name(): string
    {
        return '支付宝';
    }

    public function probe(#[\SensitiveParameter] array $v): string
    {
        if ($this->notifyUrl() === '') {
            throw new ChannelException('NO_PUBLIC_URL', '服务器还没配置对外网址，支付宝没法把付款结果通知过来，请联系技术人员', false);
        }
        $no = 'LT'.now()->format('YmdHis').random_int(100000, 999999);
        $this->place($v, ['pay_no' => $no, 'amount_cents' => 1, 'subject' => '上线准备测试单（自动关闭）', 'company_id' => 0, 'expires_at' => now()->addMinutes(5)->toIso8601String()]);
        $this->cancel($v, $no);

        return '已连上支付宝：下单、验签、关单都正常，没有产生扣款。';
    }

    protected function place(#[\SensitiveParameter] array $v, array $payment): string
    {
        $r = $this->call($v, 'alipay.trade.precreate', [
            'out_trade_no' => $payment['pay_no'], 'total_amount' => self::yuan((int) $payment['amount_cents']), 'subject' => mb_substr((string) $payment['subject'], 0, 100),
            'time_expire' => Carbon::parse($payment['expires_at'])->setTimezone('Asia/Shanghai')->format('Y-m-d H:i:s'),
        ], true);
        if ((string) ($r['qr_code'] ?? '') === '' || (string) ($r['out_trade_no'] ?? '') !== $payment['pay_no']) {
            throw new ChannelException('NO_QR', '支付宝没有返回付款二维码');
        }

        return (string) $r['qr_code'];
    }

    protected function lookup(#[\SensitiveParameter] array $v, string $payNo): array
    {
        $r = $this->call($v, 'alipay.trade.query', ['out_trade_no' => $payNo], false, ['ACQ.TRADE_NOT_EXIST']);
        $cents = self::cents($r['total_amount'] ?? null);
        $ok = in_array($r['trade_status'] ?? '', ['TRADE_SUCCESS', 'TRADE_FINISHED'], true) && (string) ($r['out_trade_no'] ?? '') === $payNo && $cents !== null;

        return ['paid' => $ok, 'channel_trade_no' => $ok ? (string) ($r['trade_no'] ?? '') : null, 'amount_cents' => $ok ? $cents : null];
    }

    protected function cancel(#[\SensitiveParameter] array $v, string $payNo): void
    {
        // 客户没扫过码，支付宝那边就没有这笔交易，关不了也不用关（二维码到点自动失效）
        $this->call($v, 'alipay.trade.close', ['out_trade_no' => $payNo], false, ['ACQ.TRADE_NOT_EXIST', 'ACQ.REASON_TRADE_STATUS_INVALID', 'ACQ.TRADE_STATUS_ERROR']);
    }

    protected function sendRefund(#[\SensitiveParameter] array $v, string $payNo, string $refundNo, int $amount, int $total, string $reason): array
    {
        $this->call($v, 'alipay.trade.refund', [
            'out_trade_no' => $payNo, 'refund_amount' => self::yuan($amount), 'out_request_no' => $refundNo, 'refund_reason' => mb_substr($reason, 0, 80),
        ]);

        // 「接口调用成功」不等于钱退了，以退款查询为准
        $s = $this->lookupRefund($v, $payNo, $refundNo);

        return $s['status'] === 'NOT_FOUND' ? ['status' => 'PROCESSING', 'error' => null] : $s;
    }

    protected function lookupRefund(#[\SensitiveParameter] array $v, string $payNo, string $refundNo): array
    {
        $r = $this->call($v, 'alipay.trade.fastpay.refund.query', ['out_trade_no' => $payNo, 'out_request_no' => $refundNo], false, ['ACQ.TRADE_NOT_EXIST']);

        return ($r['refund_status'] ?? '') === 'REFUND_SUCCESS' && (string) ($r['out_request_no'] ?? '') === $refundNo
            ? ['status' => 'SUCCESS', 'error' => null] : ['status' => 'NOT_FOUND', 'error' => null];
    }

    protected function parseNotify(#[\SensitiveParameter] array $v, array $headers, string $body): ?array
    {
        parse_str($body, $p);
        $sign = $p['sign'] ?? null;
        if (! is_string($sign) || ($p['sign_type'] ?? '') !== 'RSA2') {
            return null;
        }
        unset($p['sign'], $p['sign_type']);
        $flat = array_filter($p, 'is_string');
        if (count($flat) !== count($p) || ! Rsa::verify(self::canonical($flat), $sign, $v['alipay_public_key']) || ($flat['app_id'] ?? '') !== $v['app_id']) {
            return null;
        }
        $paid = in_array($flat['trade_status'] ?? '', ['TRADE_SUCCESS', 'TRADE_FINISHED'], true);
        $cents = self::cents($flat['total_amount'] ?? null);

        return ['pay_no' => (string) ($flat['out_trade_no'] ?? ''), 'channel_trade_no' => $flat['trade_no'] ?? null, 'amount_cents' => $cents, 'paid' => $paid && $cents !== null, 'ack' => 'success'];
    }

    /**
     * @param  list<string>  $tolerate
     * @return array<string, mixed>
     */
    private function call(#[\SensitiveParameter] array $v, string $method, array $biz, bool $notify = false, array $tolerate = []): array
    {
        $params = [
            'app_id' => $v['app_id'], 'method' => $method, 'format' => 'JSON', 'charset' => 'utf-8', 'sign_type' => 'RSA2',
            'timestamp' => now('Asia/Shanghai')->format('Y-m-d H:i:s'), 'version' => '1.0',
            'biz_content' => (string) json_encode($biz, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ] + ($notify ? ['notify_url' => $this->notifyUrl()] : []);
        $params['sign'] = Rsa::sign(self::canonical($params), $v['private_key']);
        try {
            $res = Http::timeout(10)->connectTimeout(5)->withoutRedirecting()->asForm()->withHeaders(['User-Agent' => 'jdy-billing'])->post($this->baseUrl(self::GATEWAY), $params);
        } catch (ConnectionException) {
            throw new ChannelException('UNREACHABLE', '连不上支付宝，请稍后再试');
        }
        $raw = $res->body();
        $all = json_decode($raw, true);
        $node = str_replace('.', '_', $method).'_response';
        $r = is_array($all) ? ($all[$node] ?? $all['error_response'] ?? null) : null;
        if (! is_array($r)) {
            throw new ChannelException('BAD_RESPONSE', '支付宝返回了看不懂的内容，请稍后再试');
        }
        $sub = (string) ($r['sub_code'] ?? '');
        $ok = (string) ($r['code'] ?? '') === '10000';
        if (! $ok && in_array($sub, ['isv.invalid-signature', 'isv.invalid-app-id', 'isv.missing-signature'], true)) {
            throw $this->explain($sub, '');
        }
        // 验的是原文里那一段，不能拿重新编码的 JSON 去验
        $signed = isset($all[$node]) ? self::rawNode($raw, $node) : null;
        if ($signed === null || ! Rsa::verify($signed, (string) ($all['sign'] ?? ''), $v['alipay_public_key'])) {
            throw new ChannelException('BAD_PUBLIC_KEY', '支付宝返回的内容验不过签名，请核对「支付宝公钥」：要复制的是「支付宝公钥」，不是「应用公钥」', true);
        }
        if ($ok) {
            return $r;
        }
        if (in_array($sub, $tolerate, true)) {
            return [];
        }
        throw $this->explain($sub, (string) ($r['code'] ?? ''));
    }

    private function explain(string $sub, string $code): ChannelException
    {
        $busy = $code === '20000' || str_ends_with($sub, 'SYSTEM_ERROR') || str_starts_with($sub, 'aop.');
        $text = $busy ? '支付宝现在忙，请过几分钟再试' : match ($sub) {
            'isv.invalid-signature', 'isv.missing-signature' => '支付宝说签名不对：请核对「应用私钥」，并确认开放平台上传的应用公钥和它是一对',
            'isv.invalid-app-id' => '支付宝说没有这个应用编号，请核对',
            'isv.insufficient-isv-permissions', 'ACQ.ACCESS_FORBIDDEN' => '这个应用还没开通「当面付」：请到支付宝开放平台给应用加上「当面付」并签约',
            'ACQ.SELLER_BALANCE_NOT_ENOUGH' => '支付宝商户余额不足，退不出去：请充值后系统会自动重试',
            'ACQ.TRADE_HAS_FINISHED' => '这笔交易超过了支付宝的可退款期限，需要线下退',
            default => '支付宝没有接受（代码 '.mb_substr($sub !== '' ? $sub : $code, 0, 48).'）',
        };

        return new ChannelException($sub !== '' ? $sub : 'CODE_'.$code, $text, ! $busy && $sub !== 'ACQ.SELLER_BALANCE_NOT_ENOUGH');
    }

    /** 参数按名字排序拼成 a=1&b=2（空值不参与签名） @param array<string, string> $p */
    private static function canonical(array $p): string
    {
        ksort($p, SORT_STRING);
        $out = [];
        foreach ($p as $k => $val) {
            if ($val !== '') {
                $out[] = $k.'='.$val;
            }
        }

        return implode('&', $out);
    }

    /** 从原文里取出 "xxx_response":{…} 的那个对象（花括号配对，跳过字符串） */
    private static function rawNode(string $raw, string $node): ?string
    {
        $at = strpos($raw, '"'.$node.'"');
        $start = $at === false ? false : strpos($raw, '{', $at);
        if ($start === false) {
            return null;
        }
        $depth = 0;
        $inStr = false;
        for ($i = $start, $n = strlen($raw); $i < $n; $i++) {
            $c = $raw[$i];
            if ($inStr) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === '"') {
                    $inStr = false;
                }
            } elseif ($c === '"') {
                $inStr = true;
            } elseif ($c === '{') {
                $depth++;
            } elseif ($c === '}' && --$depth === 0) {
                return substr($raw, $start, $i - $start + 1);
            }
        }

        return null;
    }

    public static function yuan(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function cents(mixed $yuan): ?int
    {
        return is_string($yuan) && preg_match('/^(\d{1,12})(?:\.(\d{1,2}))?$/', $yuan, $m) === 1 ? (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0') : null;
    }
}
