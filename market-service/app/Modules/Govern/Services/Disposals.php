<?php

namespace App\Modules\Govern\Services;

use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Listing\Services\Listings;
use App\Support\Clock;
use App\Support\MarketException;
use App\Support\Text;
use Illuminate\Support\Facades\DB;

/**
 * 处理单批准后做的事（契约 61 §4.6）。每个方法自己开事务、锁商品行，重复执行结果一样。
 * 签名与 DualReview 执行器一致：fn (array $payload, object $review): array。召回、终止联合协议的执行器由 Catalog、Joint 注册。
 */
final class Disposals
{
    public function __construct(private readonly ProductStateMachine $sm, private readonly ProductHolds $holds, private readonly ProductDeletion $deletion, private readonly GovernNotifier $notify, private readonly PaidNotInstalled $buyers) {}

    /** 下架；旧的「强制下架」也走这里，旧单没有轻重 → 一般 */
    public function offShelf(array $in, object $rv): array
    {
        return $this->locked($in, function (object $p) use ($rv) {
            $level = (string) ($rv->level ?? 'GENERAL');
            $to = $this->takeDown($p, $level, $rv);
            if ((int) $p->owner_partner_id > 0) { // 平台自己的商品不写限制：自己下的，自己能再上
                $due = ProductHolds::appealDue();
                $this->holds->put((int) $p->id, 'OFF', $this->fields($p, $rv, $level) + ['appeal_due_at' => $due]);
                $this->endEmergency($p, $rv);
                $this->tell($p, $rv, '已被平台下架', $due);
            }

            return ['product_id' => (int) $p->id, 'status' => $to, 'level' => $level];
        });
    }

    public function pause(array $in, object $rv): array
    {
        return $this->locked($in, function (object $p) use ($rv) {
            if ($p->status === 'ON_SALE') {
                $this->sm->transition((int) $p->id, 'PAUSED', (string) $rv->reason, $this->by($rv), ['review_id' => (int) $rv->id]);
            }
            $due = ProductHolds::appealDue();
            $this->holds->put((int) $p->id, 'PAUSE', $this->fields($p, $rv, 'NONE') + ['appeal_due_at' => $due]);
            $this->endEmergency($p, $rv);
            $this->tell($p, $rv, '已被平台暂停销售', $due);

            return ['product_id' => (int) $p->id, 'status' => $this->status($p)];
        });
    }

    /** 恢复 / 上架：解除限制，走 goLive（过定价规则和配额） */
    public function relist(array $in, object $rv): array
    {
        return $this->locked($in, function (object $p) use ($rv) {
            $id = (int) $p->id;
            if ($p->status === 'ON_SALE') {
                return ['product_id' => $id, 'status' => 'ON_SALE'];
            }
            if (isset($this->holds->active($id)['DELETE']) || $p->deleted_at !== null) {
                throw MarketException::stateConflict((string) $p->status, [], '商品已删除或等待删除，请先走「找回」');
            }
            if ($why = SaleCheck::blocker($p)) {
                throw MarketException::stateConflict((string) $p->status, [], '不能上架：'.$why);
            }
            $this->holds->lift($id, ['OFF', 'PAUSE'], '双人批准上架', $this->by($rv));
            if ($p->status === 'FORCE_DELISTED') {
                $this->sm->transition($id, 'OFF_SHELF', '平台批准恢复', $this->by($rv), ['review_id' => (int) $rv->id]);
            }
            $fresh = (array) DB::table('mkt_products')->where('id', $id)->first();
            app(Listings::class)->goLive($fresh, $this->by($rv), '平台批准上架：'.$rv->reason);
            $this->notify->owner($p, 'govern.product.resumed', '您的商品「'.$p->title.'」已由平台恢复销售', '商品已重新上架，不需要您再操作。', 'grs:'.$rv->id);

            return ['product_id' => $id, 'status' => 'ON_SALE'];
        });
    }

    /**
     * 强制删除。普通：先下架，7 天后由定时任务 / 人工删除，期间可申诉。
     * 紧急（发起时就勾了紧急，payload.immediate）：按选的轻重下架 + 停止安装 + 马上删除标记，仍可申诉。
     */
    public function forceDelete(array $in, object $rv): array
    {
        return $this->locked($in, function (object $p) use ($in, $rv) {
            $id = (int) $p->id;
            $now = ! empty($in['immediate']);
            $level = (string) ($rv->level ?? 'GENERAL');
            $due = ProductHolds::appealDue();
            $this->takeDown($p, $level, $rv);
            $this->holds->put($id, 'DELETE', ['appeal_due_at' => $due, 'delete_due_at' => $due, 'install_stop' => $now] + $this->fields($p, $rv, $level));
            $this->endEmergency($p, $rv);
            if ($now) {
                $this->deletion->perform(ProductDeletion::lock($id), (string) $rv->reason, $this->by($rv), (int) $rv->id);
                $this->notify->owner($p, 'govern.product.deleted', '您的商品「'.$p->title.'」已被平台删除', self::why($rv).'已不能购买和安装。已有的订单、售后和服务责任照旧。您可以在 '.self::day($due).' 前申诉。', 'gdel:'.$rv->id);
                $n = $this->tellInstalled($p, $rv);

                return ['product_id' => $id, 'status' => $this->status($p), 'deleted' => true, 'install_stop' => true, 'companies' => $n];
            }
            $this->tell($p, $rv, '已被平台下架，并将在 '.self::day($due).' 后删除', $due, '已经装好的客户照常使用，请继续提供服务；还没装的在删除前仍可安装。');
            $this->buyers->warn($p, $rv, $due);

            return ['product_id' => $id, 'status' => $this->status($p), 'deleted' => false, 'delete_due_at' => $due];
        });
    }

