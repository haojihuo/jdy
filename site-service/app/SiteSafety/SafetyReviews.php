<?php

namespace App\SiteSafety;

use App\Site\Models\Site;
use App\Site\Models\SiteVersion;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use App\SiteAdmin\Support\AdminJson;
use App\SiteAdmin\Support\SiteBridge;
use Illuminate\Support\Facades\DB;

/**
 * 内容安全审核单（site_safety_reviews）：
 *   - hold()：发布前检查命中 → 新建 pending（同站点旧的 pending 作废为 cancelled），站点 review_status = pending；
 *   - clear()：重新发布且没有命中 → 旧的 pending 作废，站点 review_status 回 none；
 *   - approve()：平台通过 → S1 Publisher::activate(该站最新 pending_review 版本)，review_status = none；
 *   - reject()：平台驳回（原因必填，客户可见）→ S1 Publisher::rejectReview，review_status = rejected + review_reason。
 * 审核是 L2（原因 / 备注 + 审计），不要求双人：命中只是「需要人看一眼」，驳回不改客户数据。
 */
final class SafetyReviews
{
    public function __construct(private readonly SiteBridge $bridge) {}

    public static function hash(array $config): string
    {
        return hash('sha256', (string) json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** 同一份内容已经被平台放行过（客户重发同一份）→ 不再拦 */
    public function alreadyApproved(int $siteId, string $hash): bool
    {
        return DB::table('site_safety_reviews')->where('site_id', $siteId)->where('config_hash', $hash)->where('status', 'approved')->exists();
    }

    /** @param  array{verdict: string, hits: list<array<string, string>>}  $scan */
    public function hold(Site $site, string $hash, array $scan, SiteActor $actor): int
    {
        $id = DB::transaction(function () use ($site, $hash, $scan, $actor): int {
            DB::table('site_safety_reviews')->where('site_id', $site->id)->where('status', 'pending')
                ->update(['status' => 'cancelled', 'note' => '客户重新提交了发布', 'updated_at' => now()]);

            return (int) DB::table('site_safety_reviews')->insertGetId([
                'site_id' => $site->id,
                'company_id' => $site->company_id,
                'config_hash' => $hash,
                'status' => 'pending',
                'verdict' => $scan['verdict'] === 'block' ? 'block' : 'review',
                'hits' => json_encode($scan['hits'], JSON_UNESCAPED_UNICODE),
                'hit_count' => count($scan['hits']),
                'submitted_by' => $actor->userId,
                'actor_type' => $actor->type,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
        DB::table('sites')->where('id', $site->id)->update(['review_status' => 'pending', 'review_reason' => null]);
        SiteAudit::record($actor, 'safety.hold', $site, ['review_id' => $id, 'hit_count' => count($scan['hits']), 'verdict' => $scan['verdict']]);

        return $id;
    }

    public function clear(Site $site): void
    {
        DB::table('site_safety_reviews')->where('site_id', $site->id)->where('status', 'pending')
            ->update(['status' => 'cancelled', 'note' => '重新发布时检查已通过', 'updated_at' => now()]);
        if (in_array($site->review_status, ['pending', 'rejected'], true)) {
            DB::table('sites')->where('id', $site->id)->update(['review_status' => 'none', 'review_reason' => null]);
        }
    }

    /** @return array{items: list<array<string, mixed>>, pending_count: int} */
    public function list(string $status, int $limit): array
    {
        $q = DB::table('site_safety_reviews');
        if ($status === 'pending') {
            $q->where('status', 'pending');
        } elseif ($status === 'history') {
            $q->where('status', '!=', 'pending');
        }

        return [
            'items' => $q->orderByDesc('id')->limit(min(200, max(1, $limit)))->get()->map(fn ($r) => $this->present($r))->all(),
            'pending_count' => (int) DB::table('site_safety_reviews')->where('status', 'pending')->count(),
        ];
    }

    public function get(int $id): array
    {
        $r = DB::table('site_safety_reviews')->where('id', $id)->first();
        if ($r === null) {
            throw new SiteException(404, 'REVIEW_NOT_FOUND', '没有这张审核单');
        }

        return $this->present($r);
    }

    public function latestForSite(int $siteId): ?array
    {
        $r = DB::table('site_safety_reviews')->where('site_id', $siteId)->where('status', '!=', 'cancelled')->orderByDesc('id')->first();

        return $r === null ? null : $this->present($r);
    }

    /** @return array<string, mixed> */
    public function approve(int $id, SiteActor $actor, ?string $name, string $note): array
    {
        $note = AdminJson::text($note);
        [$site, $msg] = DB::transaction(function () use ($id, $actor, $name, $note): array {
            $r = $this->lockPending($id);
            if ($r->verdict === 'block' && mb_strlen($note) < 2) {
                throw new SiteException(422, 'NOTE_REQUIRED', '有「禁止」级命中，放行必须写明理由');
            }
            $site = Site::query()->find($r->site_id);
            if ($site === null) {
                throw new SiteException(404, 'SITE_NOT_FOUND', '站点已不存在');
            }
            $version = $this->pendingVersion($site, $r->version_id !== null ? (int) $r->version_id : null);
            if ($version === null) {
                throw new SiteException(409, 'REVIEW_VERSION_MISSING', '找不到待审核的版本（客户可能已撤回或重新发布），请刷新');
            }
            $msg = $this->bridge->activate($version, $actor);
            DB::table('site_safety_reviews')->where('id', $id)->update([
                'status' => 'approved', 'version_id' => $version->id, 'reviewed_by' => $actor->userId, 'reviewed_by_name' => $name,
                'reviewed_at' => now(), 'note' => $note !== '' ? $note : null, 'publish_result' => mb_substr($msg, 0, 200), 'updated_at' => now(),
            ]);
            DB::table('sites')->where('id', $site->id)->update(['review_status' => 'none', 'review_reason' => null]);

            return [$site, $msg];
        });
        SiteAudit::record($actor, 'safety.approve', $site, ['review_id' => $id, 'note' => $note, 'result' => $msg], 'success', 2);
        SafetyNotifier::reviewed($site, $id, true); // jdy2-g7: notify

        return $this->get($id);
    }

    /** @return array<string, mixed> */
    public function reject(int $id, SiteActor $actor, ?string $name, string $reason): array
    {
        $reason = AdminJson::text($reason);
        if (mb_strlen($reason) < 2) {
            throw new SiteException(422, 'REASON_REQUIRED', '驳回必须写原因（客户能看到）');
        }
        $site = DB::transaction(function () use ($id, $actor, $name, $reason) {
            $r = $this->lockPending($id);
            $site = Site::query()->find($r->site_id);
            if ($site === null) {
                throw new SiteException(404, 'SITE_NOT_FOUND', '站点已不存在');
            }
            $version = $this->pendingVersion($site, $r->version_id !== null ? (int) $r->version_id : null);
            if ($version !== null) {
                $this->bridge->rejectReview($version, $actor, $reason);
            }
            DB::table('site_safety_reviews')->where('id', $id)->update([
                'status' => 'rejected', 'version_id' => $version?->id, 'reviewed_by' => $actor->userId, 'reviewed_by_name' => $name,
                'reviewed_at' => now(), 'reason' => $reason, 'updated_at' => now(),
            ]);
            DB::table('sites')->where('id', $site->id)->update(['review_status' => 'rejected', 'review_reason' => mb_substr($reason, 0, 1000)]);

            return $site;
        });
        SiteAudit::record($actor, 'safety.reject', $site, ['review_id' => $id, 'reason' => $reason], 'success', 2);
        SafetyNotifier::reviewed($site, $id, false, $reason); // jdy2-g7: notify

        return $this->get($id);
    }

    /** 企业端：本站最近一次审核（含驳回原因、命中明细，便于客户自己改） */
    public function tenantStatus(Site $site): array
    {
        $r = DB::table('site_safety_reviews')->where('site_id', $site->id)->where('status', '!=', 'cancelled')->orderByDesc('id')->first();
        if ($r === null) {
            return ['status' => 'none', 'reason' => null, 'hit_count' => 0, 'hits' => [], 'reviewed_at' => null, 'submitted_at' => null];
        }
        $p = $this->present($r);

        return [
            'status' => $p['status'],
            'reason' => $p['reason'],
            'hit_count' => $p['hit_count'],
            'hits' => $p['hits'],
            'reviewed_at' => $p['reviewed_at'],
            'submitted_at' => $p['submitted_at'],
        ];
    }

    private function lockPending(int $id): object
    {
        $r = DB::table('site_safety_reviews')->where('id', $id)->lockForUpdate()->first();
        if ($r === null) {
            throw new SiteException(404, 'REVIEW_NOT_FOUND', '没有这张审核单');
        }
        if ($r->status !== 'pending') {
            throw new SiteException(409, 'REVIEW_NOT_PENDING', '这张审核单已经处理过了');
        }

        return $r;
    }

    private function pendingVersion(Site $site, ?int $versionId): ?SiteVersion
    {
        $q = SiteVersion::query()->where('site_id', $site->id);
        if ($versionId !== null) {
            return (clone $q)->whereKey($versionId)->where('status', 'pending_review')->first();
        }

        return $q->where('status', 'pending_review')->orderByDesc('version')->first();
    }

    /** @return array<string, mixed> */
    private function present(object $r): array
    {
        $site = Site::query()->find($r->site_id);
        $hits = json_decode((string) $r->hits, true);
        $name = $site !== null ? (($site->settings['info']['company'] ?? null) ?: ($site->settings['brand']['name'] ?? null)) : null;

        return [
            'id' => (int) $r->id,
            'site_id' => (int) $r->site_id,
            'company_id' => (int) $r->company_id,
            'company_name' => is_string($name) ? mb_substr($name, 0, 60) : null,
            'version_id' => $r->version_id !== null ? (int) $r->version_id : null,
            'status' => (string) $r->status,
            'verdict' => (string) $r->verdict,
            'hits' => is_array($hits) ? $hits : [],
            'hit_count' => (int) $r->hit_count,
            'submitted_by' => (int) $r->submitted_by ?: null,
            'submitted_at' => AdminJson::iso($r->created_at),
            'reviewed_by' => $r->reviewed_by !== null ? (int) $r->reviewed_by : null,
            'reviewed_by_name' => $r->reviewed_by_name,
            'reviewed_at' => AdminJson::iso($r->reviewed_at),
            'reason' => $r->reason,
            'note' => $r->note,
            'publish_result' => $r->publish_result,
        ];
    }
}
