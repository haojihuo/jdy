<?php

namespace App\Modules\License\Services;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\Core\Services\Outbox;
use App\Modules\Core\Services\Sequence;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 授权（契约 §4.2 类名与签名固定；C1 C2 C4 K6 K7 K15）。
 *   grant($spec)  {company_id, product_id, sku_id?, type, mode, source, source_ref, starts_at?, expires_at?, seats?, parent_license_id?,
 *                  source_order_no?, order_line_id?, update_until?, max_instances?, period_months?, edition?, version_policy?}
 *                 source_ref 唯一 = 幂等：重复调用返回同一个 id
 *   extend($id, $until, $sourceRef)        续费 / 转正：同 sourceRef 只生效一次；任何阶段续费恢复 ACTIVE（K15）
 *   revoke($id, REFUNDED|REVOKED, ...)     子授权一起收回
 *   convertToCopy($id, $reason)            K7：MANAGED → COPY 永久副本，之后不再升级（唯一的 MANAGED → COPY 路径，C4）
 * 每次状态变化：记 lic_events → Outbox 作废网关快照（GATEWAY_CACHE_BUST）→ 需要时派 installer license_enforce（INSTALLER_ENFORCE）。
 */
final class Licenses
{
    public const STATES = ['ACTIVE', 'GRACE', 'READONLY', 'SUSPENDED', 'TRIAL_FROZEN', 'EXPIRED', 'REFUNDED', 'REVOKED'];

    /** 视为「已拥有」（不能再买，只能续费 / 安装）的状态 */
    public const HELD = ['ACTIVE', 'GRACE', 'READONLY', 'SUSPENDED', 'TRIAL_FROZEN'];

    /** 能运行（网关放行写操作）的状态 */
    public const RUNNABLE = ['ACTIVE', 'GRACE'];

    public function __construct(private readonly Sequence $seq, private readonly Outbox $outbox) {}

    public function grant(array $spec): int
    {
        foreach (['company_id', 'product_id', 'type', 'mode', 'source', 'source_ref'] as $k) {
            if (empty($spec[$k])) {
                throw MarketException::validation([$k => ['发授权缺少 '.$k]]);
            }
        }
        if (! in_array($spec['type'], ['FREE', 'PERPETUAL', 'SUBSCRIPTION', 'TRIAL', 'GIFT', 'BUNDLED'], true) || ! in_array($spec['mode'], ['COPY', 'MANAGED'], true)) {
            throw MarketException::validation(['type' => ['授权类型或模式不对']]);
        }
        $ref = mb_substr((string) $spec['source_ref'], 0, 128);
        $existing = DB::table('lic_licenses')->where('source_ref', $ref)->value('id');
        if ($existing) {
            return (int) $existing;
        }
        $now = Clock::now();
        $row = [
            'license_no' => $this->seq->next('LC'), 'company_id' => (int) $spec['company_id'], 'product_id' => (int) $spec['product_id'],
            'sku_id' => $spec['sku_id'] ?? null, 'type' => $spec['type'], 'mode' => $spec['mode'], 'state' => 'ACTIVE', 'source' => $spec['source'],
            'source_ref' => $ref, 'source_order_no' => $spec['source_order_no'] ?? null, 'order_line_id' => $spec['order_line_id'] ?? null,
            'parent_license_id' => $spec['parent_license_id'] ?? null, 'renewed_from_id' => $spec['renewed_from_id'] ?? null,
            'starts_at' => $spec['starts_at'] ?? Clock::ts($now), 'expires_at' => $spec['expires_at'] ?? null,
            'update_until' => $spec['update_until'] ?? ($spec['type'] === 'PERPETUAL' ? $now->addMonths((int) config('market.license.update_months', 12))->format('Y-m-d H:i:s') : null),
            'seats' => $spec['seats'] ?? null, 'max_instances' => max(1, (int) ($spec['max_instances'] ?? config('market.license.max_instances', 1))),
            'version_policy' => isset($spec['version_policy']) ? json_encode($spec['version_policy'], JSON_UNESCAPED_UNICODE) : null,
            'edition' => $spec['edition'] ?? null, 'period_months' => $spec['period_months'] ?? null, 'state_changed_at' => Clock::ts($now),
            'meta' => isset($spec['meta']) ? json_encode($spec['meta'], JSON_UNESCAPED_UNICODE) : null, 'created_at' => now(), 'updated_at' => now(),
        ];
        try {
            $id = (int) DB::table('lic_licenses')->insertGetId($row);
        } catch (QueryException $e) {
            $id = (int) DB::table('lic_licenses')->where('source_ref', $ref)->value('id');
            if ($id <= 0) {
                throw $e;
            }

            return $id;
        }
        $this->event($id, 'GRANTED', null, 'ACTIVE', (string) $spec['source'], null, ['source_ref' => $ref]);
        $this->bust((int) $spec['company_id']);
        MarketEvents::emit('license.granted', ['license_id' => $id, 'company_id' => (int) $spec['company_id'], 'product_id' => (int) $spec['product_id'], 'type' => $spec['type']], 'lg:'.$ref);

        return $id;
    }

