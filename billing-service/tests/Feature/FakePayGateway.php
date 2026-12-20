<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** 模拟微信 / 支付宝网关：真的验请求签名、真的给应答签名。状态放在内存里 */
trait FakePayGateway
{
    protected array $wx = [];

    protected array $ali = [];

    /** @var array<string, array{status: string, refund: int, total: int}> */
    protected array $refunds = [];

    protected bool $gatewayDown = false;

    protected ?string $wxError = null;

    protected string $refundStatus = 'SUCCESS';

    /** @var list<string> */
    protected array $calls = [];

    protected array $keys = [];

    protected function bootGateway(): void
    {
        foreach (['merchant', 'platform', 'other'] as $n) {
            $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($k, $pem);
            $this->keys[$n] = ['private' => $pem, 'public' => openssl_pkey_get_details($k)['key']];
        }
        Http::fake(function (Request $r) {
            if ($this->gatewayDown) {
                throw new \Illuminate\Http\Client\ConnectionException('down');
            }

            return str_contains($r->url(), 'alipay') ? $this->alipay($r) : (str_contains($r->url(), 'mch.weixin') ? $this->wechat($r) : Http::response(['data' => ['ok' => true]]));
        });
    }

    protected function wxValues(array $over = []): array
    {
        return $over + ['mch_id' => '1900000109', 'app_id' => 'wxd678efh567hg6787', 'serial_no' => str_repeat('A1', 20), 'private_key' => $this->keys['merchant']['private'],
            'api_v3_key' => 'k7Q2k7Q2k7Q2k7Q2k7Q2k7Q2k7Q2WXYZ', 'public_key_id' => 'PUB_KEY_ID_0119000001092024', 'public_key' => $this->keys['platform']['public']];
    }

    protected function aliValues(array $over = []): array
    {
        $strip = fn (string $pem) => preg_replace('/-----[^-]+-----|\s+/', '', $pem);

        return $over + ['app_id' => '2021000000000001', 'private_key' => $strip($this->keys['merchant']['private']), 'alipay_public_key' => $strip($this->keys['platform']['public'])];
    }

    protected function sign(string $data, string $key = 'platform'): string
    {
        openssl_sign($data, $s, $this->keys[$key]['private'], OPENSSL_ALGO_SHA256);

        return base64_encode($s);
    }

    /** @return array<string, string> */
    protected function wxSigned(string $body, string $key = 'platform', ?int $ts = null): array
    {
        $ts = (string) ($ts ?? time());

        return ['Wechatpay-Serial' => 'PUB_KEY_ID_0119000001092024', 'Wechatpay-Timestamp' => $ts, 'Wechatpay-Nonce' => 'n1', 'Wechatpay-Signature' => $this->sign($ts."\nn1\n".$body."\n", $key)];
    }

    private function wechat(Request $r)
    {
        $u = parse_url($r->url());
        $path = $u['path'].(isset($u['query']) ? '?'.$u['query'] : '');
        $this->calls[] = $r->method().' '.$u['path'];
        preg_match('/mchid="([^"]+)",nonce_str="([^"]+)",signature="([^"]+)",timestamp="(\d+)",serial_no="([^"]+)"/', $r->header('Authorization')[0], $m);
        if (openssl_verify($r->method()."\n".$path."\n".$m[4]."\n".$m[2]."\n".$r->body()."\n", base64_decode($m[3]), $this->keys['merchant']['public'], OPENSSL_ALGO_SHA256) !== 1) {
            return Http::response(['code' => 'SIGN_ERROR', 'message' => 'x'], 401);
        }
        if ($this->wxError !== null) {
            return Http::response(['code' => $this->wxError, 'message' => 'x'], 403);
        }
        $b = json_decode($r->body(), true) ?? [];
        $ok = function (?array $d, int $s = 200) {
            $body = $d === null ? '' : json_encode($d, JSON_UNESCAPED_UNICODE);

            return Http::response($body, $s, $this->wxSigned($body));
        };
        if (str_ends_with($path, '/native')) {
            $this->wx[$b['out_trade_no']] = ['trade_state' => 'NOTPAY', 'total' => $b['amount']['total']];

            return $ok(['code_url' => 'weixin://wxpay/bizpayurl?pr='.$b['out_trade_no']]);
        }
        if (preg_match('#/out-trade-no/([^/?]+)(/close)?#', $path, $mm)) {
            if (! isset($this->wx[$mm[1]])) {
                return Http::response(['code' => 'ORDER_NOT_EXIST'], 404);
            }
            if (isset($mm[2])) {
                $this->wx[$mm[1]]['trade_state'] = 'CLOSED';

                return $ok(null, 204);
            }

            return $ok($this->wxTrade($mm[1]));
        }
        if ($r->method() === 'POST') {
            $this->refunds[$b['out_refund_no']] ??= ['status' => $this->refundStatus, 'refund' => $b['amount']['refund'], 'total' => $b['amount']['total']];
            $no = $b['out_refund_no'];
        } else {
            $no = basename($u['path']);
            if (! isset($this->refunds[$no])) {
                return Http::response(['code' => 'RESOURCE_NOT_EXISTS'], 404);
            }
        }

        return $ok(['out_refund_no' => $no, 'status' => $this->refunds[$no]['status'], 'amount' => ['refund' => $this->refunds[$no]['refund'], 'total' => $this->refunds[$no]['total']]]);
    }

