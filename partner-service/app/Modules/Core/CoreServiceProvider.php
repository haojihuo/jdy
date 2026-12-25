<?php

namespace App\Modules\Core;

use App\Modules\Core\Contracts\ApplicationGate;
use App\Modules\Core\Contracts\NullApplicationGate;
use App\Modules\Core\Http\Controllers\Admin\CatalogAdminController;
use App\Modules\Core\Services\BillingClient;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\GiftService;
use App\Modules\Core\Services\GrantsSync;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Outbox;
use App\Modules\Core\Services\PartnerDirectory;
use App\Modules\Core\Services\PartnerEntitlements;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\Core\Services\PartnerOrders;
use Illuminate\Support\ServiceProvider;

/**
 * Core 模块注册（AppServiceProvider 自动发现）：
 *   - §4 四个服务按 scoped 单例（一次请求 / 一次命令内共享，测试里可 instance() 换掉）；
 *   - ApplicationGate 默认放行，B 在自己的 ServiceProvider 里 bind 覆盖（用 bindIf，谁后注册谁赢）；
 *   - 订单履约、补偿队列、双人审核执行器这几张静态注册表在这里挂上 Core 自己的处理函数。
 */
final class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([PartnerDirectory::class, PartnerEntitlements::class, PartnerLifecycle::class, Notifier::class, BillingClient::class] as $c) {
            $this->app->scopedIf($c);
        }
        $this->app->bindIf(ApplicationGate::class, NullApplicationGate::class);
        $this->app->scopedIf(\App\Modules\Core\Services\MenuNotifier::class);
        // V2 合作等级（product/20 §3：N2 读 PartnerTier::tierAt）
        $this->app->scopedIf(\App\Modules\Core\Services\TierCatalog::class);
        $this->app->scopedIf(\App\Modules\Core\Services\TierEngine::class);
        $this->app->bindIf(\App\Modules\Core\Contracts\PartnerTier::class, \App\Modules\Core\Services\TierEngine::class);
    }

    public function boot(): void
    {
        // billing 回调按 ref_type 分派（PartnerOrders::handleCallback）。其他模块用自己的 ref_type 注册即可
        PartnerOrders::fulfiller(PartnerOrders::REF_MEMBERSHIP, fn (object $o, array $cb) => app(PartnerLifecycle::class)->onMembershipPaid($o, $cb));
        PartnerOrders::fulfiller(PartnerOrders::REF_PLAN_CHANGE, fn (object $o, array $cb) => app(PartnerLifecycle::class)->onPlanChangePaid($o, $cb));
        PartnerOrders::fulfiller(PartnerOrders::REF_TOPUP, fn (object $o, array $cb) => app(PartnerLifecycle::class)->onTopupPaid($o, $cb));

        // 补偿队列（partner:outbox 每分钟跑）：调 billing 失败的动作在这里重放，处理函数必须幂等
        Outbox::handler('GRANTS_SYNC', fn (array $p) => app(GrantsSync::class)->syncNow((int) $p['membership_id']));
        Outbox::handler('GIFT_GRANT', fn (array $p) => app(GiftService::class)->retry((int) $p['grant_id']));
        Outbox::handler('WALLET_REFUND', fn (array $p) => app(\App\Modules\Core\Services\WalletRefunds::class)->retry($p));
        Outbox::handler('ORDER_REFUND', fn (array $p) => app(BillingClient::class)->refundOrder((int) $p['company_id'], (string) $p['order_no'], (int) $p['amount_cents'], (string) $p['key'], (string) ($p['reason'] ?? '退款')));
        // 业务已撤销、当时问不清 billing 有没有建成的单：查清了再关（仍问不清会抛错，队列接着重试）
        Outbox::handler('ORDER_CLOSE', fn (array $p) => app(PartnerOrders::class)->closeRequest((string) $p['request_no'], (string) ($p['reason'] ?? '')));

        // 双人审核：第二个平台管理员批准时才真正执行（DualReview::approve）
        // X1（R2 P1-2）：payload.reason_type = PLATFORM 为平台原因退出（年费按天退、保证金不冻结）
        $exit = fn (array $p, object $req) => tap(['membership_id' => (int) $p['membership_id'], 'reason_type' => $p['reason_type'] ?? null], fn () => app(PartnerLifecycle::class)->forceExit((int) $p['membership_id'], (string) $req->reason, (bool) ($p['expel'] ?? false), $p['reason_type'] ?? null));
        DualReview::executor('FORCE_EXIT', $exit);
        DualReview::executor('EXPEL', $exit);
        DualReview::executor('UNFLAG', function (array $p, object $req) {
            app(PartnerLifecycle::class)->setFlag((int) $p['membership_id'], (string) $p['flag'], false, (string) $req->reason, (int) $req->requested_by);

            return ['membership_id' => (int) $p['membership_id'], 'flag' => $p['flag'], 'on' => false];
        });
        // 契约 61 §8：冻结 / 停用会锁住伙伴全部商品，两个人才执行。已是目标状态算成功；等审批期间身份已退出 → 单子记「执行失败」并关闭
        $live = static function (int $mid): object {
            $m = \Illuminate\Support\Facades\DB::table('pt_memberships')->where('id', $mid)->first(['status']);
            if ($m === null || ! in_array($m->status, \App\Modules\Core\Services\Rules::DEPOSIT_COUNTED, true)) {
                throw new \RuntimeException('这个伙伴身份已经不在合作中（'.($m->status ?? '不存在').'），没有执行');
            }

            return $m;
        };
        DualReview::executor('FLAG_ON', static function (array $p, object $req) use ($live): array {
            $live((int) $p['membership_id']);
            app(PartnerLifecycle::class)->setFlag((int) $p['membership_id'], (string) $p['flag'], true, (string) $req->reason, (int) $req->requested_by);

            return ['membership_id' => (int) $p['membership_id'], 'flag' => $p['flag'], 'on' => true];
        });
        DualReview::executor('DEACTIVATE', static function (array $p, object $req) use ($live): array {
            if ($live((int) $p['membership_id'])->status !== 'DEACTIVATED') {
                app(PartnerLifecycle::class)->deactivate((int) $p['membership_id'], (string) $req->reason, (int) $req->requested_by);
            }

            return ['membership_id' => (int) $p['membership_id'], 'status' => 'DEACTIVATED'];
        });
        DualReview::executor('WALLET_REFUND', fn (array $p, object $req) => app(\App\Modules\Core\Services\WalletRefunds::class)->approve($p, (int) $req->reviewer_id));
        DualReview::executor('DEPOSIT_REFUND', fn (array $p, object $req) => app(\App\Modules\Core\Services\ExitSettlement::class)->approveDepositRefund($p, (int) $req->reviewer_id));
        // B 的「恢复」流程结束：CoreAdapter 见到 reactivate() 会直接调；旧版 B 只发 flow.reactivate_approved，这里兜底订阅（reactivate 对已生效幂等）
        \App\Modules\Core\Events\PartnerEvents::on('flow.reactivate_approved', function (\App\Modules\Core\Events\PartnerEvent $e) {
            $mid = (int) ($e->payload['membership_id'] ?? 0);
            if ($mid > 0) {
                app(PartnerLifecycle::class)->reactivate($mid, $e->payload);
            }
        });
        // K 包：所有模块的 exit_requested 监听器都执行完（D/E/F/G 已登记义务）之后，才判断「无未结义务 → EXITED」
        \App\Modules\Core\Events\PartnerEvents::afterAll('membership.exit_requested', function (\App\Modules\Core\Events\PartnerEvent $e) {
            $mid = (int) ($e->payload['membership_id'] ?? 0);
            if ($mid > 0) {
                app(PartnerLifecycle::class)->tryCompleteExit($mid);
            }
        });
        // W5（Y §4）：已退出主体的违约金撤销退回保证金后，自动发起 WALLET_REFUND 双人审核单（只发起、不执行；幂等）
        \App\Modules\Core\Events\PartnerEvents::on('billing.penalty_reversed', [\App\Modules\Core\Services\ExitedPenaltyRefunds::class, 'handle']);
        DualReview::executor('ROLE_FORCE_CAPS',fn (array $p) => CatalogAdminController::publish((int) $p['role_type_id'], true));

        // 身份有任何变化（申请、入驻中、通过、驳回、撤回、超时、标记、退出……）→ 让网关作废这家企业的菜单缓存。
        // 审核、超时是平台或定时任务触发的，网关从请求里看不出是哪家企业，所以由这里推
        \App\Modules\Core\Events\PartnerEvents::on('membership.*', fn (\App\Modules\Core\Events\PartnerEvent $e) => app(\App\Modules\Core\Services\MenuNotifier::class)->companyChanged((int) ($e->payload['company_id'] ?? 0)));

        // V2 合作等级：平台手工指定等级 / 修改分成比例，都要另一位平台管理员复核才执行（发起人 = 第一位审核人）
        DualReview::executor('TIER_ASSIGN', fn (array $p, object $req) => app(\App\Modules\Core\Services\TierEngine::class)
            ->assign((int) $p['subject_id'], (string) $p['tier_code'], (string) $req->reason, (int) $req->requested_by, (int) $req->reviewer_id, (int) $req->id));
        DualReview::executor('TIER_CONFIG', fn (array $p, object $req) => app(\App\Modules\Core\Services\TierCatalog::class)
            ->apply((string) $p['tier_code'], (array) ($p['changes'] ?? []), (int) $req->reviewer_id, (int) $req->id, (string) $req->reason));
        // 开通即定等级（基础档，或已有足够有效客户时直接到对应档）；退出记时间线
        \App\Modules\Core\Events\PartnerEvents::on('membership.activated', fn (\App\Modules\Core\Events\PartnerEvent $e) => app(\App\Modules\Core\Services\TierEngine::class)->onActivated((int) ($e->payload['membership_id'] ?? 0)));
        \App\Modules\Core\Events\PartnerEvents::on('membership.exited', fn (\App\Modules\Core\Events\PartnerEvent $e) => app(\App\Modules\Core\Services\TierEngine::class)->onExited((int) ($e->payload['subject_id'] ?? 0)));
    }
}
