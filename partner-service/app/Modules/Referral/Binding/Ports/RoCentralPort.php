<?php

namespace App\Modules\Referral\Binding\Ports;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * central_ro 实现：
 *   companies       中心库（company-service 主库，连接默认库）：id、name、creator_user_id、status、created_at
 *   users           users-service 库（config referral.users_db）：id、mobile、name、status、created_at
 *   user_companies  同上：user_id、company_id、member_status
 */
final class RoCentralPort implements CentralPort
{
    private function db()
    {
        if (! (bool) config('partner.ro_enabled')) {
            throw new CentralUnavailable('只读库没有配置');
        }

        return DB::connection('central_ro');
    }

    private function u(string $table): string
    {
        $db = trim((string) config('referral.users_db', ''));

        return $db === '' ? $table : $db.'.'.$table;
    }

    private function run(string $what, callable $fn): mixed
    {
        try {
            return $fn($this->db());
        } catch (CentralUnavailable $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('referral.ro_query_failed', ['what' => $what, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            throw new CentralUnavailable($what.' 查询失败');
        }
    }

    /**
     * 中心库（users-service / company-service）的时间按它们自己的 APP_TIMEZONE 写（线上是 UTC），本服务是 Asia/Shanghai。
     * 统一换成本服务时区的 'Y-m-d H:i:s'，否则判定第 1 条（注册晚于扫码）会差 8 小时、把真新用户判成 user_not_new（RP 复核 R-01）。
     */
    public static function localTime(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $src = trim((string) config('referral.central_tz', 'UTC')) ?: 'UTC';

        return \Illuminate\Support\Carbon::parse((string) $v, $src)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
    }

    private static function userRow(object $r): array
    {
        return ['id' => (int) $r->id, 'mobile' => $r->mobile !== null ? (string) $r->mobile : null, 'name' => $r->name !== null ? (string) $r->name : null,
            'created_at' => self::localTime($r->created_at), 'status' => isset($r->status) ? (int) $r->status : null];
    }

    private static function companyRow(object $r): array
    {
        return ['id' => (int) $r->id, 'name' => (string) $r->name, 'creator_user_id' => $r->creator_user_id !== null ? (int) $r->creator_user_id : null,
            'created_at' => self::localTime($r->created_at), 'status' => $r->status !== null ? (string) $r->status : null];
    }

    public function user(int $userId): ?array
    {
        return $this->run('user', function ($db) use ($userId) {
            $r = $db->table($this->u('users'))->where('id', $userId)->first(['id', 'mobile', 'name', 'status', 'created_at']);

            return $r === null ? null : self::userRow($r);
        });
    }

    public function users(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($ids === []) {
            return [];
        }

        return $this->run('users', fn ($db) => $db->table($this->u('users'))->whereIn('id', $ids)->get(['id', 'mobile', 'name', 'status', 'created_at'])
            ->mapWithKeys(fn ($r) => [(int) $r->id => self::userRow($r)])->all());
    }

    public function company(int $companyId): ?array
    {
        return $this->companies([$companyId])[$companyId] ?? null;
    }

    public function companies(array $companyIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $companyIds))));
        if ($ids === []) {
            return [];
        }

        return $this->run('companies', fn ($db) => $db->table('companies')->whereIn('id', $ids)->get(['id', 'name', 'creator_user_id', 'status', 'created_at'])
            ->mapWithKeys(fn ($r) => [(int) $r->id => self::companyRow($r)])->all());
    }

    public function companiesCreatedBy(int $userId): array
    {
        return $this->run('companies_by_creator', fn ($db) => $db->table('companies')->where('creator_user_id', $userId)->orderBy('id')->limit(50)
            ->get(['id', 'created_at'])->map(fn ($r) => ['id' => (int) $r->id, 'created_at' => self::localTime($r->created_at)])->all());
    }

    public function memberCompanyIds(int $userId): array
    {
        return $this->run('user_companies', fn ($db) => $db->table($this->u('user_companies'))->where('user_id', $userId)->pluck('company_id')
            ->map(fn ($v) => (int) $v)->unique()->values()->all());
    }

    public function companyMemberUserIds(int $companyId): array
    {
        return $this->run('company_members', fn ($db) => $db->table($this->u('user_companies'))->where('company_id', $companyId)->limit(5000)->pluck('user_id')
            ->map(fn ($v) => (int) $v)->unique()->values()->all());
    }
}