    protected function wxTrade(string $no, array $over = []): array
    {
        $t = $this->wx[$no];

        return $over + ['mchid' => '1900000109', 'appid' => 'wxd678efh567hg6787', 'out_trade_no' => $no, 'trade_state' => $t['trade_state'], 'transaction_id' => '42000'.substr($no, -8), 'amount' => ['total' => $t['total'], 'currency' => 'CNY']];
    }

    /** 微信付款成功通知 @return array{0: string, 1: array<string, string>} [body, headers] */
    protected function wxNotify(string $payNo, array $over = [], string $key = 'platform', ?int $ts = null, string $v3 = 'k7Q2k7Q2k7Q2k7Q2k7Q2k7Q2k7Q2WXYZ'): array
    {
        $this->wx[$payNo]['trade_state'] = 'SUCCESS';
        $c = openssl_encrypt(json_encode($this->wxTrade($payNo, $over)), 'aes-256-gcm', $v3, OPENSSL_RAW_DATA, 'abcdefghijkl', $tag, 'transaction');
        $body = json_encode(['id' => 'e1', 'event_type' => 'TRANSACTION.SUCCESS', 'resource' => ['algorithm' => 'AEAD_AES_256_GCM', 'ciphertext' => base64_encode($c.$tag), 'nonce' => 'abcdefghijkl', 'associated_data' => 'transaction']]);

        return [$body, $this->wxSigned($body, $key, $ts)];
    }

    private function canonical(array $p): string
    {
        ksort($p);

        return implode('&', array_map(fn ($k) => $k.'='.$p[$k], array_keys(array_filter($p, fn ($v) => $v !== ''))));
    }

    private function alipay(Request $r)
    {
        parse_str($r->body(), $p);
        $this->calls[] = $p['method'];
        $sign = $p['sign'];
        unset($p['sign']);
        $node = str_replace('.', '_', $p['method']).'_response';
        $out = function (array $d) use ($node) {
            $j = json_encode($d, JSON_UNESCAPED_UNICODE);

            return Http::response('{"'.$node.'":'.$j.',"sign":"'.$this->sign($j).'"}');
        };
        if (openssl_verify($this->canonical($p), base64_decode($sign), $this->keys['merchant']['public'], OPENSSL_ALGO_SHA256) !== 1) {
            return $out(['code' => '40002', 'sub_code' => 'isv.invalid-signature']);
        }
        $b = json_decode($p['biz_content'], true);
        $no = $b['out_trade_no'];
        switch ($p['method']) {
            case 'alipay.trade.precreate':
                $this->ali[$no] = ['total' => $b['total_amount'], 'status' => null];

                return $out(['code' => '10000', 'msg' => 'Success', 'out_trade_no' => $no, 'qr_code' => 'https://qr.alipay.com/'.$no]);
            case 'alipay.trade.refund':
                $this->refunds[$b['out_request_no']] = ['status' => 'SUCCESS', 'refund' => 0, 'total' => 0, 'amount' => $b['refund_amount']];

                return $out(['code' => '10000', 'fund_change' => 'Y', 'out_trade_no' => $no]);
            case 'alipay.trade.fastpay.refund.query':
                return isset($this->refunds[$b['out_request_no']]) ? $out(['code' => '10000', 'out_request_no' => $b['out_request_no'], 'refund_status' => 'REFUND_SUCCESS']) : $out(['code' => '10000']);
            default:
                if (($this->ali[$no]['status'] ?? null) === null) {
                    return $out(['code' => '40004', 'sub_code' => 'ACQ.TRADE_NOT_EXIST', 'sub_msg' => '交易{不}存在"']);
                }

                return $out(['code' => '10000', 'out_trade_no' => $no, 'trade_no' => '2026T'.$no, 'trade_status' => $this->ali[$no]['status'], 'total_amount' => $this->ali[$no]['total']]);
        }
    }

    protected function aliNotify(string $payNo, array $over = [], string $key = 'platform'): string
    {
        $this->ali[$payNo]['status'] = 'TRADE_SUCCESS';
        $p = $over + ['app_id' => '2021000000000001', 'out_trade_no' => $payNo, 'trade_no' => '2026T'.$payNo, 'trade_status' => 'TRADE_SUCCESS', 'total_amount' => $this->ali[$payNo]['total'], 'subject' => '充值 & 测试+1', 'charset' => 'utf-8'];

        return http_build_query($p + ['sign' => $this->sign($this->canonical($p), $key), 'sign_type' => 'RSA2']);
    }

    /** 填写并测试通过 */
    protected function turnOn(string $item, array $values): void
    {
        $v = $this->putJson('/api/v1/launch/'.$item, ['version' => 0, 'values' => $values], $this->admin())->assertOk()->assertJsonPath('data.state', 'UNTESTED')->json('data.version');
        $this->postJson("/api/v1/launch/{$item}/test", ['version' => $v], $this->admin())->assertOk()->assertJsonPath('data.passed', true)->assertJsonPath('data.state', 'OK');
    }
}
