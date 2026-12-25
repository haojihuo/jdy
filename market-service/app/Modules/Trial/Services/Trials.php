<?php

namespace App\Modules\Trial\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\InstallGate;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Core\Services\InstallerClient;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Outbox;
use App\Modules\Core\Services\Sequence;
use App\Modules\License\Services\Installations;
use App\Modules\License\Services\Licenses;
use App\Modules\Service\Services\FulfilClient;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 试装（总控补充，开关 MARKET_DEMO_TRIAL_ENABLED → market.features.demo_trial，默认关）：
 *   REQUESTED →（Outbox MS2_TRIAL）partner MarketFulfil 建沙箱企业（调 Sandbox 现有内部能力，partner 侧判 sandbox 开关）
 *   → 给沙箱企业发 TRIAL / MANAGED 授权（source DEMO，到期 = 72 小时）→ 安装令牌 → MI install 任务（payload.lane = review、demo = true、readonly = true）
 *   → installer.installation.succeeded → READY（通知发起人）/ failed → FAILED（立即销毁）
 *   到期（或发起人提前结束）→ 收回授权 + partner 销毁沙箱企业 → DESTROYED。
 * 只读：演示授权只发给沙箱企业，客户企业里不装任何东西；进入沙箱看演示需要 users-service 的委托身份（本轮未开放，见交接单）。
 */
final class Trials
{
    public const LIVE = ['REQUESTED', 'INSTALLING', 'READY'];

    public function __construct(private readonly Catalog $catalog, private readonly Sequence $seq, private readonly Outbox $outbox, private readonly Notifier $notifier) {}

    public function create(int $companyId, int $userId, int $productId): object
    {
        $p = $this->catalog->product($productId) ?? throw MarketException::productNotFound();
        if (! in_array($p['status'], ProductStateMachine::VISIBLE, true) || in_array($p['product_type'], ['SERVICE', 'BUNDLE'], true)) {
            throw MarketException::validation(['product_id' => ['这个商品不支持试装']]);
        }
        $v = app(InstallGate::class)->current($productId);
        if ($v === null || empty($v['package_sha256'])) {
            throw MarketException::stateConflict('NO_PACKAGE', [], '商品还没有可安装的版本');
        }
        if (DB::table('mkd_trials')->where('company_id', $companyId)->whereIn('status', self::LIVE)->count() >= (int) config('market_ms2.trial.max_active_per_company', 2)) {
            throw MarketException::validation(['product_id' => ['同时最多 '.config('market_ms2.trial.max_active_per_company', 2).' 个演示环境，请先结束已有的']]);
        }
        if (DB::table('mkd_trials')->where('company_id', $companyId)->where('product_id', $productId)->where('created_at', '>=', Clock::now()->subDays(30)->format('Y-m-d H:i:s'))->count()
            >= (int) config('market_ms2.trial.max_per_product_30d', 2)) {
            throw MarketException::validation(['product_id' => ['同一商品 30 天内最多试装 '.config('market_ms2.trial.max_per_product_30d', 2).' 次']]);
        }
        $no = $this->seq->next('DT');
        DB::table('mkd_trials')->insert(['trial_no' => $no, 'company_id' => $companyId, 'user_id' => $userId, 'product_id' => $productId, 'version_id' => (int) $v['id'],
            'package_sha256' => (string) $v['package_sha256'], 'status' => 'REQUESTED',
            'expires_at' => Clock::now()->addHours((int) config('market_ms2.trial.hours', 72))->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now()]);
        $this->outbox->enqueue('MS2_TRIAL', ['trial_no' => $no], 'ms2trial:'.$no);

        return $this->byNo($no);
    }

