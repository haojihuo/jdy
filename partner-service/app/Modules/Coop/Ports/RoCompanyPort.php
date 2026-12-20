<?php

namespace App\Modules\Coop\Ports;

use Illuminate\Support\Facades\DB;

/**
 * 中心库只读适配（账号 jdy2_partner_ro，只有 SELECT，契约 §1）。
 * companies 在 company-service 主库（study/04：name、contact、address、status、creator_user_id、registered_at）；
 * 联系人手机取 users-service 库 users.mobile（只读账号若没有该库权限，就只用 companies.contact）。
 */
final class RoCompanyPort implements CompanyPort
{
    private function db()
    {
        return DB::connection('coop_ro');
    }

    private function t(string $table): string
    {
        return config('coop.ro.central_db').'.'.$table;
    }

    public function newCompaniesAfter(int $afterId, string $since, int $limit = 200): array
    {
        $rows = $this->db()->table($this->t('companies'))
            ->where('id', '>', $afterId)
            ->where(fn ($q) => $q->where('registered_at', '>=', $since)->orWhere(fn ($q2) => $q2->whereNull('registered_at')->where('created_at', '>=', $since)))
            ->orderBy('id')->limit($limit)
            ->get(['id', 'name', 'contact', 'address', 'status', 'creator_user_id', 'registered_at', 'created_at']);
        $users = [];
        $uids = $rows->pluck('creator_user_id')->filter()->unique()->values()->all();
        if ($uids && config('coop.ro.users_db')) {
            try {
                $users = $this->db()->table(config('coop.ro.users_db').'.users')->whereIn('id', $uids)->get(['id', 'name', 'mobile'])->keyBy('id')->all();
            } catch (\Throwable) {
                $users = []; // 没有 users 库的 SELECT 权限：降级只用 companies.contact
            }
        }

        return $rows->map(function ($r) use ($users) {
            $u = $users[$r->creator_user_id] ?? null;

            return [
                'id' => (int) $r->id, 'name' => (string) $r->name, 'contact' => $r->contact,
                'contact_name' => $u->name ?? null, 'contact_mobile' => $u->mobile ?? (preg_match('/1\d{10}/', (string) $r->contact, $m) ? $m[0] : null),
                'address' => $r->address, 'registered_at' => (string) ($r->registered_at ?? $r->created_at), 'status' => (string) $r->status,
            ];
        })->all();
    }

    public function companies(array $ids): array
    {
        if (! $ids) {
            return [];
        }

        return $this->db()->table($this->t('companies'))->whereIn('id', $ids)
            ->get(['id', 'name', 'address', 'status', 'registered_at', 'created_at'])
            ->mapWithKeys(fn ($r) => [(int) $r->id => ['id' => (int) $r->id, 'name' => (string) $r->name, 'address' => $r->address,
                'registered_at' => (string) ($r->registered_at ?? $r->created_at), 'status' => (string) $r->status]])->all();
    }

    public function searchIds(string $keyword, int $limit = 500): array
    {
        $kw = str_replace(['%', '_'], ['\\%', '\\_'], $keyword);

        return $this->db()->table($this->t('companies'))->where('status', 'active')->where('name', 'like', '%'.$kw.'%')
            ->orderByDesc('id')->limit($limit)->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    public function recentActiveIds(int $limit = 500): array
    {
        return $this->db()->table($this->t('companies'))->where('status', 'active')->orderByDesc('id')->limit($limit)
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
    }
}