    public function restore(array $in, object $rv): array
    {
        return $this->locked($in, function (object $p) use ($rv) {
            $id = (int) $p->id;
            $this->holds->lift($id, ['DELETE', 'OFF', 'PAUSE'], '双人批准找回', $this->by($rv), true);
            $to = $this->deletion->restore($p, (string) $rv->reason, $this->by($rv), (int) $rv->id);
            $this->notify->owner($p, 'govern.product.resumed', '您的商品「'.$p->title.'」已由平台找回', '平台限制已解除。商品现在是「'.Actions::status($to).'」，需要您自己重新上架。', 'grs:'.$rv->id);

            return ['product_id' => $id, 'status' => $to, 'deleted' => false];
        });
    }

    /** 按轻重下架；返回下架后的状态。别的状态（伙伴自己改过、已冻结）不动，靠限制拦住重新上架 */
    private function takeDown(object $p, string $level, object $rv): string
    {
        $id = (int) $p->id;
        $ctx = ['review_id' => (int) $rv->id, 'level' => $level];
        if ($level === 'NONE') {
            in_array($p->status, ['ON_SALE', 'PAUSED'], true) && $this->sm->transition($id, 'OFF_SHELF', (string) $rv->reason, $this->by($rv), $ctx + ['by' => 'platform']);
        } elseif (in_array($p->status, ['ON_SALE', 'PAUSED', 'OFF_SHELF'], true)) {
            $this->sm->transition($id, 'FORCE_DELISTED', (string) $rv->reason, $this->by($rv), $ctx);
        }
        DB::table('mkt_products')->where('id', $id)->update(['on_sale_from' => null, 'on_sale_to' => null, 'updated_at' => now()]);

        return $this->status($p);
    }

    private function endEmergency(object $p, object $rv): void
    {
        $this->holds->lift((int) $p->id, ['EMERGENCY'], '审批已通过，改为正式处理', $this->by($rv));
    }

    private function fields(object $p, object $rv, string $level): array
    {
        return ['review_id' => (int) $rv->id, 'reason_code' => $rv->reason_code ?? 'OTHER', 'reason' => mb_substr((string) $rv->reason, 0, 500), 'level' => $level,
            'prev_status' => (string) $p->status, 'created_by' => (int) $rv->requested_by, 'install_stop' => false];
    }

    private function tell(object $p, object $rv, string $what, string $due, string $clients = '已购买的客户不受影响，请继续提供服务。'): void
    {
        $this->notify->owner($p, 'govern.product.disposed', '您的商品「'.$p->title.'」'.$what, self::why($rv).$clients
            .(GovernSwitch::on('use_product_requests') ? '您可以在 '.self::day($due).' 前申诉。' : '有疑问请联系平台。'), 'gdis:'.$rv->id); // 伙伴端申诉页和开关一起上线
    }

    /** 停止安装：告诉装了它的企业。原因用分类，不带平台写给伙伴的说明 */
    private function tellInstalled(object $p, object $rv): int
    {
        $ids = DB::table('lic_installations')->where('product_id', $p->id)->whereIn('state', ['INSTALLING', 'ACTIVE', 'PARTIAL'])->distinct()->pluck('company_id')->all();
        foreach ($ids as $cid) {
            $this->notify->company('govern.product.install_stop', (int) $cid, '应用「'.$p->title.'」有安全问题，建议先停用',
                '平台已停止它的销售和安装，原因：'.(Actions::REASONS[$rv->reason_code ?? ''] ?? '安全问题').'。您现有的数据没有改动，建议先停用并联系平台。', 'gstop:'.$rv->id, '/app-market/my-apps');
        }

        return count($ids);
    }

    public static function why(object $rv): string
    {
        return '原因：'.(Actions::REASONS[$rv->reason_code ?? 'OTHER'] ?? '其他').'。说明：'.Text::rtrim((string) $rv->reason, '。 ').'。';
    }

    public static function day(string $ts): string
    {
        return (string) Clock::parse($ts)?->format('n 月 j 日 H:i');
    }

    private function by(object $rv): int
    {
        return (int) ($rv->reviewer_id ?? $rv->reviewed_by ?? 0);
    }

    private function status(object $p): string
    {
        return (string) DB::table('mkt_products')->where('id', $p->id)->value('status');
    }

    private function locked(array $in, callable $fn): array
    {
        return DB::transaction(fn () => $fn(ProductDeletion::lock((int) $in['product_id'])));
    }
}
