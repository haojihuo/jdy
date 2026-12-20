<?php

namespace App\Billing\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * WECHAT_PAY：微信支付 APIv3 · Native（扫码付），验签用「微信支付公钥」。
 * 资料：mch_id、app_id、serial_no（商户证书序列号）、private_key、api_v3_key、public_key_id、public_key。
 */
class WechatPayChannel extends OnlineChannel
{
    private const HOST = 'https://api.mch.weixin.qq.com';

    public function code(): string
    {
        return 'WECHAT_PAY';
    }

    public function name(): string
    {
        return '微信支付';
    }

    public function probe(#[\SensitiveParameter] array $v): string
    {
        if ($this->notifyUrl() === '') {
            throw new ChannelException('NO_PUBLIC_URL', '服务器还没配置对外网址，微信没法把付款结果通知过来，请联系技术人员', false);
        }
        $no = 'LT'.now()->format('YmdHis').random_int(100000, 999999);
        $this->place($v, ['pay_no' => $no, 'amount_cents' => 1, 'subject' => '上线准备测试单（自动关闭）', 'company_id' => 0, 'expires_at' => now()->addMinutes(5)->toIso8601String()]);
        $this->cancel($v, $no);

        return '已连上微信支付：下单、验签、关单都正常，没有产生扣款。';
    }

    protected function place(#[\SensitiveParameter] array $v, array $payment): string
    {
        $r = $this->call($v, 'POST', '/v3/pay/transactions/native', [
            'appid' => $v['app_id'], 'mchid' => $v['mch_id'], 'description' => mb_substr((string) $payment['subject'], 0, 60),
            'out_trade_no' => $payment['pay_no'], 'time_expire' => Carbon::parse($payment['expires_at'])->setTimezone('Asia/Shanghai')->format('Y-m-d\TH:i:sP'),
            'notify_url' => $this->notifyUrl(), 'amount' => ['total' => (int) $payment['amount_cents'], 'currency' => 'CNY'],
        ]);
        $url = (string) ($r['code_url'] ?? '');
        if ($url === '') {
            throw new ChannelException('NO_QR', '微信没有返回付款二维码');
        }

        return $url;
    }

    protected function lookup(#[\SensitiveParameter] array $v, string $payNo): array
    {
        $r = $this->call($v, 'GET', '/v3/pay/transactions/out-trade-no/'.rawurlencode($payNo).'?mchid='.rawurlencode($v['mch_id']), null, ['ORDER_NOT_EXIST']);

        return $this->paid($v, $r, $payNo) ?? ['paid' => false, 'channel_trade_no' => null, 'amount_cents' => null];
    }

    protected function cancel(#[\SensitiveParameter] array $v, string $payNo): void
    {
        $this->call($v, 'POST', '/v3/pay/transactions/out-trade-no/'.rawurlencode($payNo).'/close', ['mchid' => $v['mch_id']], ['ORDER_NOT_EXIST', 'ORDER_CLOSED']);
    }

    protected function sendRefund(#[\SensitiveParameter] array $v, string $payNo, string $refundNo, int $amount, int $total, string $reason): array
    {
        return $this->refundState($this->call($v, 'POST', '/v3/refund/domestic/refunds', [
            'out_trade_no' => $payNo, 'out_refund_no' => $refundNo, 'reason' => mb_substr($reason, 0, 26),
            'amount' => ['refund' => $amount, 'total' => $total, 'currency' => 'CNY'],
        ]), $refundNo, $amount);
    }

    protected function lookupRefund(#[\SensitiveParameter] array $v, string $payNo, string $refundNo): array
    {
        $r = $this->call($v, 'GET', '/v3/refund/domestic/refunds/'.rawurlencode($refundNo), null, ['RESOURCE_NOT_EXISTS']);

        return $r === [] ? ['status' => 'NOT_FOUND', 'error' => null] : $this->refundState($r, $refundNo, null);
    }

    protected function parseNotify(#[\SensitiveParameter] array $v, array $headers, string $body): ?array
    {
        if (! $this->signedByWechat($v, $headers['wechatpay-serial'] ?? '', $headers['wechatpay-timestamp'] ?? '', $headers['wechatpay-nonce'] ?? '', $headers['wechatpay-signature'] ?? '', $body)) {
            return null;
        }
        $ack = '{"code":"SUCCESS","message":"成功"}';
        $msg = json_decode($body, true);
        $res = is_array($msg) ? ($msg['resource'] ?? null) : null;
        if (! is_array($res) || ($msg['event_type'] ?? '') !== 'TRANSACTION.SUCCESS') {
            return ['pay_no' => '', 'channel_trade_no' => null, 'amount_cents' => null, 'paid' => false, 'ack' => $ack];
        }
        $cipher = base64_decode((string) ($res['ciphertext'] ?? ''), true) ?: '';
        $plain = strlen($cipher) > 16 ? openssl_decrypt(substr($cipher, 0, -16), 'aes-256-gcm', $v['api_v3_key'], OPENSSL_RAW_DATA,
            (string) ($res['nonce'] ?? ''), substr($cipher, -16), (string) ($res['associated_data'] ?? '')) : false;
        $trade = is_string($plain) ? json_decode($plain, true) : null;
        if (! is_array($trade)) {
            // 签名对、内容解不开 = APIv3 密钥填错了。付款不受影响（系统会主动查单入账），但要让人看见
            $this->launch->flagRuntime($this->code(), 'API_V3_KEY', '微信的付款通知解不开，多半是「APIv3 密钥」填错了。客户付款仍会入账（系统会主动查单），但会慢几分钟，请核对后重新填写。');

            return ['pay_no' => '', 'channel_trade_no' => null, 'amount_cents' => null, 'paid' => false, 'undecodable' => true, 'ack' => $ack];
        }
        $no = (string) ($trade['out_trade_no'] ?? '');
        $p = $this->paid($v, $trade, $no);

        return ['pay_no' => $no, 'ack' => $ack] + ($p ?? ['channel_trade_no' => null, 'amount_cents' => null, 'paid' => false]);
    }

    /** @return array{paid: bool, channel_trade_no: ?string, amount_cents: ?int}|null */
    private function paid(array $v, array $r, string $payNo): ?array
    {
        // 商户号、应用、单号都要对得上才算数，不能只看「成功」两个字
        if (($r['trade_state'] ?? '') !== 'SUCCESS' && ($r['trade_state'] ?? '') !== 'REFUND') {
            return null;
        }
        if ((string) ($r['mchid'] ?? '') !== $v['mch_id'] || (string) ($r['appid'] ?? '') !== $v['app_id'] || (string) ($r['out_trade_no'] ?? '') !== $payNo
            || ! is_int($r['amount']['total'] ?? null) || ($r['amount']['currency'] ?? 'CNY') !== 'CNY') {
            return null;
        }

        return ['paid' => true, 'channel_trade_no' => (string) ($r['transaction_id'] ?? ''), 'amount_cents' => $r['amount']['total']];
    }

    /** @return array{status: string, error: ?string} */
    private function refundState(array $r, string $refundNo, ?int $amount): array
    {
        if ((string) ($r['out_refund_no'] ?? '') !== $refundNo || ($amount !== null && (int) ($r['amount']['refund'] ?? -1) !== $amount)) {
            throw new ChannelException('REFUND_MISMATCH', '微信返回的退款单对不上');
        }

        return match ((string) ($r['status'] ?? '')) {
            'SUCCESS' => ['status' => 'SUCCESS', 'error' => null],
            'CLOSED' => ['status' => 'CLOSED', 'error' => '微信退款已关闭，钱没有退出去'],
            'ABNORMAL' => ['status' => 'ABNORMAL', 'error' => '客户的付款账户收不了退款，请到微信支付商户平台处理'],
            default => ['status' => 'PROCESSING', 'error' => null],
        };
    }

    /**
     * @param  list<string>  $tolerate  这些错误码当成「没有这张单」，返回空数组
     * @return array<string, mixed>
     */
    private function call(#[\SensitiveParameter] array $v, string $method, string $path, ?array $body, array $tolerate = []): array
    {
        $json = $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ts = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $sign = Rsa::sign($method."\n".$path."\n".$ts."\n".$nonce."\n".$json."\n", $v['private_key']);
        $auth = sprintf('WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",signature="%s",timestamp="%s",serial_no="%s"', $v['mch_id'], $nonce, $sign, $ts, $v['serial_no']);
        $http = Http::timeout(10)->connectTimeout(5)->withoutRedirecting()->withHeaders([
            'Authorization' => $auth, 'Accept' => 'application/json', 'User-Agent' => 'jdy-billing', 'Wechatpay-Serial' => $v['public_key_id'],
        ]);
        try {
            $url = $this->baseUrl(self::HOST).$path;
            $res = $method === 'GET' ? $http->get($url) : $http->withBody($json, 'application/json')->post($url);
        } catch (ConnectionException) {
            throw new ChannelException('UNREACHABLE', '连不上微信支付，请稍后再试');
        }
        if ($res->successful()) {
            if (! $this->signedByWechat($v, $res->header('Wechatpay-Serial'), $res->header('Wechatpay-Timestamp'), $res->header('Wechatpay-Nonce'), $res->header('Wechatpay-Signature'), $res->body())) {
                throw new ChannelException('BAD_PUBLIC_KEY', '微信返回的内容验不过签名，请核对「微信支付公钥」和「公钥 ID」是不是一对', true);
            }

            return (array) ($res->json() ?? []);
        }
        $code = (string) $res->json('code');
        if (in_array($code, $tolerate, true)) {
            return [];
        }
        throw $this->explain($code, $res);
    }

    private function explain(string $code, Response $res): ChannelException
    {
        if ($res->serverError() || $res->status() === 429) {
            return new ChannelException($code ?: 'BUSY', '微信支付现在忙，请过几分钟再试');
        }
        $text = match ($code) {
            'SIGN_ERROR' => '微信说签名不对：请核对「商户私钥」和「证书序列号」是不是同一张商户证书的',
            'APPID_MCHID_NOT_MATCH' => '「应用编号」和「商户号」没有绑定：请到微信支付商户平台把这个应用编号关联上',
            'NO_AUTH' => '这个商户号还没开通「Native 支付」，或被限制了权限：请到微信支付商户平台开通',
            'MCH_NOT_EXISTS' => '微信说没有这个商户号，请核对',
            'NOT_ENOUGH' => '微信支付商户账户余额不足，退不出去：请充值后系统会自动重试',
            'PARAM_ERROR', 'INVALID_REQUEST' => '微信说资料有误：请核对商户号、应用编号',
            'RESOURCE_NOT_EXISTS' => '微信说没有这张单',
            default => $res->status() === 401 ? '微信说签名不对：请核对「商户私钥」和「证书序列号」是不是同一张商户证书的' : '微信支付没有接受（代码 '.($code !== '' ? mb_substr($code, 0, 40) : $res->status()).'）',
        };

        return new ChannelException($code !== '' ? $code : 'HTTP_'.$res->status(), $text, $code !== 'NOT_ENOUGH');
    }

    private function signedByWechat(array $v, string $serial, string $ts, string $nonce, string $sig, string $body): bool
    {
        return $serial === $v['public_key_id'] && ctype_digit($ts) && abs(time() - (int) $ts) <= 300 && $nonce !== ''
            && Rsa::verify($ts."\n".$nonce."\n".$body."\n", $sig, $v['public_key']);
    }
}