    public function extend(int $licenseId, string $until, string $sourceRef): void
    {
        $prev = null;
        DB::transaction(function () use ($licenseId, $until, $sourceRef, &$prev) {
            $l = DB::table('lic_licenses')->where('id', $licenseId)->lockForUpdate()->first() ?? throw MarketException::licenseNotFound();
            if (DB::table('lic_events')->where('license_id', $licenseId)->where('type', 'EXTENDED')->where('reason', mb_substr($sourceRef, 0, 255))->exists()) {
                return; // 幂等
            }
            if (in_array($l->state, ['REFUNDED', 'REVOKED'], true)) {
                throw MarketException::stateConflict((string) $l->state, self::HELD, '授权已退款或吊销，不能续期');
            }
            $prev = (string) $l->state;
            DB::table('lic_licenses')->where('id', $licenseId)->update([
                'expires_at' => $until, 'state' => 'ACTIVE', 'grace_ends_at' => null, 'readonly_ends_at' => null, 'retention_ends_at' => null, 'frozen_ends_at' => null,
                'state_changed_at' => $prev === 'ACTIVE' ? $l->state_changed_at : Clock::ts(), 'cas' => DB::raw('cas + 1'), 'updated_at' => now(),
            ]);
            $this->event($licenseId, 'EXTENDED', $prev, 'ACTIVE', $sourceRef, null, ['until' => $until, 'from' => $l->expires_at]);
            if (in_array($prev, ['READONLY', 'SUSPENDED', 'EXPIRED', 'TRIAL_FROZEN'], true)) {
                $this->enforce($l, 'restore', 'renewed');
            }
            $this->bust((int) $l->company_id);
        });
    }

    public function revoke(int $licenseId, string $state, string $reason, ?int $operatorId = null): void
    {
        if (! in_array($state, ['REFUNDED', 'REVOKED'], true)) {
            throw MarketException::validation(['state' => ['只能是 REFUNDED 或 REVOKED']]);
        }
        $l = DB::table('lic_licenses')->where('id', $licenseId)->first() ?? throw MarketException::licenseNotFound();
        if (in_array($l->state, ['REFUNDED', 'REVOKED'], true)) {
            return;
        }
        $this->setState($l, $state, $reason, $operatorId, ['end_reason' => mb_substr($reason, 0, 255)]);
        $this->enforce($l, 'suspend', strtolower($state));
        foreach (DB::table('lic_licenses')->where('parent_license_id', $licenseId)->pluck('id') as $child) {
            $this->revoke((int) $child, $state, $reason, $operatorId);
        }
    }

    public function convertToCopy(int $licenseId, string $reason): void
    {
        $l = DB::table('lic_licenses')->where('id', $licenseId)->first() ?? throw MarketException::licenseNotFound();
        if ($l->mode === 'COPY' && $l->converted_at !== null) {
            return;
        }
        if ($l->mode !== 'MANAGED' || in_array($l->state, ['REFUNDED', 'REVOKED'], true)) {
            throw MarketException::stateConflict((string) $l->state, ['ACTIVE', 'GRACE', 'READONLY', 'SUSPENDED'], '只有托管授权能转为永久副本');
        }
        DB::table('lic_licenses')->where('id', $licenseId)->update([
            'type' => 'PERPETUAL', 'mode' => 'COPY', 'state' => 'ACTIVE', 'expires_at' => null, 'grace_ends_at' => null, 'readonly_ends_at' => null, 'retention_ends_at' => null,
            'update_until' => Clock::ts(), 'auto_renew' => false, 'converted_at' => Clock::ts(), 'copy_convert_at' => null, 'state_changed_at' => Clock::ts(),
            'cas' => DB::raw('cas + 1'), 'updated_at' => now(),
        ]);
        $this->event($licenseId, 'CONVERTED_TO_COPY', (string) $l->state, 'ACTIVE', $reason);
        // installer 把安装实例改成副本（解除结构锁）；之前被停用的入口一并还原
        $this->enforce($l, 'unmanage', 'convert_to_copy');
        $this->bust((int) $l->company_id);
    }

