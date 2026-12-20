<?php

namespace App\Modules\Core\Services;

use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 契约 §4：伙伴专属权益（p_*）的取值与计数，形状照 billing 的 check / reserve / concurrency。
 *
 * 取值（多身份合并，P1 §3.3）：只看「权益生效」的身份（ACTIVE / GRACE，且没被 PLATFORM_FROZEN / EXPELLED），
 *   且该身份的角色类型具备这个 key 要求的能力（required_caps 满足其一）。
 *   BOOL 取或；NUM / DAILY / MONTHLY / STOCK 取大（-1 = 不限，最大）；ENUM 取档位最高的身份的值。
 * 计数以主体为单位（契约签名是 subjectId），按北京时间分日 / 月；STOCK 是同时占用数（release 归还）。
 * 并发安全：先锁计数行（SELECT … FOR UPDATE）再判断，MySQL 上多进程同时 acquire 不会超发（tests/Concurrency）。
 */
class PartnerEntitlements
{
    public const COUNTED = ['DAILY', 'MONTHLY', 'STOCK'];

    public function __construct(private readonly PartnerDirectory $directory) {}

    /** 多身份已合并的值。没有任何身份给这个 key 时返回字典默认值（BOOL → false，数值 → 0，ENUM → null） */
    public function value(int $subjectId, string $key): int|bool|string|null
    {
        $def = $this->definition($key);
        $values = $this->contributions($subjectId, $key, $def);
        $type = (string) $def->type;
        if ($values === []) {
            return $this->defaultValue($def);
        }
        if ($type === 'BOOL') {
            foreach ($values as $v) {
                if ((int) $v['value'] !== 0) {
                    return true;
                }
            }

            return false;
        }
        if ($type === 'ENUM') {
            usort($values, fn ($a, $b) => $b['tier_rank'] <=> $a['tier_rank']);

            return $values[0]['value_str'];
        }
        $max = 0;
        foreach ($values as $v) {
            $n = (int) $v['value'];
            if ($n === -1) {
                return -1;
            }
            $max = max($max, $n);
        }

        return $max;
    }

    /** @return array{allowed:bool, limit:int, used:int, key:string, name:string} limit = -1 表示不限 */
    public function check(int $subjectId, string $key, int $qty = 1): array
    {
        $def = $this->definition($key);
        $limit = $this->limitOf($subjectId, $key, $def);
        $used = $this->usedOf($subjectId, $key, $def);

        return ['allowed' => $limit === -1 || $used + max(0, $qty) <= $limit, 'limit' => $limit, 'used' => $used, 'key' => $key, 'name' => (string) $def->name];
    }

    /**
     * 占用 / 计数。同一幂等键重复调用不重复计数（返回 idempotent=true）。超限抛 PARTNER_QUOTA_EXCEEDED {key,name,limit,used}。
     *
     * @return array{allowed:bool, limit:int, used:int, key:string, idempotent:bool}
     */
    public function acquire(int $subjectId, string $key, string $idempotencyKey, int $qty = 1): array
    {
        $def = $this->definition($key);
        $type = (string) $def->type;
        if (! in_array($type, self::COUNTED, true)) {
            throw PartnerException::validation(['key' => ['「'.$def->name.'」不是计数类权益，用 value() / check() 判断即可']]);
        }
        $qty = max(1, $qty);
        $idempotencyKey = mb_substr($idempotencyKey, 0, 128);
        if ($idempotencyKey === '') {
            throw PartnerException::validation(['idempotency_key' => ['幂等键不能为空']]);
        }
        $limit = $this->limitOf($subjectId, $key, $def);
        $period = Clock::periodKey($type);

        // 计数行先在事务外建好（自动提交）：若在事务里 insertOrIgnore，唯一键冲突会拿到共享锁，再 FOR UPDATE 时多进程互相死锁（MySQL 并发测试实测）
        DB::table('pt_entitlement_counters')->insertOrIgnore(['subject_id' => $subjectId, 'key' => $key, 'period' => $period, 'used' => 0, 'created_at' => now(), 'updated_at' => now()]);

        return DB::transaction(function () use ($subjectId, $key, $def, $type, $qty, $idempotencyKey, $limit, $period) {
            $counter = DB::table('pt_entitlement_counters')->where('subject_id', $subjectId)->where('key', $key)->where('period', $period)->lockForUpdate()->first();
            $slot = DB::table('pt_entitlement_slots')->where('subject_id', $subjectId)->where('key', $key)->where('slot_key', $idempotencyKey)->first();
            if ($slot !== null && $slot->released_at === null) {
                return ['allowed' => true, 'limit' => $limit, 'used' => (int) $counter->used, 'key' => $key, 'idempotent' => true];
            }
            $used = (int) $counter->used;
            if ($limit !== -1 && $used + $qty > $limit) {
                throw PartnerException::quotaExceeded($key, (string) $def->name, $limit, $used);
            }
            if ($slot !== null) {
                // 同一个键释放后再次占用（例如委托重新开始）：复用这行
                DB::table('pt_entitlement_slots')->where('id', $slot->id)->update(['period' => $period, 'qty' => $qty, 'acquired_at' => now(), 'released_at' => null]);
            } else {
                DB::table('pt_entitlement_slots')->insert(['subject_id' => $subjectId, 'key' => $key, 'slot_key' => $idempotencyKey, 'period' => $period, 'qty' => $qty, 'acquired_at' => now()]);
            }
            DB::table('pt_entitlement_counters')->where('id', $counter->id)->update(['used' => $used + $qty, 'updated_at' => now()]);

            return ['allowed' => true, 'limit' => $limit, 'used' => $used + $qty, 'key' => $key, 'idempotent' => false];
        }, 3); // 万一仍遇死锁，Laravel 自动重试
    }

