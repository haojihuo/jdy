<?php

namespace App\SiteSafety;

use App\Site\Models\Site;
use App\Site\Publish\GuardResult;
use App\Site\Publish\PublishGuard;
use App\Site\Support\SiteActor;

/**
 * 发布前内容安全检查（S1-接口 §7「发布前检查」扩展点；SiteSafetyServiceProvider 打 tag site.publish_guards）。
 *   没命中 / 同一份内容平台已放行过 → allow（顺手作废旧的待审单）；
 *   命中 → 记审核单（客户可见原因）→ review：S1 把版本置 pending_review、不切软链，等平台在「内容安全」里通过 / 驳回。
 * 平台通过后走 Publisher::activate，不再经过本检查（不会循环）。
 */
final class SafetyPublishGuard implements PublishGuard
{
    public function __construct(private readonly SafetyReviews $reviews) {}

    public function check(Site $site, array $config, SiteActor $actor): GuardResult
    {
        if (! (bool) config('site_admin.safety_enabled', true)
            || (app()->runningUnitTests() && ! (bool) config('site_admin.safety_in_tests', false))) {
            return GuardResult::allow();
        }
        $scan = app(SafetyScanner::class)->scanConfig($config);
        $hash = SafetyReviews::hash($config);
        if ($scan['hits'] === [] || $this->reviews->alreadyApproved((int) $site->id, $hash)) {
            $this->reviews->clear($site);

            return GuardResult::allow();
        }
        $id = $this->reviews->hold($site, $hash, $scan, $actor);
        $reasons = [];
        foreach (array_slice($scan['hits'], 0, 10) as $h) {
            $reasons[] = ($h['kind'] === 'link' ? '外链' : '敏感词').'「'.$h['value'].'」（'.$h['where'].'）';
        }
        $reasons[] = '内容安全审核单 #'.$id.'，共 '.count($scan['hits']).' 处，平台审核后上线';

        return GuardResult::review($reasons);
    }
}
