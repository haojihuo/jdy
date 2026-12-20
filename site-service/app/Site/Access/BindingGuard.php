<?php

namespace App\Site\Access;

use App\Site\Models\Site;
use App\Site\Models\SiteVersion;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteException;

/**
 * 把表单接到官网之前的核对（XK）。只看新接的、或者比原来公开得更多的来源；原来就在用的一律不动，
 * 所以改标题、排版、条数，或者已经上线的内容，谁来保存、发布都和以前一样。
 */
final class BindingGuard
{
    public function __construct(private readonly SourceAccess $access) {}

    /**
     * 保存时：新接的来源、新换的留言表单，操作的人要管得了那张表单；设成隐藏的字段不能新放上去。
     *
     * @return bool 有没有新接的（有才需要重新定站点负责人）
     */
    public function onSave(?Site $site, SiteActor $actor, int $companyId, array $before, array $after): bool
    {
        $used = array_merge(array_values(SourceAccess::sources($before)), $site !== null ? array_values(SourceAccess::sources(self::live($site))) : []);
        $errors = [];
        $new = false;
        foreach (SourceAccess::sources($after) as $path => $src) {
            if (SourceAccess::coveredBy($used, $src)) {
                continue;
            }
            $new = true;
            $error = $actor->isTenant() ? $this->problem($companyId, $actor->userId, $src, $used)
                : ['source_forbidden', '数据来源（读哪张表单、显示哪些字段、怎么筛选）只能由企业自己的管理员改'];
            if ($error !== null) {
                $errors[] = ['path' => $path.'.source', 'code' => $error[0], 'message' => $error[1]];
            }
        }
        $lead = $after['lead_form'] ?? null;
        $oldLead = $before['lead_form'] ?? null;
        if (is_array($lead) && (! is_array($oldLead) || self::target($lead) !== self::target($oldLead))) {
            $new = true;
            if (! $actor->isTenant()) {
                $errors[] = ['path' => 'lead_form', 'code' => 'source_forbidden', 'message' => '留言写进哪张表单、哪些字段，只能由企业自己的管理员改'];
            } elseif (! $this->access->canManage($companyId, $actor->userId, (int) $lead['system_id'], (int) $lead['column_id'])) {
                $errors[] = ['path' => 'lead_form', 'code' => 'source_forbidden', 'message' => '你没有这张表单的管理权限，不能让官网留言写进去。请让能搭建并发布这张表单的管理员来设置'];
            }
        }
        if ($errors !== []) {
            throw SiteException::invalid($errors, $errors[0]['message']);
        }

        return $new;
    }

    /**
     * 发布时：线上还没有的来源，站点负责人或发布的人要管得了那张表单。$remind：线上已有的也看一遍，公开着隐藏字段就提醒（不拦）。
     *
     * @return list<array{code: string, message: string, path: string, level: string}>
     */
    public function onPublish(Site $site, SiteActor $actor, array $config, bool $remind = false): array
    {
        $companyId = (int) $site->company_id;
        $live = array_values(SourceAccess::sources(self::live($site)));
        $out = [];
        foreach (SourceAccess::sources($config) as $path => $src) {
            if (SourceAccess::coveredBy($live, $src)) {
                $names = $remind ? $this->hiddenNames($companyId, (int) $site->owner_user_id, $src, []) : [];
                if ($names !== []) {
                    $out[] = ['code' => 'hidden_public', 'message' => '「'.implode('」「', $names).'」在表单里是隐藏字段，现在已经公开在官网上。不想公开的话，把这个显示项去掉再发布', 'path' => $path.'.source', 'level' => 'warn'];
                }

                continue;
            }
            $who = array_values(array_unique(array_filter([(int) $site->owner_user_id, $actor->isTenant() ? $actor->userId : 0])));
            $error = $this->problem($companyId, $who[0] ?? 0, $src, $live);
            if ($error !== null && isset($who[1])) {
                $error = $this->problem($companyId, $who[1], $src, $live);
            }
            if ($error !== null) {
                $out[] = ['code' => $error[0], 'message' => $error[1], 'path' => $path.'.source', 'level' => 'fail'];
            }
        }

        return $out;
    }

