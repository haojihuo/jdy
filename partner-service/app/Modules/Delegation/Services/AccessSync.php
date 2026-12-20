<?php

namespace App\Modules\Delegation\Services;

use App\Modules\Delegation\Support\Scope;
use App\Modules\Delegation\Support\Status;
use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 把委托单的「此刻谁能进哪边」推到 users-service（委托授权 → 决定能不能换 token、token 还算不算数）
 * 和 company-service（影子成员 → 下游权限解析要有 iam_user）。
 *
 * 规则（每次整组替换，幂等）：
 *  - 委托单进入终态 / 访问有效期已过 / 状态不在干活区间：伙伴员工的授权 = 空（已发 token 被删 + 网关缓存作废）。
 *  - 生产（客户企业）：只有「数据维护」类型才有；伙伴员工中角色能进生产的（lead、data_operator）。
 *  - 沙箱：伙伴员工（lead、builder、viewer）在干活状态；客户审核人在审核 / 验收状态（试填）。
 *  - 终态：授权删光，影子成员移除。
 * 授权失败不回滚业务状态：记 access_sync_error，定时任务每分钟重试（access_version ≠ access_synced_version）。
 * 即使这里一直失败，网关每 30 秒还会向 delegate-context 复核一次（状态不对就 401），所以吊销不依赖本同步成功。
 */
class AccessSync
{
    public function __construct(private readonly Upstream $up, private readonly GatewaySignal $gateway) {}

    /** 标记有变更并立即尝试同步；失败只记录，不抛。同步完再通知网关（W4：网关据此清上下文缓存、更新「企业有生效委托」标记） */
    public function touch(int $delegationId): bool
    {
        DB::table('dlg_delegations')->where('id', $delegationId)->update(['access_version' => DB::raw('access_version + 1'), 'updated_at' => now()]);

        $ok = $this->syncQuietly($delegationId);
        $this->gateway->changed($delegationId, 'access');

        return $ok;
    }

    public function syncQuietly(int $delegationId): bool
    {
        try {
            $this->sync($delegationId);

            return true;
        } catch (Throwable $e) {
            $msg = $e instanceof PartnerException ? $e->errorCode.': '.$e->getMessage() : $e->getMessage();
            DB::table('dlg_delegations')->where('id', $delegationId)->update(['access_sync_error' => mb_substr($msg, 0, 255)]);
            Log::warning('delegation.access_sync_failed', ['delegation_id' => $delegationId, 'error' => $msg]);

            return false;
        }
    }

