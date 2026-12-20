<?php

namespace App\Http\Controllers;

use App\Billing\Payments\ChannelRegistry;
use App\Billing\Payments\OnlineChannel;
use App\Billing\Payments\OnlinePayments;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 支付回调 POST /api/v1/pay/notify/{channel}（§2、§6）：网关原样转发（带网关口令），先存原文，再验签，再按商户单号幂等入账。
 * 收过款的在线渠道即使后来停用也照样认回调（老单子可能这时才付）；从没开通过的一律 400 CHANNEL_NOT_ENABLED（原文照样落表，便于排查）。
 */
class PayNotifyController extends Controller
{
    public function __construct(
        private readonly ChannelRegistry $channels,
        private readonly OnlinePayments $online,
    ) {}

    public function __invoke(Request $request, string $channel): Response
    {
        $channel = strtoupper($channel);
        $body = (string) $request->getContent();
        $headers = [];
        foreach ($request->headers->all() as $k => $v) {
            if (in_array(strtolower($k), ['x-billing-gateway-token', 'cookie', 'authorization'], true)) {
                continue; // 口令、登录信息不落表
            }
            $headers[$k] = implode(', ', (array) $v);
        }
        $logId = DB::table('callback_logs')->insertGetId([
            'channel' => mb_substr($channel, 0, 24), 'headers' => json_encode($headers, JSON_UNESCAPED_UNICODE),
            'body' => mb_substr($body, 0, 65535), 'verified' => false, 'result' => 'RECEIVED', 'ip' => $request->ip(), 'created_at' => now(),
        ]);
        $result = function (string $r, ?string $payNo = null, bool $verified = false) use ($logId): void {
            DB::table('callback_logs')->where('id', $logId)->update(['result' => $r, 'pay_no' => $payNo, 'verified' => $verified]);
        };

        try {
            $plugin = $this->channels->get($channel);
            if (! $plugin instanceof OnlineChannel || ! $plugin->acceptsNotify()) {
                throw BillingException::channelNotEnabled($channel);
            }
        } catch (BillingException $e) {
            $result('CHANNEL_NOT_ENABLED');
            throw $e;
        }
        $parsed = $plugin->verifyNotify(array_map('strval', $headers), $body);
        if ($parsed === null) {
            $result('SIGNATURE_INVALID');

            return Api::fail('SIGNATURE_INVALID', '回调验签失败', 400);
        }
        $payNo = (string) ($parsed['pay_no'] ?? '');
        if (empty($parsed['paid'])) {
            $result(empty($parsed['undecodable']) ? 'NOT_PAID' : 'UNDECODABLE', $payNo, true);

            return response((string) ($parsed['ack'] ?? 'success'));
        }
        try {
            $this->online->credit($payNo, $parsed['channel_trade_no'] ?? null, (int) ($parsed['amount_cents'] ?? -1), $channel);
        } catch (Throwable $e) {
            $result('ERROR: '.mb_substr($e->getMessage(), 0, 50), $payNo, true);
            throw $e;
        }
        $result('PAID', $payNo, true);

        return response((string) ($parsed['ack'] ?? 'success'));
    }
}
