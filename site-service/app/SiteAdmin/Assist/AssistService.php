<?php

namespace App\SiteAdmin\Assist;

use App\Site\Models\Site;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use App\SiteAdmin\Support\AdminJson;
use App\SiteAdmin\Support\GrantChecker;
use App\SiteAdmin\Support\SiteBridge;
use App\SiteDelegate\Services\Grants;
use App\SiteDelegate\Services\SourceLock;
use Illuminate\Support\Facades\DB;

/**
 * 代客调整（契约 28 S5；H10：按「操作者身份」设计）。FD7 起走 Q3 的官网授权链路（Q3.md §5.3）：
 *   - 前提：客户在「官网 → 代建授权」给平台的有效授权（grantee_type = platform_staff，GrantChecker 查本服务的 site_delegate_grants；
 *     开关关 / 表没迁 = 不能调，fail-closed）+ 本次操作 2FA（控制器里 OpsStepUp，读草稿也要）+ 原因；
 *   - 与服务商代建同一套约束：数据来源锁（SourceLock：不许新接 / 更换读哪张表单）、访问记录（site_delegate_access_logs，客户在授权管理里看得到）；
 *   - 动作：以 SiteActor::platform(...) 身份整份替换站点**草稿**（S1 SiteService 严格校验；不发布 —— 发布仍走客户 / 发布流程与内容安全）；
 *   - 乐观锁：页面打开时的 base_hash 与当前草稿不一致 → 409（客户同时在改）；
 *   - 留痕：site_admin_assists 一行 + SiteAudit（side=platform、level 3 → 客户「平台操作记录」可见）。
 * 服务商代建（partner）走 Q3 自己的代建通道（同一套编辑器），不经这里。
 */
final class AssistService
{
    public function __construct(private readonly SiteBridge $bridge, private readonly GrantChecker $grants) {}

    /** @return array<string, mixed> */
    public function info(Site $site, SiteActor $actor): array
    {
        $g = $this->grants->forCompany((int) $site->company_id, $actor->userId, $actor->companyId);

        return [
            'require_grant' => $g['source'] !== 'off',
            'grant_entry' => '/website/delegate',
            'require_2fa' => (bool) config('site_admin.require_2fa', true),
            'grant_source' => $g['source'],
            'active_grant' => $g['active'],
            'grants' => $g['grants'],
            'history' => DB::table('site_admin_assists')->where('site_id', $site->id)->orderByDesc('id')->limit(20)->get()
                ->map(fn ($r) => [
                    'id' => (int) $r->id,
                    'staff_name' => $r->staff_name,
                    'reason' => (string) $r->reason,
                    'summary' => $r->summary,
                    'created_at' => AdminJson::iso($r->created_at),
                ])->all(),
        ];
    }

    /** @return array{config: array<string, mixed>, base_hash: string, source: string} */
    public function config(Site $site): array
    {
        $cfg = $this->bridge->draftConfig($site);

        return ['config' => $cfg, 'base_hash' => self::hash($cfg), 'source' => 'draft'];
    }

