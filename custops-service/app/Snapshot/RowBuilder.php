<?php

namespace App\Snapshot;

use App\Support\Times;

/**
 * 把各源的 customer-stats 条目合成快照一行（C0 §4.4 的口径），不含评分（Scorer 做）。
 * 输入：$meta = company 名单接口的一项；$raw = [service => 该企业条目|null]（null = 本次及上次都没有）。
 * 所有取数都容忍键缺失 / 类型不对（按 null）。
 */
final class RowBuilder
{
    public const SOURCES_FOR_LIST = ['company', 'users', 'forms', 'oss', 'billing', 'partner', 'market', 'installer'];

    /**
     * @param array<string, mixed> $meta
     * @param array<string, array<string, mixed>|null> $raw
     * @param list<string> $gaps
     * @return array<string, mixed>
     */
    public function build(int $companyId, array $meta, array $raw, array $gaps): array
    {
        $co = $raw['company'] ?? null;
        $us = $raw['users'] ?? null;
        $fm = $raw['forms'] ?? null;
        $os = $raw['oss'] ?? null;
        $bl = $raw['billing'] ?? null;
        $pt = $raw['partner'] ?? null;
        $mk = $raw['market'] ?? null;
        $in = $raw['installer'] ?? null;

        $byType = is_array($co['columns_by_type'] ?? null) ? $co['columns_by_type'] : null;
        $formsTotal = $byType !== null ? $this->int($byType['form'] ?? 0) + $this->int($byType['flow_form'] ?? 0) : $this->intOrNull($fm['forms_total'] ?? null);

        $wallet = null;
        if ($bl !== null && (isset($bl['wallet_cash_cents']) || isset($bl['wallet_gift_cents']))) {
            $wallet = $this->int($bl['wallet_cash_cents'] ?? 0) + $this->int($bl['wallet_gift_cents'] ?? 0);
        }

        $storage = null;
        foreach ([[$os, 'storage_mb'], [$fm, 'mongo_mb'], [$co, 'tenant_db_mb']] as [$src, $k]) {
            $v = $this->numOrNull($src[$k] ?? null);
            if ($v !== null) {
                $storage = ($storage ?? 0.0) + $v;
            }
        }

        $last = null;
        foreach ([$pt['last_active_day'] ?? null, $us['last_entered_at'] ?? null, $fm['last_record_at'] ?? null] as $v) {
            $d = Times::parse(is_string($v) ? $v : null);
            if ($d !== null && ($last === null || $d->greaterThan($last))) {
                $last = $d;
            }
        }

        $isBridge = (bool) ($bl['is_bridge'] ?? false);
        $source = $isBridge ? 'bridge' : (string) ($pt['source'] ?? 'natural');
        if (! in_array($source, ['natural', 'partner', 'bridge', 'market', 'platform'], true)) {
            $source = 'natural';
        }

        $hidden = null;
        if (in_array($companyId, (array) config('custops.platform_company_ids', [1]), true) || (bool) ($bl['is_platform'] ?? false)) {
            $hidden = 'platform';
        } elseif (($meta['is_sandbox'] ?? false) === true || (bool) ($bl['is_sandbox'] ?? false) || strtoupper((string) ($bl['edition_code'] ?? '')) === 'SANDBOX') {
            // 名单上的沙箱标记来自企业服务的登记表：有的沙箱没在计费登记，被自动开了免费版，只看版本会当成真客户
            $hidden = 'sandbox';
        } elseif ($isBridge) {
            $hidden = 'bridge';
        }

        $subStatus = (string) ($bl['sub_status'] ?? 'none');
        if (! in_array($subStatus, ['trial', 'active', 'grace', 'expired', 'frozen', 'none'], true)) {
            $subStatus = 'none';
        }
        $status = strtolower((string) ($meta['status'] ?? 'active'));
        $cert = (string) ($meta['cert_status'] ?? 'none');

        return [
            'company_id' => $companyId,
            'name' => mb_substr((string) ($meta['name'] ?? ''), 0, 200),
            'code' => $this->strOrNull($meta['code'] ?? null, 64),
            'company_status' => in_array($status, ['active', 'suspended', 'cancelled'], true) ? $status : 'active',
            'registered_at' => Times::db(Times::parse($meta['registered_at'] ?? null)),
            'cert_status' => in_array($cert, ['none', 'pending', 'approved', 'rejected'], true) ? $cert : 'none',
            'industry' => $this->strOrNull($meta['industry'] ?? null, 64),
            'region' => $this->strOrNull($meta['region'] ?? null, 64),
            'edition_code' => $this->strOrNull($bl['edition_code'] ?? null, 32),
            'edition_name' => $this->strOrNull($bl['edition_name'] ?? null, 64),
            'cycle' => $this->strOrNull($bl['cycle'] ?? null, 16),
            'sub_status' => $subStatus,
            'is_trial' => (bool) ($bl['is_trial'] ?? false),
            'is_paid' => (bool) ($bl['is_paid'] ?? false),
            'expires_at' => Times::db(Times::parse($bl['expires_at'] ?? null)),
            'wallet_balance_cents' => $wallet,
            'overage_pending_cents' => $this->intOrNull($bl['overage_pending_cents'] ?? null),
            'members_total' => $this->intOrNull($us['members_active'] ?? null) ?? $this->intOrNull($co['members'] ?? null),
            'members_active_30d' => $this->intOrNull($pt['mau'] ?? null),
            'active_days_30d' => $this->intOrNull($pt['active_days_30d'] ?? null),
            'last_active_at' => Times::db($last),
            'systems' => $this->intOrNull($co['systems'] ?? null),
            'forms_total' => $formsTotal,
            'records_total' => $this->intOrNull($fm['records_total'] ?? null),
            'records_30d' => $this->intOrNull($fm['records_30d'] ?? null),
            'ai_points_month' => $this->intOrNull($bl['ai_points_month'] ?? null),
            'storage_mb' => $storage === null ? null : round($storage, 2),
            'licenses_active' => $this->intOrNull($mk['licenses_active'] ?? null),
            'complaints_open' => $this->intOrNull($pt['complaints_open'] ?? null),
            'source' => $source,
            'subject_id' => $this->intOrNull($pt['subject_id'] ?? null),
            'subject_name' => $this->strOrNull($pt['subject_name'] ?? null, 200),
            'follower_names' => array_values(array_filter(array_map(fn ($n) => is_string($n) ? mb_substr($n, 0, 32) : null, (array) ($meta['follower_names'] ?? [])))),
            'hidden_kind' => $hidden,
            'data_gaps' => array_values(array_unique($gaps)),
            // 评分要用、但快照里没单独列的值
            '_score_inputs' => [
                'active_days_prev_30d' => $this->intOrNull($pt['active_days_prev_30d'] ?? null),
                'complaints_open_high' => $this->int($pt['complaints_open_high'] ?? 0),
                'tasks_failed_90d' => $this->int($in['tasks_failed_90d'] ?? 0),
                'users_last_entered_at' => Times::parse($us['last_entered_at'] ?? null),
                'quota_max_ratio' => $this->numOrNull($bl['quota_max_ratio'] ?? null),
                'ai_points_limit' => $this->intOrNull($bl['ai_points_limit'] ?? null),
                'has_partner' => $pt !== null,
                'has_users' => $us !== null,
                'has_billing' => $bl !== null,
            ],
            'raw' => $raw,
        ];
    }

