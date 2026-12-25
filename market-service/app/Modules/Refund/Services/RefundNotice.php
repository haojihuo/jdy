<?php

namespace App\Modules\Refund\Services;

use App\Modules\Core\Services\Notifier;
use App\Modules\License\Services\InstallProof;
use App\Support\MarketException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 补发一次「可以自己申请退款」（契约 69 §1）。整套规则上线以前，商品装不了时只能写「联系平台客服」（License\Stranded）；
 * 现在能自己申请了，告诉当时收到旧文字、到现在还没装成功也没退款的人。每人每单只发一次，先看条数再发。
 */
final class RefundNotice
{
    public const EVENT = 'market.refund.self_service';

    private const OLD_EVENT = 'market.install.unavailable';

    private const OLD_WORDS = '%请联系平台客服处理%';

    public function __construct(private readonly Notifier $notifier, private readonly RefundPolicy $policy, private readonly InstallProof $proof) {}

    /**
     * 逐行重新核对，只列名单，不发。
     *
     * @return array{send: list<array{company_id: int, user_id: int, order_no: string, titles: list<string>}>, skipped: array<string, int>}
     */
    public function plan(): array
    {
        $send = $skipped = $seen = [];
        $skip = static function (string $why) use (&$skipped): void {
            $skipped[$why] = ($skipped[$why] ?? 0) + 1;
        };
        foreach (DB::table('mkt_notifications')->where('event', self::OLD_EVENT)->where('channel', 'inbox')->where('content', 'like', self::OLD_WORDS)->orderBy('id')->get() as $n) {
            $l = preg_match('/^stranded:(\d+)$/', (string) $n->ref, $m) === 1 ? DB::table('mkt_order_lines')->where('id', (int) $m[1])->first() : null;
            $key = $n->user_id.':'.$n->ref;
            if (isset($seen[$key])) {
                continue;
            }
            if ($l === null || (int) $n->user_id <= 0 || (int) $l->company_id !== (int) $n->company_id) {
                $skip('对不上订单');

                continue;
            }
            if ($n->status !== 'SENT') {
                $skip('旧通知没有送到');

                continue;
            }
            $seen[$key] = true;
            if (($why = $this->whyNot($l, (int) $n->user_id)) !== null) {
                $skip($why);

                continue;
            }
            $k = $n->company_id.':'.$n->user_id.':'.$l->order_no;
            $send[$k] ??= ['company_id' => (int) $n->company_id, 'user_id' => (int) $n->user_id, 'order_no' => (string) $l->order_no, 'titles' => []];
            $send[$k]['titles'][] = (string) $l->title;
        }

        return ['send' => array_values($send), 'skipped' => $skipped];
    }

    /** $expect 是看名单时的条数：现在的条数变了就一条都不发，重新看过再来。@return int 发了几条 */
    public function send(int $expect): int
    {
        if (! InstallProof::refundsBlocked()) {
            throw new MarketException('REFUND_CLOSED', '退款规则还没准备好，客户自己申请不了，不能发', 409);
        }
        $lock = Cache::lock('mkt:refund-notice', 900);
        if (! $lock->get()) {
            throw new MarketException('STATE_CONFLICT', '正在发，不要重复执行', 409);
        }
        try {
            $list = $this->plan()['send'];
            if (count($list) !== $expect) {
                throw new MarketException('STATE_CONFLICT', '名单变了：确认时 '.$expect.' 条，现在 '.count($list).' 条。一条都没有发，请重新核对', 409);
            }
            foreach ($list as $x) {
                $this->notifier->notify(self::EVENT, [['company_id' => $x['company_id'], 'user_id' => $x['user_id']]], [
                    'title' => '没装上的应用，可以自己申请退款了',
                    'content' => '订单 '.$x['order_no'].' 里的「'.implode('」「', $x['titles']).'」您已付款、没有装成功。之前请您联系平台客服，现在可以自己申请：打开这个订单，点「申请售后」，申请全额退款。平台审核后退到企业余额。已经联系过客服的，不用重复申请。',
                    'link' => '/app-market/orders?no='.$x['order_no'], 'ref' => self::ref($x['order_no']),
                ]);
            }

            return count($list);
        } finally {
            $lock->release();
        }
    }

    private static function ref(string $orderNo): string
    {
        return 'refund-self:'.$orderNo;
    }

    private function whyNot(object $l, int $userId): ?string
    {
        if (DB::table('mkt_notifications')->where('event', self::EVENT)->where('company_id', $l->company_id)->where('user_id', $userId)->where('ref', self::ref((string) $l->order_no))->exists()) {
            return '已经补发过';
        }
        $order = DB::table('mkt_orders')->where('id', $l->order_id)->first();
        $p = $order === null ? null : collect($this->policy->forOrder($order)['lines'])->firstWhere('line_no', (int) $l->line_no);
        $why = match ($p['code'] ?? null) {
            'UNAVAILABLE', 'INSTALL_FAILED' => null,
            'ENDED', 'FREE' => '已退款',
            'REFUNDING' => '正在退款',
            'INSTALLED' => '已装成功',
            'INSTALLING' => '正在安装',
            'NOT_INSTALLED', 'OPEN' => '商品又能装了',
            default => '其他情况',
        };
        if ($why !== null) {
            return $why;
        }
        try { // 页面上的判断只看本地，真能不能退要问安装服务
            $p['code'] === 'UNAVAILABLE' ? $this->proof->assertUnavailable((int) $l->order_id, [(int) $l->line_no]) : $this->proof->assertFailed((int) $l->order_id, [(int) $l->line_no]);

            return null;
        } catch (MarketException $e) {
            return $e->errorCode === InstallProof::SUCCEEDED ? '已装成功' : ($e->errorCode === InstallProof::UNVERIFIED ? '查不到安装记录' : '其他情况');
        }
    }
}