    /** @return array{saved: bool, base_hash: string} */
    public function save(Site $site, array $config, string $reason, string $baseHash, SiteActor $actor, ?string $staffName): array
    {
        $reason = AdminJson::text($reason);
        if (mb_strlen($reason) < 4) {
            throw new SiteException(422, 'REASON_REQUIRED', '请写明调整原因（4–500 字）');
        }
        $g = $this->requireGrant($site, $actor);
        // 数据来源锁（与服务商代建同一把，Q3 SourceLock）：只能用客户自己在「内容」里选好的表单
        $bad = SourceLock::violations(['config' => $config], (int) $site->company_id);
        if ($bad !== []) {
            throw new SiteException(403, 'SITE_DELEGATE_SOURCE_FORBIDDEN', '数据来源（读哪张表单）只能由企业在官网后台「内容」里选择，代客调整不能新接或更换', ['sources' => array_slice($bad, 0, 5)]);
        }
        $before = $this->bridge->draftConfig($site);
        $beforeHash = self::hash($before);
        if ($baseHash === '' || ! hash_equals($beforeHash, $baseHash)) {
            throw new SiteException(409, 'SITE_REVISION_CONFLICT', '客户刚改过站点，请重新打开代客调整再改', ['revision' => (int) $site->revision]);
        }
        $this->bridge->saveConfig($site, $config, $actor);
        $after = $this->bridge->draftConfig($site->fresh() ?? $site);
        $afterHash = self::hash($after);
        $summary = self::summary($before, $after);
        DB::table('site_admin_assists')->insert([
            'site_id' => $site->id,
            'company_id' => $site->company_id,
            'user_id' => $actor->userId,
            'staff_id' => $actor->staffId,
            'staff_name' => $staffName,
            'grant_id' => $g['active']['id'] ?? null,
            'grant_no' => $g['active']['grant_no'] ?? null,
            'reason' => $reason,
            'summary' => mb_substr($summary, 0, 500),
            'before_hash' => $beforeHash,
            'after_hash' => $afterHash,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        SiteAudit::record($actor, 'admin.assist.save', $site, [
            'reason' => $reason, 'summary' => $summary, 'grant_no' => $g['active']['grant_no'] ?? null, 'before' => $beforeHash, 'after' => $afterHash,
        ], 'success', 3);

        return ['saved' => true, 'base_hash' => $afterHash];
    }

    /**
     * 代客调整的授权：返回 GrantChecker 结果；没有有效授权 → 403 / 查不到 → 503（fail-closed）。
     *
     * @return array{source: string, active: ?array, grants: list<array<string, mixed>>, grant: ?\App\SiteDelegate\Models\DelegateGrant}
     */
    public function requireGrant(Site $site, SiteActor $actor): array
    {
        $g = $this->grants->forCompany((int) $site->company_id, $actor->userId, $actor->companyId);
        if ($g['source'] === 'unavailable') {
            throw new SiteException(503, 'ASSIST_GRANT_UNAVAILABLE', '查不到客户授权（官网代建授权功能未开启），暂不能代客调整');
        }
        if ($g['source'] !== 'off' && $g['active'] === null) {
            throw new SiteException(403, 'ASSIST_GRANT_REQUIRED', '客户没有给平台有效的官网协助授权（官网 → 代建授权 → 授权平台协助），不能查看 / 调整草稿');
        }

        return $g;
    }

    /** 访问记录（客户在「授权管理」里看得到平台员工什么时候看过 / 改过） */
    public static function logAccess(?array $g, SiteActor $actor, string $method, string $path, int $status, ?string $result): void
    {
        $grant = $g['grant'] ?? null;
        if ($grant instanceof \App\SiteDelegate\Models\DelegateGrant) {
            Grants::logAccess($grant, $actor->userId, $method, $path, $status, $result, $actor->ip, $actor->requestId);
        }
    }

    public static function hash(array $config): string
    {
        return hash('sha256', (string) json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** 改了哪些段（给审计与列表看，不放正文） */
    public static function summary(array $before, array $after): string
    {
        $parts = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $k) {
            if ($k === 'pages') {
                continue;
            }
            if (json_encode($before[$k] ?? null) !== json_encode($after[$k] ?? null)) {
                $parts[] = (string) $k;
            }
        }
        $bp = [];
        foreach ((array) ($before['pages'] ?? []) as $p) {
            if (is_array($p) && isset($p['key'])) {
                $bp[(string) $p['key']] = json_encode($p);
            }
        }
        $ap = [];
        foreach ((array) ($after['pages'] ?? []) as $p) {
            if (is_array($p) && isset($p['key'])) {
                $ap[(string) $p['key']] = json_encode($p);
            }
        }
        foreach (array_unique(array_merge(array_keys($bp), array_keys($ap))) as $k) {
            if (! isset($bp[$k])) {
                $parts[] = "新增页 {$k}";
            } elseif (! isset($ap[$k])) {
                $parts[] = "删除页 {$k}";
            } elseif ($bp[$k] !== $ap[$k]) {
                $parts[] = "页 {$k}";
            }
        }

        return $parts === [] ? '无改动' : '改了：'.implode('、', $parts);
    }
}