    /**
     * 快照行 → company 名单项的形状（名单拿不到时沿用上次；规则改动后按快照里的 raw 重算时也用它）。
     *
     * @param array<string, mixed> $r 快照行
     * @return array<string, mixed>
     */
    public static function metaFromRow(array $r): array
    {
        return [
            'id' => (int) $r['company_id'], 'name' => $r['name'] ?? '', 'code' => $r['code'] ?? null,
            'is_sandbox' => ($r['hidden_kind'] ?? null) === 'sandbox',
            'status' => $r['company_status'] ?? 'active', 'registered_at' => $r['registered_at'] ?? null,
            'cert_status' => $r['cert_status'] ?? 'none', 'industry' => $r['industry'] ?? null, 'region' => $r['region'] ?? null,
            'follower_names' => is_string($r['follower_names'] ?? null) ? (array) json_decode($r['follower_names'], true) : (array) ($r['follower_names'] ?? []),
        ];
    }

    private function int(mixed $v): int
    {
        return is_numeric($v) ? max(0, (int) $v) : 0;
    }

    private function intOrNull(mixed $v): ?int
    {
        return is_numeric($v) ? (int) $v : null;
    }

    private function numOrNull(mixed $v): ?float
    {
        return is_numeric($v) ? (float) $v : null;
    }

    private function strOrNull(mixed $v, int $max): ?string
    {
        if (! is_string($v) && ! is_numeric($v)) {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' ? null : mb_substr($s, 0, $max);
    }
}
