<?php

namespace App\Modules\Coop\Ports;

use App\Modules\Core\Services\PartnerDirectory;
use App\Modules\Core\Services\PartnerEntitlements;
use App\Modules\Core\Services\PartnerLifecycle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 默认实现：转调 A 的核心服务（契约 §4 类名固定） */
final class CorePartnerPort implements PartnerPort
{
    /** 同一请求内缓存，名录重算会反复问同一个主体 */
    private array $memo = [];

    private function dir(): PartnerDirectory
    {
        return app(PartnerDirectory::class);
    }

    public function subjectByCompany(int $companyId): ?array
    {
        return $this->memo['c'.$companyId] ??= ($this->dir()->subjectByCompany($companyId) ?? false) ?: null;
    }

    public function subject(int $subjectId): ?array
    {
        if (array_key_exists('s'.$subjectId, $this->memo)) {
            return $this->memo['s'.$subjectId];
        }
        $dir = $this->dir();
        $row = null;
        foreach (['subject', 'subjectById', 'find'] as $m) {
            if (method_exists($dir, $m)) {
                $row = $dir->{$m}($subjectId);
                break;
            }
        }
        // A 的接口没有「按 id 取主体」：退而只读 A 的主体表（交接单已请 A 补方法）
        if ($row === null && Schema::hasTable('pt_subjects')) {
            $r = DB::table('pt_subjects')->where('id', $subjectId)->first();
            if ($r) {
                $r = (array) $r;
                $row = ['id' => (int) $r['id'], 'subject_type' => (string) ($r['subject_type'] ?? 'COMPANY'), 'company_id' => isset($r['company_id']) ? (int) $r['company_id'] : null,
                    'user_id' => isset($r['user_id']) ? (int) $r['user_id'] : null, 'name' => (string) ($r['name'] ?? $r['display_name'] ?? ''), 'status_summary' => $r['status'] ?? null];
            }
        }

        return $this->memo['s'.$subjectId] = $row;
    }

    public function memberships(int $subjectId): array
    {
        return $this->memo['m'.$subjectId] ??= $this->dir()->memberships($subjectId);
    }

    public function can(int $membershipId, string $capability): bool
    {
        return $this->dir()->can($membershipId, $capability);
    }

    public function pickMembership(int $subjectId, string $capability): ?int
    {
        return $this->dir()->pickMembership($subjectId, $capability);
    }

    public function staffRoles(int $companyId, int $userId): array
    {
        return $this->dir()->staffRoles($companyId, $userId);
    }

    public function entitlement(int $subjectId, string $key): int|bool|string|null
    {
        return app(PartnerEntitlements::class)->value($subjectId, $key);
    }

    public function setFlag(int $membershipId, string $flag, bool $on, string $reason, ?int $operatorId = null): void
    {
        app(PartnerLifecycle::class)->setFlag($membershipId, $flag, $on, $reason, $operatorId);
    }

    public function allSubjectIds(): array
    {
        $dir = $this->dir();
        $ids = [];
        if (method_exists($dir, 'allSubjectIds')) {
            $ids = $dir->allSubjectIds();
        } elseif (Schema::hasTable('pt_subjects')) {
            $ids = DB::table('pt_subjects')->pluck('id')->all();
        }
        $ids = array_merge($ids, DB::table('pd_profiles')->pluck('subject_id')->all(), DB::table('pd_listings')->pluck('subject_id')->all());

        return array_values(array_unique(array_map('intval', $ids)));
    }
}
