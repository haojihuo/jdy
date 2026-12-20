<?php

namespace App\Console\Commands;

use App\Site\Access\BindingGuard;
use App\Site\Access\SourceAccess;
use App\Site\Content\ContentReader;
use App\Site\Models\Site;
use App\Site\SiteService;
use App\Site\Support\SiteException;
use Illuminate\Console\Command;

/**
 * 只读（XK）：哪些官网的数据来源受「接表单要有管理权限」影响。只查、不改，不打印表单里的内容。
 *   读不到   站点负责人没有那张表单的搭建权限：线上停在旧内容，等能搭建的管理员点一次发布
 *   隐藏字段 线上正公开着表单里设成隐藏的字段（继续显示，等企业自己去掉）
 *   草稿     线上正显示着没提交的草稿（下次发布后不再显示）
 *   待发布   草稿里有线上没有的来源，负责人管不了那张表单或用了隐藏字段，发布时会被拦
 */
class SiteSourceAudit extends Command
{
    protected $signature = 'site:source-audit {--site= : 只看这个站点}';

    protected $description = '只读：列出数据来源受权限规则影响的官网';

    public function handle(SiteService $sites, SourceAccess $access, ContentReader $reader): int
    {
        $n = ['站点' => 0, '来源' => 0, '有影响' => 0];
        $q = Site::query()->when($this->option('site') !== null, fn ($q) => $q->whereKey((int) $this->option('site')));
        foreach ($q->cursor() as $site) {
            $n['站点']++;
            $live = SourceAccess::sources(BindingGuard::live($site));
            $rows = array_map(static fn (array $s): array => [true, $s], array_values($live));
            foreach (SourceAccess::sources($sites->config($site)) as $s) {
                if (! SourceAccess::coveredBy(array_values($live), $s)) {
                    $rows[] = [false, $s];
                }
            }
            foreach ($rows as [$isLive, $s]) {
                $n['来源']++;
                $found = $this->look($site, $isLive, $s, $access, $reader);
                if ($found !== []) {
                    $n['有影响']++;
                    $this->line(sprintf('企业 %d 站点 %d（%s）%s 表单 %d/%d 负责人 %d：%s', $site->company_id, $site->id, $site->isLive() ? '在线' : '未上线',
                        $isLive ? '线上' : '草稿', $s['system_id'], $s['column_id'], $site->owner_user_id, implode('；', $found)));
                }
            }
        }
        $this->line(implode('，', array_map(static fn ($k, $v): string => "$k $v", array_keys($n), $n)));

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function look(Site $site, bool $isLive, array $s, SourceAccess $access, ContentReader $reader): array
    {
        [$cid, $uid, $sys, $col] = [(int) $site->company_id, (int) $site->owner_user_id, (int) $s['system_id'], (int) $s['column_id']];
        $out = [];
        try {
            if ($isLive ? ! $access->canResolve($cid, $uid, $sys, $col) : $access->publishProblem($cid, $uid, $sys, $col) !== null) {
                $out[] = $isLive ? '读不到（已停在旧内容）' : '待发布：负责人没有管理权限或看不到全部数据';
            }
            $hidden = array_unique(array_intersect_key($access->hidden($cid, $uid, $sys, $col), array_flip(array_filter((array) ($s['map'] ?? []), 'is_string'))));
            if ($hidden !== []) {
                $out[] = ($isLive ? '隐藏字段正在公开：' : '待发布：用了隐藏字段：').implode('、', $hidden);
            }
            if ($isLive && $access->canResolve($cid, $uid, $sys, $col)) {
                $drafts = $reader->read($site, $s + ['drafts' => true], [], 1, 1)['total'] - $reader->read($site, $s, [], 1, 1)['total'];
                if ($drafts > 0 && ! BindingGuard::submittedOnly($site)) {
                    $out[] = "草稿 {$drafts} 条正在显示";
                }
            }
        } catch (SiteException $e) {
            $out[] = '没查成：'.$e->getMessage();
        }

        return $out;
    }
}
