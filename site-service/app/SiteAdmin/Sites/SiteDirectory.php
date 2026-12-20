<?php

namespace App\SiteAdmin\Sites;

use App\Site\Models\Site;
use App\SiteAdmin\Support\AdminJson;
use App\SiteAdmin\Support\SiteBridge;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * 平台「站点管理」的只读查询（S1 的 sites / site_versions / site_visits / site_leads_log + S5 自己的表）。
 *
 * 显示状态（合成，优先级从上到下）：
 *   offline         平台下线（sites.offline）
 *   suspended       维护中（企业停用 / 欠费，sites.maintenance）
 *   pending_review  内容安全待审（sites.review_status = pending）
 *   rejected        内容安全驳回（review_status = rejected）
 *   online          已发布（status = published）
 *   draft           未发布 / 企业撤回（draft / unpublished）
 */
final class SiteDirectory
{
    public const FILTERS = ['online', 'pending_review', 'rejected', 'draft', 'offline', 'suspended'];

    private const LABELS = [
        'offline' => '已下线', 'suspended' => '维护中', 'pending_review' => '待审核', 'rejected' => '审核驳回',
        'online' => '上线', 'draft' => '编辑中', 'unpublished' => '已撤回',
    ];

    /** @return array<string, int|null> */
    public function overview(): array
    {
        $base = fn (): Builder => DB::table('sites');

        return [
            'total' => (int) $base()->count(),
            'online' => (int) $this->filter($base(), 'online')->count(),
            'pending_review' => (int) $this->filter($base(), 'pending_review')->count(),
            'offline' => (int) $this->filter($base(), 'offline')->count(),
            'draft' => (int) $this->filter($base(), 'draft')->count(),
            'pending_changes' => (int) DB::table('site_admin_changes')->where('status', 'pending')->count(),
            // 自有域名与证书是二期（H1），一期没有证书
            'cert_expiring' => null,
        ];
    }

    /** @return array{items: list<array<string, mixed>>, total: int, page: int, size: int} */
    public function list(?string $q, ?string $status, int $page, int $size): array
    {
        $page = max(1, $page);
        $size = min(100, max(1, $size));
        $query = DB::table('sites');
        if ($status !== null && $status !== '' && in_array($status, self::FILTERS, true)) {
            $this->filter($query, $status);
        }
        $q = trim((string) $q);
        if ($q !== '') {
            $q = mb_substr($q, 0, 64);
            $esc = fn (string $v): string => '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v).'%';
            $query->where(function (Builder $w) use ($q, $esc): void {
                if (ctype_digit($q)) {
                    // 纯数字：按企业号 / 站点号精确找（不去 JSON 里模糊匹配，unicode 转义里全是数字）
                    $w->where('company_id', (int) $q)->orWhere('id', (int) $q);

                    return;
                }
                $w->where('slug', 'like', $esc(strtolower($q)));
                if (mb_strlen($q) >= 2) {
                    // 企业名 / 品牌名在 settings JSON 里（中文按 json 转义后的形式存）
                    $w->orWhere('settings', 'like', $esc($q))->orWhere('settings', 'like', $esc(substr((string) json_encode($q), 1, -1)));
                }
            });
        }
        $total = (int) (clone $query)->count();
        $rows = $query->orderByDesc('updated_at')->orderByDesc('id')->forPage($page, $size)->get();
        $ids = $rows->pluck('id')->map(fn ($v) => (int) $v)->all();
        $pendingChange = $ids === [] ? [] : DB::table('site_admin_changes')->whereIn('site_id', $ids)->where('status', 'pending')->pluck('site_id')->map(fn ($v) => (int) $v)->all();

        $items = [];
        foreach ($rows as $r) {
            $items[] = $this->present(Site::query()->newModelInstance()->newFromBuilder($r), in_array((int) $r->id, $pendingChange, true));
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'size' => $size];
    }