    /** Outbox 处理器：建沙箱 → 发演示授权 → 派安装任务。每步幂等（连不上抛出，Outbox 退避重试） */
    public function provision(string $no): void
    {
        $t = $this->byNo($no);
        if ($t->status !== 'REQUESTED') {
            return;
        }
        if ($t->expires_at <= Clock::ts()) {
            $this->fail($t, '超时未建好');

            return;
        }
        if (InstallGate::recalled($t->version_id)) { // 排队期间版本被召回，或商品停止安装
            $this->fail($t, '这个版本已召回或停止安装，请重新申请试用');

            return;
        }
        if ($t->sandbox_company_id === null) {
            try {
                $d = app(FulfilClient::class)->trialSandbox(['trial_no' => $t->trial_no, 'origin_company_id' => (int) $t->company_id, 'product_id' => (int) $t->product_id, 'expires_at' => $t->expires_at]);
            } catch (MarketException $e) {
                if ($e->errorCode === 'UPSTREAM_UNAVAILABLE') {
                    throw $e;
                }
                $this->fail($t, $e->errorCode === 'FEATURE_DISABLED' ? '沙箱功能暂未开放' : $e->errorCode.'：'.$e->getMessage());

                return;
            }
            DB::table('mkd_trials')->where('id', $t->id)->update(['sandbox_company_id' => (int) $d['sandbox_company_id'], 'updated_at' => now()]);
            $t = $this->byNo($no);
        }
        $licenses = app(Licenses::class);
        $lid = $licenses->grant(['company_id' => (int) $t->sandbox_company_id, 'product_id' => (int) $t->product_id, 'type' => 'TRIAL', 'mode' => 'MANAGED', 'source' => 'DEMO',
            'source_ref' => 'demo:'.$t->trial_no, 'expires_at' => $t->expires_at, 'meta' => ['trial_no' => $t->trial_no, 'origin_company_id' => (int) $t->company_id, 'readonly' => true]]);
        $l = DB::table('lic_licenses')->where('id', $lid)->first();
        $idem = 'demo:'.$t->trial_no;
        $res = app(InstallerClient::class)->createTask(['task_type' => 'install', 'company_id' => (int) $t->sandbox_company_id, 'license_id' => $lid,
            'version_id' => (int) $t->version_id, 'package_sha256' => (string) $t->package_sha256,
            'payload' => ['install_token' => app(Installations::class)->issueToken($l, (int) $t->version_id, (string) $t->package_sha256), 'mode' => 'MANAGED', 'lane' => 'review',
                'demo' => true, 'readonly' => true, 'trial_no' => $t->trial_no, 'target' => [], 'operator_id' => 0],
            'idempotency_key' => $idem]);
        $taskId = (string) ($res['task_id'] ?? '');
        if ($taskId === '') {
            throw MarketException::upstream('installer', 'installer 没有返回任务号');
        }
        DB::table('lic_tasks')->insertOrIgnore(['task_id' => $taskId, 'task_type' => 'install', 'company_id' => (int) $t->sandbox_company_id, 'license_id' => $lid,
            'idempotency_key' => $idem, 'status' => 'RUNNING', 'created_by' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('mkd_trials')->where('id', $t->id)->where('status', 'REQUESTED')->update(['status' => 'INSTALLING', 'license_id' => $lid, 'task_id' => $taskId, 'updated_at' => now()]);
    }

    /** installer.installation.*（MA 的 Installations 也会处理同一事件，更新 lic_installations） */
    public function onInstallerEvent(string $type, array $p): void
    {
        $lid = (int) ($p['license_id'] ?? 0);
        $t = $lid > 0 ? DB::table('mkd_trials')->where('license_id', $lid)->first() : null;
        if ($t === null || $t->status !== 'INSTALLING') {
            return;
        }
        $ev = substr($type, strrpos($type, '.') + 1);
        if (in_array($ev, ['succeeded', 'upgraded'], true)) {
            DB::table('mkd_trials')->where('id', $t->id)->where('status', 'INSTALLING')->update(['status' => 'READY', 'ready_at' => Clock::ts(),
                'installation_id' => isset($p['installation_id']) ? (string) $p['installation_id'] : null, 'updated_at' => now()]);
            $this->notifier->notify('market.trial.ready', [['company_id' => (int) $t->company_id, 'user_id' => (int) $t->user_id]], ['title' => '演示环境已就绪',
                'content' => '演示环境保留到 '.substr((string) $t->expires_at, 0, 16).'，到期自动销毁', 'link' => $this->link($t), 'ref' => 'dtr:'.$t->trial_no]);
        } elseif (in_array($ev, ['failed', 'rolled_back', 'rollback_incomplete'], true)) {
            $this->fail($t, '演示安装失败');
        }
    }

    public function end(object $t, string $reason): object
    {
        if (in_array($t->status, ['DESTROYED', 'DESTROYING'], true)) {
            return $t;
        }
        DB::table('mkd_trials')->where('id', $t->id)->update(['status' => 'DESTROYING', 'error' => $t->error ?? mb_substr($reason, 0, 500), 'updated_at' => now()]);
        $this->destroy($this->byNo($t->trial_no));

        return $this->byNo($t->trial_no);
    }

    /** 收回演示授权 + 销毁沙箱企业；partner 暂时不可用就留在 DESTROYING，定时任务重试 */
    public function destroy(object $t): void
    {
        if ($t->license_id) {
            $l = DB::table('lic_licenses')->where('id', $t->license_id)->first();
            if ($l !== null && ! in_array($l->state, ['REFUNDED', 'REVOKED'], true)) {
                app(Licenses::class)->revoke((int) $t->license_id, 'REVOKED', '演示环境销毁', 0);
            }
        }
        if ($t->sandbox_company_id) {
            try {
                app(FulfilClient::class)->destroyTrialSandbox($t->trial_no);
            } catch (MarketException $e) {
                if (in_array($e->errorCode, ['UPSTREAM_UNAVAILABLE', 'UPSTREAM_NOT_SUPPORTED'], true)) {
                    report($e);

                    return;
                }
                if ($e->errorCode !== 'NOT_FOUND') {
                    throw $e;
                }
            }
        }
        DB::table('mkd_trials')->where('id', $t->id)->update(['status' => 'DESTROYED', 'destroyed_at' => Clock::ts(), 'updated_at' => now()]);
    }

    public function sweep(): array
    {
        $out = ['expired' => 0, 'stuck' => 0, 'retried' => 0];
        $now = Clock::ts();
        foreach (DB::table('mkd_trials')->whereIn('status', self::LIVE)->where('expires_at', '<=', $now)->limit(50)->get() as $t) {
            $this->safe(fn () => $this->end($t, '72 小时到期'), $out, 'expired');
        }
        $stuckBefore = Clock::now()->subMinutes(60)->format('Y-m-d H:i:s');
        foreach (DB::table('mkd_trials')->where('status', 'INSTALLING')->where('updated_at', '<=', $stuckBefore)->limit(50)->get() as $t) {
            $this->safe(fn () => $this->fail($t, '安装超过 60 分钟没有结果'), $out, 'stuck');
        }
        foreach (DB::table('mkd_trials')->whereIn('status', ['DESTROYING', 'FAILED'])->limit(50)->get() as $t) {
            $this->safe(fn () => $this->destroy($t), $out, 'retried');
        }

        return $out;
    }

    public function byNo(string $no): object
    {
        return DB::table('mkd_trials')->where('trial_no', $no)->first() ?? throw MarketException::notFound('试装不存在');
    }

    public function shape(object $t): array
    {
        $a = (array) $t;
        $a['product_title'] = DB::table('mkt_products')->where('id', $t->product_id)->value('title');
        // 进入沙箱需要 users-service 的委托身份（总控：委托第二批后另派小包），本轮不给入口
        $a['entry_available'] = false;
        $a['readonly'] = true;

        return $a;
    }

    /** MKI：企业端没有单独的试装页，通知落到商品详情页（「试装演示」按钮在那里） */
    private function link(object $t): string
    {
        return '/app-market/detail?code='.rawurlencode((string) DB::table('mkt_products')->where('id', $t->product_id)->value('code')).'&trial='.$t->trial_no;
    }

    private function fail(object $t, string $why): void
    {
        DB::table('mkd_trials')->where('id', $t->id)->whereIn('status', ['REQUESTED', 'INSTALLING'])->update(['status' => 'FAILED', 'error' => mb_substr($why, 0, 500), 'updated_at' => now()]);
        $this->destroy($this->byNo($t->trial_no));
        $this->notifier->notify('market.trial.failed', [['company_id' => (int) $t->company_id, 'user_id' => (int) $t->user_id]], ['title' => '演示环境创建失败', 'content' => $why,
            'link' => $this->link($t), 'ref' => 'dtf:'.$t->trial_no]);
    }

    private function safe(callable $fn, array &$out, string $k): void
    {
        try {
            $fn();
            $out[$k]++;
        } catch (MarketException $e) {
            report($e);
        }
    }
}