    /** 归还占用（STOCK 必用；DAILY / MONTHLY 只在同一周期内退回，用于「操作失败退回次数」）。幂等，键不存在也不报错 */
    public function release(int $subjectId, string $key, string $idempotencyKey): void
    {
        $def = $this->definition($key);
        DB::transaction(function () use ($subjectId, $key, $def, $idempotencyKey) {
            $slot = DB::table('pt_entitlement_slots')->where('subject_id', $subjectId)->where('key', $key)->where('slot_key', mb_substr($idempotencyKey, 0, 128))->lockForUpdate()->first();
            if ($slot === null || $slot->released_at !== null) {
                return;
            }
            $current = Clock::periodKey((string) $def->type);
            $counter = DB::table('pt_entitlement_counters')->where('subject_id', $subjectId)->where('key', $key)->where('period', $slot->period)->lockForUpdate()->first();
            if ($counter !== null && $slot->period === $current) {
                DB::table('pt_entitlement_counters')->where('id', $counter->id)->update(['used' => max(0, (int) $counter->used - (int) $slot->qty), 'updated_at' => now()]);
            }
            DB::table('pt_entitlement_slots')->where('id', $slot->id)->update(['released_at' => now()]);
        });
    }

    /**
     * 主体全部 p_* 的快照（GET /me、内部 /entitlements/{companyId} 用）。
     *
     * @return array<string, array{name:string, type:string, value:mixed, used:?int}>
     */
    public function snapshot(int $subjectId): array
    {
        $out = [];
        foreach (DB::table('pt_entitlement_keys')->orderBy('sort')->get() as $def) {
            $value = $this->value($subjectId, (string) $def->key);
            $out[(string) $def->key] = [
                'name' => (string) $def->name,
                'type' => (string) $def->type,
                'value' => $value,
                'used' => in_array($def->type, self::COUNTED, true) ? $this->usedOf($subjectId, (string) $def->key, $def) : null,
            ];
        }

        return $out;
    }

    // ---------------------------------------------------------------- 内部

    private function definition(string $key): object
    {
        $def = DB::table('pt_entitlement_keys')->where('key', $key)->first();
        if ($def === null) {
            throw PartnerException::validation(['key' => ['未知的伙伴权益：'.$key]]);
        }

        return $def;
    }

    private function limitOf(int $subjectId, string $key, object $def): int
    {
        $v = $this->value($subjectId, $key);

        return is_bool($v) ? ($v ? -1 : 0) : (int) $v;
    }

    private function usedOf(int $subjectId, string $key, object $def): int
    {
        return (int) DB::table('pt_entitlement_counters')->where('subject_id', $subjectId)->where('key', $key)
            ->where('period', Clock::periodKey((string) $def->type))->value('used');
    }

    /** @return list<array{membership_id:int, value:int, value_str:?string, tier_rank:int}> */
    private function contributions(int $subjectId, string $key, object $def): array
    {
        $required = Clock::decode($def->required_caps);
        $rows = DB::table('pt_memberships as m')
            ->join('pt_plan_entitlements as e', 'e.plan_id', '=', 'm.plan_id')
            ->join('pt_plans as p', 'p.id', '=', 'm.plan_id')
            ->join('pt_subjects as s', 's.id', '=', 'm.subject_id')
            ->where('m.subject_id', $subjectId)
            ->whereIn('m.status', Rules::ENTITLED)
            ->where('e.key', $key)
            ->get(['m.id', 'm.status', 'm.role_type_id', 'm.role_type_version', 'm.hold_flags', 's.subject_type', 'e.value', 'e.value_str', 'p.tier_rank']);
        $out = [];
        foreach ($rows as $r) {
            $flags = Clock::decode($r->hold_flags);
            if (in_array('PLATFORM_FROZEN', $flags, true) || in_array('EXPELLED', $flags, true)) {
                continue;
            }
            // 用「有效能力」判断（含自然人只保留 CAP_CONSOLE / CAP_REFERRAL、限制标记屏蔽的能力），与 can() 口径一致
            if ($required !== [] && array_intersect($required, $this->directory->effectiveCapabilities($r, (string) $r->subject_type, $this->directory->roleTypeCapabilities((int) $r->role_type_id, (int) $r->role_type_version))) === []) {
                continue;
            }
            $out[] = ['membership_id' => (int) $r->id, 'value' => (int) $r->value, 'value_str' => $r->value_str, 'tier_rank' => (int) $r->tier_rank];
        }

        return $out;
    }

    private function defaultValue(object $def): int|bool|string|null
    {
        return match ((string) $def->type) {
            'BOOL' => in_array((string) $def->default_value, ['1', 'true'], true),
            'ENUM' => $def->default_value !== null ? (string) $def->default_value : null,
            default => (int) ($def->default_value ?? 0),
        };
    }
}
