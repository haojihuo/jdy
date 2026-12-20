<?php

namespace App\Billing\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * HUIFU：汇付斗拱 · 托管支付（统一收银台 H5/PC 预下单，pre_order_type=1）。一个码，客户用微信、支付宝、云闪付都能付。
 * 资料：sys_id（系统号）、product_id（产品号）、huifu_id（商户号）、project_id（托管项目号）、private_key（商户私钥）、huifu_public_key（汇付公钥）。
 *
 * 协议要点（V2）：
 *   - 请求外层 {sys_id, product_id, data, sign}；只对 data 第一层按字段名排序后的 JSON（中文、斜杠不转义）做 SHA256WithRSA，Base64。
 *   - 同步返回：data 第一层排序后用汇付公钥验签。
 *   - 异步通知：直接对 resp_data 原文验签（不重新排序）；回包 HTTP 200 + RECV_ORD_ID_<req_seq_id>。表单和 JSON 两种报文都认。
 *   - 所有查单 / 关单 / 退款都要带「原交易请求日期」(yyyyMMdd，北京时间)：下单时存进 payments.extra.req_date，不事后推算
 *     （服务器系统时区不是北京，跨零点会错）；退款请求日期存在原支付单的 extra.refund_dates 里，重试沿用同一个日期，不会重复退。
 * 不用官方 SDK（它关了 TLS 校验、会把完整报文写日志）；这里 TLS 照常校验，日志不记密钥和报文。
 */
class HuifuChannel extends OnlineChannel
{
    private const GATEWAY = 'https://api.huifu.com';

    private const OK = '00000000';

    private const PROCESSING = '00000100';

    /** 交易不存在 */
    private const NOT_EXIST = '99010003';

    /** 原交易已终态 / 关单已终态 */
    private const FINAL_STATE = '30000001';

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** 本次下单用的请求日期（create 存进 payments.extra） */
    private ?string $placedDate = null;

    public function code(): string
    {
        return 'HUIFU';
    }

    public function name(): string
    {
        return '扫码支付（汇付）';
    }

    public function create(array $payment): array
    {
        $this->placedDate = null;
        $out = parent::create($payment);

        return $out + ['req_date' => $this->placedDate ?? self::today()];
    }