    /** @return array<string, mixed> */
    public function present(Site $site, ?bool $pendingChange = null): array
    {
        $settings = is_array($site->settings) ? $site->settings : [];
        $state = self::state($site);
        $theme = null;
        if (class_exists(\App\Site\Catalog\ThemeRegistry::class)) {
            $t = app(\App\Site\Catalog\ThemeRegistry::class)->get((string) $site->theme);
            $theme = is_array($t) ? (string) ($t['name'] ?? '') : null;
        }
        $companyName = $settings['info']['company'] ?? $settings['brand']['name'] ?? null;
        if ($pendingChange === null) {
            $pendingChange = DB::table('site_admin_changes')->where('site_id', $site->id)->where('status', 'pending')->exists();
        }

        return [
            'id' => (int) $site->id,
            'company_id' => (int) $site->company_id,
            'company_name' => is_string($companyName) && $companyName !== '' ? mb_substr($companyName, 0, 60) : null,
            'slug' => (string) $site->slug,
            'url' => SiteBridge::publicUrl($site),
            'theme' => (string) $site->theme,
            'theme_name' => $theme,
            'status' => $state,
            'status_label' => $state === 'draft' && $site->status === 'unpublished' ? self::LABELS['unpublished'] : (self::LABELS[$state] ?? $state),
            'offline_reason' => $site->offline ? $site->getAttribute('offline_reason') : ($site->maintenance ? $site->getAttribute('maintenance_reason') : null),
            'built_by' => (string) ($site->getAttribute('built_by') ?? 'self'),
            'theme_source' => (string) ($site->getAttribute('theme_source') ?? 'platform'),
            'published_at' => AdminJson::iso($site->getAttribute('published_at')),
            'updated_at' => AdminJson::iso($site->getAttribute('updated_at')),
            'flags' => [
                'safety_pending' => $site->review_status === 'pending',
                'safety_rejected' => $site->review_status === 'rejected',
                'pending_change' => $pendingChange,
                'admin_offline' => (bool) $site->offline,
            ],
        ];
    }

    public static function state(Site $site): string
    {
        if ($site->offline) {
            return 'offline';
        }
        if ($site->maintenance) {
            return 'suspended';
        }
        if ($site->review_status === 'pending') {
            return 'pending_review';
        }
        if ($site->review_status === 'rejected') {
            return 'rejected';
        }

        return $site->status === 'published' ? 'online' : 'draft';
    }

    /** @return array<string, mixed> */
    public function detail(Site $site): array
    {
        $versions = DB::table('site_versions')->where('site_id', $site->id)->orderByDesc('version')->limit(20)
            ->get(['id', 'version', 'status', 'published_at', 'created_by', 'created_at'])
            ->map(fn ($v) => [
                'id' => (int) $v->id,
                'version' => (int) $v->version,
                'status' => (string) $v->status,
                'published_at' => AdminJson::iso($v->published_at ?? $v->created_at),
                'published_by' => (int) $v->created_by ?: null,
            ])->all();
        $since = now()->subDays(6)->toDateString();
        $visits = DB::table('site_visits')->where('site_id', $site->id)->where('day', '>=', $since)
            ->selectRaw('day, SUM(pv) as pv')->groupBy('day')->orderBy('day')->get()
            ->map(fn ($r) => ['date' => (string) $r->day, 'pv' => (int) $r->pv])->all();
        $leads = (int) DB::table('site_leads_log')->where('site_id', $site->id)->where('status', 'ok')
            ->where('created_at', '>=', now()->subDays(7))->count();

        return [
            'site' => $this->present($site),
            'versions' => $versions,
            'visits_7d' => $visits,
            'leads_7d' => $leads,
            'content' => app(\App\SiteContent\ContentBindings::class)->state((int) $site->company_id),
            'safety' => app(\App\SiteSafety\SafetyReviews::class)->latestForSite((int) $site->id),
            'pending_change' => app(\App\SiteAdmin\Status\StatusChanges::class)->pendingForSite((int) $site->id),
        ];
    }

    private function filter(Builder $q, string $status): Builder
    {
        return match ($status) {
            'offline' => $q->where('offline', true),
            'suspended' => $q->where('offline', false)->where('maintenance', true),
            'pending_review' => $q->where('offline', false)->where('maintenance', false)->where('review_status', 'pending'),
            'rejected' => $q->where('offline', false)->where('maintenance', false)->where('review_status', 'rejected'),
            'online' => $q->where('offline', false)->where('maintenance', false)->whereNotIn('review_status', ['pending', 'rejected'])->where('status', 'published'),
            'draft' => $q->where('offline', false)->where('maintenance', false)->whereNotIn('review_status', ['pending', 'rejected'])->where('status', '!=', 'published'),
            default => $q,
        };
    }
}
