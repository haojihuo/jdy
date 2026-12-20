<?php

namespace App\Modules\Eligibility\Metrics;

use App\Modules\Eligibility\Sources\ActivityStats;
use App\Modules\Eligibility\Sources\TenantStats;
use App\Modules\Flow\Ports\BillingClient;
use App\Modules\Flow\Ports\CorePort;
use App\Modules\Flow\Ports\ScorePort;

/**
 * 一次求值内对某企业的数据源访问（billing 汇总、主体、身份列表只取一次）。
 * 取不到时返回 null，指标据此给出「暂不可用」。
 */
class MetricEnv
{
    private array $memo = [];

    public function __construct(
        public readonly int $companyId,
        public readonly TenantStats $tenant,
        public readonly ActivityStats $activity,
        public readonly BillingClient $billing,
        public readonly CorePort $core,
        public readonly ScorePort $score,
    ) {}

    private function once(string $k, callable $fn): mixed
    {
        if (! array_key_exists($k, $this->memo)) {
            try {
                $this->memo[$k] = $fn();
            } catch (\Throwable) {
                $this->memo[$k] = null;
            }
        }

        return $this->memo[$k];
    }

    /** H10 汇总 {edition, edition_rank, paid_months, total_paid_cents, cash_cents, gift_cents, arrears_cents, first_paid_at} */
    public function billingSummary(): ?array
    {
        return $this->once('summary', fn () => $this->billing->summary($this->companyId));
    }

    public function entitlements(): ?array
    {
        return $this->once('ent', fn () => $this->billing->entitlements($this->companyId));
    }

    public function typedWallets(): ?array
    {
        return $this->once('tw', fn () => $this->billing->typedWallets($this->companyId));
    }

    public function meterUsed(string $meter): ?int
    {
        $e = $this->entitlements();
        if ($e === null || ! isset($e['meters'][$meter])) {
            return null;
        }
        $m = $e['meters'][$meter];

        return (int) ($m['used_total'] ?? $m['used'] ?? 0);
    }

    public function subject(): ?array
    {
        return $this->once('subject', fn () => $this->core->subjectByCompany($this->companyId));
    }

    /** @return list<array<string, mixed>> */
    public function memberships(): array
    {
        return $this->once('ms', function () {
            $s = $this->subject();

            return $s === null ? [] : $this->core->memberships((int) $s['id']);
        }) ?? [];
    }

    public function certProfile(): ?array
    {
        return $this->once('cert', fn () => $this->tenant->certProfile($this->companyId));
    }

    public function company(): ?array
    {
        return $this->once('company', fn () => $this->tenant->company($this->companyId));
    }
}