    /**
     * 「测试」：先在本地检查资料（密钥能读、两把钥匙不是同一对、回调地址已配置），
     * 再真的向汇付下一张 0.01 元的托管单（二维码不给任何人看，没人能付），马上关掉。不会产生扣款。
     * 这样系统号、产品号、商户号、托管项目号、商户私钥、汇付公钥六项是否都对，一次就能看出来。
     */
    public function probe(#[\SensitiveParameter] array $v): string
    {
        if ($this->notifyUrl() === '') {
            throw new ChannelException('NO_PUBLIC_URL', '服务器还没配置对外网址，汇付没法把付款结果通知过来，请联系技术人员', false);
        }
        if (Rsa::privateKey((string) ($v['private_key'] ?? '')) === null) {
            throw new ChannelException('BAD_PRIVATE_KEY', '商户私钥读不出来，请重新填写', true);
        }
        if (Rsa::publicKey((string) ($v['huifu_public_key'] ?? '')) === null) {
            throw new ChannelException('BAD_PUBLIC_KEY', '汇付公钥读不出来，请到汇付控台重新复制', true);
        }
        $no = 'LT'.now()->format('YmdHis').random_int(100000, 999999);
        $this->place($v, ['pay_no' => $no, 'amount_cents' => 1, 'subject' => '上线准备测试单（自动关闭）', 'company_id' => 0, 'expires_at' => now()->addMinutes(5)->toIso8601String()]);
        $this->closeOrder($v, $no, $this->placedDate ?? self::today());

        return '已连上汇付：下单、验签、关单都正常，没有产生扣款。';
    }

    protected function place(#[\SensitiveParameter] array $v, array $payment): string
    {
        $date = self::today();
        $subject = mb_substr((string) $payment['subject'], 0, 40);
        $r = $this->call($v, '/v2/trade/hosting/payment/preorder', [
            'req_date' => $date,
            'req_seq_id' => (string) $payment['pay_no'],
            'huifu_id' => (string) $v['huifu_id'],
            'trans_amt' => AlipayChannel::yuan((int) $payment['amount_cents']),
            'goods_desc' => $subject,
            'pre_order_type' => '1',
            // 客户用手机扫码后打开的是收银台页面，所以要 H5 版（M）
            'hosting_data' => (string) json_encode(['project_id' => (string) $v['project_id'], 'project_title' => mb_substr($subject, 0, 64), 'request_type' => 'M'], self::JSON_FLAGS),
            'time_expire' => Carbon::parse($payment['expires_at'])->setTimezone('Asia/Shanghai')->format('YmdHis'),
            'notify_url' => $this->notifyUrl(),
        ]);
        $url = (string) ($r['jump_url'] ?? '');
        if ($url === '' || ! str_starts_with($url, 'https://') || strlen($url) > 1024 || (string) ($r['req_seq_id'] ?? '') !== (string) $payment['pay_no']) {
            throw new ChannelException('NO_QR', '汇付没有返回付款链接');
        }
        $this->placedDate = $date;

        return $url;
    }

    protected function lookup(#[\SensitiveParameter] array $v, string $payNo): array
    {
        $none = ['paid' => false, 'channel_trade_no' => null, 'amount_cents' => null];
        $r = $this->call($v, '/v2/trade/hosting/payment/queryorderinfo', [
            'req_date' => self::today(), 'req_seq_id' => self::seq('Q'), 'huifu_id' => (string) $v['huifu_id'],
            'org_req_date' => $this->reqDateFor($payNo), 'org_req_seq_id' => $payNo,
        ], [self::NOT_EXIST]);
        if ($r === []) {
            return $none;
        }
        $cents = AlipayChannel::cents($r['trans_amt'] ?? null);
        // order_stat：1 支付成功、3 已退款、6 部分退款（后两种也说明付过款）
        $paid = ($r['trans_stat'] ?? '') === 'S' || in_array((string) ($r['order_stat'] ?? ''), ['1', '3', '6'], true);
        $same = (! isset($r['org_req_seq_id']) || (string) $r['org_req_seq_id'] === $payNo) && (! isset($r['huifu_id']) || (string) $r['huifu_id'] === (string) $v['huifu_id']);
        if (! $paid || ! $same || $cents === null) {
            return $none;
        }
        $trade = (string) ($r['org_hf_seq_id'] ?? $r['party_order_id'] ?? '');

        return ['paid' => true, 'channel_trade_no' => $trade !== '' ? mb_substr($trade, 0, 64) : null, 'amount_cents' => $cents];
    }

    protected function cancel(#[\SensitiveParameter] array $v, string $payNo): void
    {
        $this->closeOrder($v, $payNo, $this->reqDateFor($payNo));
    }

    protected function sendRefund(#[\SensitiveParameter] array $v, string $payNo, string $refundNo, int $amount, int $total, string $reason): array
    {
        // 先把退款请求日期记下来再提交：万一这次调用超时其实到了汇付，下次重试沿用同一个日期 + 同一个流水号，汇付不会退两次
        $date = $this->refundDate($payNo, $refundNo) ?? $this->rememberRefundDate($payNo, $refundNo);
        $ip = self::serverIp();
        $r = $this->call($v, '/v2/trade/hosting/payment/htRefund', [
            'req_date' => $date, 'req_seq_id' => $refundNo, 'huifu_id' => (string) $v['huifu_id'],
            'ord_amt' => AlipayChannel::yuan($amount), 'org_req_date' => $this->reqDateFor($payNo), 'org_req_seq_id' => $payNo,
            'remark' => mb_substr($reason, 0, 40),
            // 线上交易退款必填的风控 / 设备信息：退款由平台服务器发起，填服务器信息
            'risk_check_data' => (string) json_encode(['ip_addr' => $ip], self::JSON_FLAGS),
            'terminal_device_data' => (string) json_encode(['device_type' => '4', 'device_ip' => $ip], self::JSON_FLAGS),
        ]);
        if (($r['trans_stat'] ?? '') === 'F') {
            return ['status' => 'CLOSED', 'error' => '汇付没有退成：'.self::text((string) ($r['bank_message'] ?? $r['resp_desc'] ?? ''))];
        }

        // 「受理了」不等于钱退了，以退款查询为准
        $s = $this->lookupRefund($v, $payNo, $refundNo);

        return $s['status'] === 'NOT_FOUND' ? ['status' => 'PROCESSING', 'error' => null] : $s;
    }

    protected function lookupRefund(#[\SensitiveParameter] array $v, string $payNo, string $refundNo): array
    {
        $date = $this->refundDate($payNo, $refundNo);
        if ($date === null) {
            return ['status' => 'NOT_FOUND', 'error' => null]; // 从没提交过
        }
        $r = $this->call($v, '/v2/trade/hosting/payment/queryRefundInfo', [
            'req_date' => self::today(), 'req_seq_id' => self::seq('R'), 'huifu_id' => (string) $v['huifu_id'],
            'org_req_date' => $date, 'org_req_seq_id' => $refundNo,
        ], [self::NOT_EXIST]);
        if ($r === [] || (isset($r['org_req_seq_id']) && (string) $r['org_req_seq_id'] !== $refundNo)) {
            return ['status' => 'NOT_FOUND', 'error' => null];
        }

        return match ((string) ($r['trans_stat'] ?? '')) {
            'S' => ['status' => 'SUCCESS', 'error' => null],
            'F' => ['status' => 'CLOSED', 'error' => '汇付没有退成：'.self::text((string) ($r['bank_message'] ?? $r['resp_desc'] ?? ''))],
            'I' => ['status' => 'ABNORMAL', 'error' => '汇付那边这笔退款状态异常（I），需要联系汇付核对'],
            default => ['status' => 'PROCESSING', 'error' => null],
        };
    }

    protected function parseNotify(#[\SensitiveParameter] array $v, array $headers, string $body): ?array
    {
        $parts = self::notifyParts($body);
        if ($parts === null || ! Rsa::verify($parts[0], $parts[1], (string) $v['huifu_public_key'])) {
            return null;
        }
        $d = json_decode($parts[0], true);
        if (! is_array($d) || (string) ($d['huifu_id'] ?? '') !== (string) $v['huifu_id']) {
            return null; // 别的商户号的通知，不认
        }
        $payNo = (string) ($d['req_seq_id'] ?? '');
        if ($payNo === '' || preg_match('/^[0-9A-Za-z_-]{1,64}$/', $payNo) !== 1) {
            return null;
        }
        $cents = AlipayChannel::cents($d['trans_amt'] ?? null);
        // 关单通知带 close_stat，不是付款结果
        $paid = ($d['trans_stat'] ?? '') === 'S' && ! isset($d['close_stat']) && $cents !== null;
        if ($paid) {
            // 通知会重复、也可能被伪造重放：验签之后再向汇付查一次单，查到「已付」才入账。查不通就先不入账（回包照常），定时补查会接着处理
            try {
                $paid = $this->lookup($v, $payNo)['paid'];
            } catch (ChannelException) {
                $paid = false;
            }
        }
        $trade = (string) ($d['hf_seq_id'] ?? '');

        return ['pay_no' => $payNo, 'channel_trade_no' => $trade !== '' ? mb_substr($trade, 0, 64) : null, 'amount_cents' => $cents, 'paid' => $paid, 'ack' => 'RECV_ORD_ID_'.$payNo];
    }

    // ------------------------------------------------------------------

    private function closeOrder(#[\SensitiveParameter] array $v, string $payNo, string $orgDate): void
    {
        // 客户没打开过收银台，汇付那边可能还没有这笔交易；已经终态（付了或已关）也不用再关
        $this->call($v, '/v2/trade/hosting/payment/close', [
            'req_date' => self::today(), 'req_seq_id' => self::seq('C'), 'huifu_id' => (string) $v['huifu_id'],
            'org_req_date' => $orgDate, 'org_req_seq_id' => $payNo,
        ], [self::NOT_EXIST, self::FINAL_STATE]);
    }

    /**
     * @param  array<string, string>  $data
     * @param  list<string>  $tolerate
     * @return array<string, mixed>
     */
    private function call(#[\SensitiveParameter] array $v, string $path, array $data, array $tolerate = []): array
    {
        ksort($data, SORT_STRING);
        $signed = (string) json_encode($data, self::JSON_FLAGS);
        $body = (string) json_encode(['sys_id' => (string) $v['sys_id'], 'product_id' => (string) $v['product_id'], 'data' => $data, 'sign' => Rsa::sign($signed, (string) $v['private_key'])], self::JSON_FLAGS);
        try {
            // Laravel 的 Http 默认校验 TLS 证书；不跟随跳转
            $res = Http::timeout(10)->connectTimeout(5)->withoutRedirecting()->withHeaders(['User-Agent' => 'jdy-billing', 'Accept' => 'application/json'])
                ->withBody($body, 'application/json;charset=UTF-8')->post($this->baseUrl(self::GATEWAY).$path);
        } catch (ConnectionException) {
            throw new ChannelException('UNREACHABLE', '连不上汇付，请稍后再试');
        }
        $raw = $res->body();
        $all = json_decode($raw, true);
        $d = is_array($all) ? ($all['data'] ?? null) : null;
        if (! is_array($d)) {
            if ($res->serverError()) {
                throw new ChannelException('HTTP_'.$res->status(), '汇付现在忙，请过几分钟再试');
            }
            throw new ChannelException('BAD_RESPONSE', '汇付返回了看不懂的内容，请稍后再试');
        }
        $code = (string) ($d['resp_code'] ?? '');
        $sign = is_string($all['sign'] ?? null) ? $all['sign'] : '';
        if ($sign === '') {
            // 没签名的返回一般是请求本身被拒（签名不对、系统号 / 产品号不对）；内容不可信，只拿来提示
            throw new ChannelException($code !== '' ? 'CODE_'.$code : 'NO_SIGN', '汇付没有接受这次请求（代码 '.self::text($code !== '' ? $code : '-').'：'.self::text((string) ($d['resp_desc'] ?? '')).'）。请核对系统号、产品号，以及商户私钥和汇付控台上传的公钥是不是一对', true);
        }
        if (! self::verifyResponse($d, $raw, $sign, (string) $v['huifu_public_key'])) {
            throw new ChannelException('BAD_PUBLIC_KEY', '汇付返回的内容验不过签名，请核对「汇付公钥」：要复制汇付控台给的「汇付公钥」，不是自己生成的公钥', true);
        }
        if ($code === self::OK || $code === self::PROCESSING) {
            return $d;
        }
        if (in_array($code, $tolerate, true)) {
            return [];
        }
        throw $this->explain($code, (string) ($d['resp_desc'] ?? ''));
    }

    private function explain(string $code, string $desc): ChannelException
    {
        $busy = $code === '' || $code === '99999999' || str_starts_with($code, '9999');
        $text = $busy ? '汇付现在忙，请过几分钟再试' : match ($code) {
            '10000000' => '汇付说参数不对（'.self::text($desc).'）：请核对系统号、产品号、商户号和托管项目号',
            default => '汇付没有接受（代码 '.self::text($code).'：'.self::text($desc).'）',
        };

        return new ChannelException('CODE_'.($code !== '' ? $code : 'EMPTY'), $text, ! $busy);
    }

    /** 同步返回验签：data 第一层排序后的 JSON；不通过再试原文里那一段（防止数字格式被重新编码改掉） */
    private static function verifyResponse(array $d, string $raw, string $sign, string $publicKey): bool
    {
        ksort($d, SORT_STRING);
        if (Rsa::verify((string) json_encode($d, self::JSON_FLAGS), $sign, $publicKey)) {
            return true;
        }
        $node = self::rawNode($raw, 'data');

        return $node !== null && Rsa::verify($node, $sign, $publicKey);
    }

    /** 从回调报文里取 [resp_data 原文, sign]。表单（resp_data=…&sign=…）和 JSON（{"resp_data":"…","sign":"…"}）都认 @return array{0: string, 1: string}|null */
    private static function notifyParts(string $body): ?array
    {
        $t = trim($body);
        if ($t === '' || strlen($t) > 65535) {
            return null;
        }
        if (str_starts_with($t, '{')) {
            $j = json_decode($t, true);
            if (! is_array($j)) {
                return null;
            }
            $rd = $j['resp_data'] ?? null;
            $data = is_string($rd) ? $rd : (is_array($rd) ? self::rawNode($t, 'resp_data') : null);
            $sign = $j['sign'] ?? null;
        } else {
            parse_str($body, $p);
            $data = $p['resp_data'] ?? null;
            $sign = $p['sign'] ?? null;
        }

        return is_string($data) && $data !== '' && is_string($sign) && $sign !== '' ? [$data, $sign] : null;
    }

    /** 下单时存的请求日期；老数据没有就按下单时间换算成北京日期 */
    private function reqDateFor(string $payNo): string
    {
        $p = DB::table('payments')->where('pay_no', $payNo)->first(['extra', 'created_at']);
        $e = $p !== null ? json_decode((string) $p->extra, true) : null;
        if (is_array($e) && is_string($e['req_date'] ?? null) && preg_match('/^\d{8}$/', $e['req_date']) === 1) {
            return $e['req_date'];
        }

        return $p !== null && $p->created_at !== null ? Carbon::parse($p->created_at)->setTimezone('Asia/Shanghai')->format('Ymd') : self::today();
    }

    private function refundDate(string $payNo, string $refundNo): ?string
    {
        $e = json_decode((string) DB::table('payments')->where('pay_no', $payNo)->value('extra'), true);
        $d = is_array($e) ? ($e['refund_dates'][$refundNo] ?? null) : null;

        return is_string($d) && preg_match('/^\d{8}$/', $d) === 1 ? $d : null;
    }

    private function rememberRefundDate(string $payNo, string $refundNo): string
    {
        $date = self::today();
        DB::transaction(function () use ($payNo, $refundNo, $date): void {
            $row = DB::table('payments')->where('pay_no', $payNo)->lockForUpdate()->first(['id', 'extra']);
            if ($row === null) {
                throw new ChannelException('NOT_ONLINE', '找不到原来的在线付款单', true);
            }
            $e = json_decode((string) $row->extra, true);
            $e = is_array($e) ? $e : [];
            $e['refund_dates'] = (array) ($e['refund_dates'] ?? []);
            $e['refund_dates'][$refundNo] ??= $date;
            DB::table('payments')->where('id', $row->id)->update(['extra' => json_encode($e, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        });

        return $this->refundDate($payNo, $refundNo) ?? $date;
    }

    private static function today(): string
    {
        return now('Asia/Shanghai')->format('Ymd');
    }

    /** 查单 / 关单 / 退款查询自己的请求流水号（同一商户号当天唯一） */
    private static function seq(string $prefix): string
    {
        return 'H'.$prefix.now('Asia/Shanghai')->format('YmdHis').bin2hex(random_bytes(6));
    }

    private static function serverIp(): string
    {
        $ip = (string) ($_SERVER['SERVER_ADDR'] ?? '');

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '127.0.0.1';
    }

    /** 对方给的说明：去掉控制字符，截短 */
    private static function text(string $s): string
    {
        return mb_substr((string) preg_replace('/[\x00-\x1f<>]/u', '', $s), 0, 60);
    }

    /** 从原文里取出 "node":{…} 的那个对象（花括号配对，跳过字符串） */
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
}