    public function sync(int $delegationId): void
    {
        $d = DB::table('dlg_delegations')->where('id', $delegationId)->first();
        if ($d === null) {
            return;
        }
        $version = (int) $d->access_version;
        $types = Clock::decode($d->types);
        $scope = Clock::decode($d->scope_json);
        $now = Clock::now();
        $expired = $d->access_expires_at !== null && Clock::now()->greaterThanOrEqualTo(\Carbon\CarbonImmutable::parse((string) $d->access_expires_at, Clock::TZ));
        $final = Status::isFinal((string) $d->status) || $expired;

        if ($final) {
            // 先撤授权（token 立刻失效），再删影子成员
            $this->up->deleteGrants($delegationId, $expired ? 'access_expired' : strtolower((string) $d->status));
            $this->up->deleteMembers((int) $d->customer_company_id, $delegationId);
            if ($d->sandbox_company_id) {
                $this->up->deleteMembers((int) $d->sandbox_company_id, $delegationId);
            }
            DB::table('dlg_delegations')->where('id', $delegationId)->where('access_version', $version)
                ->update(['access_synced_version' => $version, 'access_sync_error' => null, 'access_revoked_at' => $d->access_revoked_at ?? now()]);

            return;
        }

        $staff = DB::table('dlg_staff')->where('delegation_id', $delegationId)->where('status', 'active')->get();
        $working = in_array((string) $d->status, Status::PARTNER_WORKING, true);
        $reviewing = in_array((string) $d->status, Status::REVIEWER_PREVIEW, true);
        $targets = (array) config('delegation.role_targets', []);
        $pick = function (string $kind, bool $withReviewers) use ($staff, $working, $reviewing, $targets): array {
            $items = [];
            foreach ($staff as $s) {
                if ($s->side === 'partner' && $working && in_array($kind, (array) ($targets[$s->role] ?? []), true)) {
                    $items[] = ['user_id' => (int) $s->user_id, 'role' => (string) $s->role, 'display_name' => $s->display_name];
                }
                if ($s->side === 'customer' && $withReviewers && $reviewing && $s->role === 'reviewer') {
                    $items[] = ['user_id' => (int) $s->user_id, 'role' => 'reviewer', 'display_name' => $s->display_name];
                }
            }

            return $items;
        };
        $memberPick = function (string $kind, bool $withReviewers) use ($staff, $targets): array {
            // 影子成员在委托存续期间一直保留（暂停时只撤授权），这样恢复后下游的成员 id 不变
            $items = [];
            foreach ($staff as $s) {
                if (($s->side === 'partner' && in_array($kind, (array) ($targets[$s->role] ?? []), true))
                    || ($withReviewers && $s->side === 'customer' && $s->role === 'reviewer')) {
                    $items[] = ['user_id' => (int) $s->user_id, 'role' => (string) $s->role, 'display_name' => $this->shadowName($s->display_name, (string) $s->side)];
                }
            }

            return $items;
        };

        $common = [
            'delegation_id' => $delegationId,
            'delegation_no' => (string) $d->no,
            'partner_subject_id' => (int) $d->partner_subject_id,
            'partner_name' => (string) ($d->partner_name ?? ''),
            'expires_at' => $d->access_expires_at !== null ? \Carbon\CarbonImmutable::parse((string) $d->access_expires_at, Clock::TZ)->toIso8601String() : $now->addDays(30)->toIso8601String(),
        ];

        $kinds = [];
        if (in_array('data', $types, true)) {
            $kinds['production'] = (int) $d->customer_company_id;
        }
        if ((in_array('build_new', $types, true) || in_array('modify', $types, true)) && $d->sandbox_company_id) {
            $kinds['sandbox'] = (int) $d->sandbox_company_id;
        }

        foreach ($kinds as $kind => $companyId) {
            $withReviewers = $kind === 'sandbox';
            $grants = $pick($kind, $withReviewers);
            $members = $memberPick($kind, $withReviewers);
            $scopeForCompany = $kind === 'production'
                ? ['systems' => array_map(static fn ($s) => $s + ['mode' => 'data'], Scope::dataScope($scope))]
                : ['systems' => []];
            $memberBody = $common + ['company_id' => $companyId, 'target_kind' => $kind, 'scope' => $scopeForCompany,
                'members' => array_map(static fn ($m) => ['user_id' => $m['user_id'], 'display_name' => $m['display_name'], 'role' => $m['role']], $members)];
            // 有成员：先建 / 更新影子成员再开授权（下游权限解析要有 iam_user）；没成员了：先撤授权再删成员
            if ($members !== []) {
                $this->up->putMembers($memberBody);
            }
            $this->up->putGrants($common + [
                'company_id' => $companyId, 'target_kind' => $kind, 'status' => 'active', 'scope_version' => (int) $d->scope_version,
                'items' => array_map(static fn ($g) => ['user_id' => $g['user_id'], 'role' => $g['role']], $grants),
            ]);
            if ($members === []) {
                $this->up->deleteMembers($companyId, $delegationId);
            }
        }

        DB::table('dlg_delegations')->where('id', $delegationId)->where('access_version', $version)
            ->update(['access_synced_version' => $version, 'access_sync_error' => null]);
    }

    private function shadowName(?string $name, string $side): string
    {
        $n = trim((string) $name);

        return mb_substr($n !== '' ? $n : ($side === 'customer' ? '审核人' : '服务商人员'), 0, 64);
    }
}