    /** sweep / 售后等内部用：改状态 + 记事件 + 作废快照 */
    public function setState(object $l, string $to, string $reason, ?int $operatorId = null, array $extra = []): void
    {
        $n = DB::table('lic_licenses')->where('id', $l->id)->where('cas', $l->cas)->update(['state' => $to, 'state_changed_at' => Clock::ts(), 'cas' => DB::raw('cas + 1'), 'updated_at' => now()] + $extra);
        if ($n !== 1) {
            throw MarketException::stateConflict((string) $l->state, [], '授权正在被别的操作修改，请重试');
        }
        $this->event((int) $l->id, 'STATE', (string) $l->state, $to, $reason, $operatorId);
        $this->bust((int) $l->company_id);
        MarketEvents::emit('license.state', ['license_id' => (int) $l->id, 'company_id' => (int) $l->company_id, 'product_id' => (int) $l->product_id, 'from' => $l->state, 'to' => $to, 'reason' => $reason],
            'ls:'.$l->id.':'.$l->state.':'.$to.':'.$l->cas);
    }

    /** 企业对某商品的「持有」授权（不含已退款、吊销、过期的）。$forDeduct = 凑单抵扣口径：只认 ACTIVE 的买断 / 免费 / 赠送 / 无到期组合子授权 */
    public function ownedFor(int $companyId, int $productId, bool $forDeduct = false): ?array
    {
        $q = DB::table('lic_licenses')->where('company_id', $companyId)->where('product_id', $productId);
        if ($forDeduct) {
            $q->where('state', 'ACTIVE')->whereIn('type', ['PERPETUAL', 'FREE', 'GIFT', 'BUNDLED'])->whereNull('expires_at');
        } else {
            $q->whereIn('state', self::HELD);
        }
        $row = $q->orderByRaw("CASE WHEN type = 'TRIAL' THEN 1 ELSE 0 END")->orderByDesc('id')->first();

        return $row === null ? null : (array) $row;
    }

    /** 席位分配（M1 §4.2；超管不计席位由网关判断）。整组替换 */
    public function assignSeats(int $licenseId, int $companyId, array $userIds, int $operatorId): array
    {
        $l = DB::table('lic_licenses')->where('id', $licenseId)->where('company_id', $companyId)->first() ?? throw MarketException::licenseNotFound();
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn ($v) => $v > 0)));
        if ($l->seats !== null && count($ids) > (int) $l->seats) {
            throw MarketException::seatLimit((int) $l->seats, count($ids));
        }
        DB::transaction(function () use ($licenseId, $ids, $operatorId) {
            DB::table('lic_seats')->where('license_id', $licenseId)->whereNotIn('user_id', $ids ?: [0])->delete();
            foreach ($ids as $u) {
                DB::table('lic_seats')->insertOrIgnore(['license_id' => $licenseId, 'user_id' => $u, 'assigned_by' => $operatorId, 'created_at' => now()]);
            }
        });
        $this->event($licenseId, 'SEATS', null, null, 'assign', $operatorId, ['user_ids' => $ids]);
        $this->bust((int) $l->company_id);

        return ['seats' => $l->seats !== null ? (int) $l->seats : null, 'assigned' => count($ids), 'user_ids' => $ids];
    }

    public function event(int $licenseId, string $type, ?string $from, ?string $to, ?string $reason, ?int $operatorId = null, array $data = []): void
    {
        DB::table('lic_events')->insert(['license_id' => $licenseId, 'type' => $type, 'from_state' => $from, 'to_state' => $to, 'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
            'operator_id' => $operatorId, 'data' => $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : null, 'created_at' => now()]);
    }

    /** 网关运行时快照作废（Outbox 重试） */
    public function bust(int $companyId): void
    {
        $this->outbox->enqueue('GATEWAY_CACHE_BUST', ['company_id' => $companyId], 'bust:'.$companyId.':'.Clock::now()->format('YmdHi'));
    }

    /**
     * 派 installer license_enforce（停用 / 还原数据工厂定时、消息、单据转换、二维码、AI 工具；unmanage = 托管转副本）。
     * MARKET_LICENSE_ENFORCE != on 时 installer 只记录不执行（契约 §7.2），payload 里带 enforce_mode 告诉它。
     */
    public function enforce(object $l, string $action, string $reason): void
    {
        $installs = DB::table('lic_installations')->where('license_id', $l->id)->whereNotIn('state', ['UNINSTALLED', 'ROLLED_BACK', 'FAILED'])->pluck('installation_id')->all();
        if ($installs === []) {
            return;
        }
        $this->outbox->enqueue('INSTALLER_TASK', [
            'task_type' => 'license_enforce', 'company_id' => (int) $l->company_id, 'license_id' => (int) $l->id,
            'payload' => ['action' => $action, 'reason' => $reason, 'installation_ids' => $installs, 'enforce_mode' => (string) config('market.license_enforce', 'off')],
            'idempotency_key' => 'enf:'.$l->id.':'.$action.':'.$l->cas,
        ], 'enf:'.$l->id.':'.$action.':'.$l->cas);
    }
}