    /**
     * 站点负责人 = 线上读表单、写留言用的身份，一定要读得到用着的全部表单。
     * 现在的负责人都读得到就不换；读不到而操作的人读得到，换成操作的人；换了会让原来好好的内容断掉，就不换。
     *
     * @return array{owner: int, lost: bool} lost = 有表单两个人各读得到一部分，凑不齐
     */
    public function owner(Site $site, SiteActor $actor, array $config): array
    {
        $owner = (int) $site->owner_user_id;
        if (! $actor->isTenant() || $actor->userId <= 0 || $actor->userId === $owner) {
            return ['owner' => $owner, 'lost' => false];
        }
        $missing = false;   // 现在的负责人读不到的里面，操作的人读得到的
        $needed = false;    // 现在的负责人读得到、操作的人读不到的
        foreach (self::forms($config) as [$sys, $col]) {
            $o = $this->access->canResolve((int) $site->company_id, $owner, $sys, $col);
            $a = $this->access->canResolve((int) $site->company_id, $actor->userId, $sys, $col);
            $missing = $missing || ($a && ! $o);
            $needed = $needed || ($o && ! $a);
        }
        if ($owner > 0 && ! $missing) {
            return ['owner' => $owner, 'lost' => false];
        }

        return $needed ? ['owner' => $owner, 'lost' => true] : ['owner' => $actor->userId, 'lost' => false];
    }

    /** 线上正在用的配置；没上线是空的 */
    public static function live(Site $site): array
    {
        $v = $site->published_version_id !== null ? SiteVersion::query()->find($site->published_version_id) : null;

        return $v !== null ? $v->siteConfig() : [];
    }

    /** 线上这一版是不是只显示已提交的记录（改造前发布的不是） */
    public static function submittedOnly(Site $site): bool
    {
        $v = $site->published_version_id !== null ? SiteVersion::query()->find($site->published_version_id) : null;

        return $v !== null && ! empty($v->config[SiteVersion::SUBMITTED_ONLY]);
    }

    /**
     * @param  list<array<string, mixed>>  $used
     * @return array{0: string, 1: string}|null
     */
    private function problem(int $companyId, int $userId, array $src, array $used): ?array
    {
        $why = $this->access->publishProblem($companyId, $userId, (int) $src['system_id'], (int) $src['column_id']);
        if ($why !== null) {
            return ['source_forbidden', $why];
        }
        $names = $this->hiddenNames($companyId, $userId, $src, $used);

        return $names === [] ? null : ['source_hidden', '「'.implode('」「', $names).'」在表单里设成了隐藏，不能放到官网上公开。确实要公开，先到表单里把它改成显示并发布'];
    }

    /**
     * 显示项里用到的隐藏字段（$used 里同一张表单已经公开着的不算）
     *
     * @param  list<array<string, mixed>>  $used
     * @return list<string>
     */
    private function hiddenNames(int $companyId, int $userId, array $src, array $used): array
    {
        $map = array_values(array_filter((array) ($src['map'] ?? []), 'is_string'));
        foreach ($used as $u) {
            if (self::form($u) === self::form($src)) {
                $map = array_diff($map, array_values((array) ($u['map'] ?? [])));
            }
        }
        if ($map === []) {
            return [];
        }

        return array_values(array_unique(array_intersect_key($this->access->hidden($companyId, $userId, (int) $src['system_id'], (int) $src['column_id']), array_flip($map))));
    }

    /** @return list<array{0: int, 1: int}> */
    private static function forms(array $config): array
    {
        $out = [];
        $all = array_values(SourceAccess::sources($config));
        if (is_array($config['lead_form'] ?? null)) {
            $all[] = $config['lead_form'];
        }
        foreach ($all as $s) {
            $out[implode(':', self::form($s))] = self::form($s);
        }

        return array_values($out);
    }

    /** @return array{0: int, 1: int} */
    private static function form(array $s): array
    {
        return [(int) ($s['system_id'] ?? 0), (int) ($s['column_id'] ?? 0)];
    }

    /** 留言写到哪张表单的哪些字段（条数上限、来源文字不算） */
    private static function target(array $lead): array
    {
        $map = (array) ($lead['map'] ?? []);
        ksort($map);

        return [self::form($lead), $map];
    }
}
