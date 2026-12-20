<?php

namespace App\Site\Publish;

use App\Site\Access\BindingGuard;
use App\Site\Config\ConfigValidator;
use App\Site\Events\SitePublished;
use App\Site\Events\SiteStatusChanged;
use App\Site\Models\Site;
use App\Site\Models\SiteVersion;
use App\Site\SiteService;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 发布 / 回滚 / 撤回 / 审核上线（H6）：
 *   publish   校验（发布口径）→ 发布前检查（PublishGuard，S5）→ 生成静态文件到 v<n> → 切 current → _live/<slug> 指过来
 *   rollback  只换 current 软链（文件还在的历史版本）
 *   unpublish 删 _live/<slug>（企业自己撤回，公开访问立即失效）
 *   activate  审核通过的 pending_review 版本上线（S5 调）
 * 一个站点同一时刻只允许一个发布在跑（缓存锁）。
 */
class Publisher
{
    public function __construct(
        private readonly SiteService $sites,
        private readonly ConfigValidator $validator,
        private readonly StaticBuilder $builder,
        private readonly PublishFs $fs,
        private readonly BindingGuard $bindings,
    ) {}

    /** 发布前检查（不发布）：{ok, problems:[{code, message, path}]} */
    public function check(Site $site, SiteActor $actor): array
    {
        $config = $this->sites->config($site);
        $problems = [];
        foreach ($this->validator->errors($config, $this->sites->validateOptions($site, $actor, true)) as $e) {
            $problems[] = ['code' => $e['code'], 'message' => $e['message'], 'path' => $e['path'], 'level' => 'fail'];
        }
        // 死链只告警不拦发布（公开页上这类链接渲染成 #）
        foreach ($this->validator->deadLinks($config) as $e) {
            $problems[] = ['code' => $e['code'], 'message' => $e['message'].'（访客点击不会跳转，建议改掉）', 'path' => $e['path'], 'level' => 'warn'];
        }
        $problems = array_merge($problems, $this->sourceProblems($site, $actor, $config));
        if ($site->offline) {
            $problems[] = ['code' => 'offline', 'message' => '站点已被平台下线：'.($site->offline_reason ?? ''), 'path' => '', 'level' => 'fail'];
        }
        if ($site->review_status === 'pending') {
            $problems[] = ['code' => 'review_pending', 'message' => '上一次发布还在审核中', 'path' => '', 'level' => 'fail'];
        }
        $ok = array_filter($problems, static fn (array $p): bool => $p['level'] !== 'warn') === [];

        return ['ok' => $ok, 'problems' => $problems];
    }

    /** 数据来源的问题（发布前检查用）；现在核对不了的只提醒，真正发布时再拦 */
    private function sourceProblems(Site $site, SiteActor $actor, array $config): array
    {
        try {
            return array_merge($this->bindings->onPublish($site, $actor, $config, true), $this->builder->draftNotices($site, $config));
        } catch (SiteException $e) {
            return [['code' => 'source_unknown', 'message' => $e->getMessage(), 'path' => '', 'level' => 'warn']];
        }
    }

    public function publish(Site $site, SiteActor $actor, string $note = ''): SiteVersion
    {
        $lock = Cache::lock('site:publish:'.$site->id, 300);
        if (! $lock->get()) {
            throw new SiteException(409, 'SITE_PUBLISH_BUSY', '正在发布，请稍等');
        }
        try {
            $site->refresh();
            if ($site->offline) {
                throw new SiteException(409, 'SITE_OFFLINE', '站点已被平台下线，不能发布');
            }
            if ($site->review_status === 'pending') {
                throw new SiteException(409, 'SITE_REVIEW_PENDING', '上一次发布还在审核中');
            }
            $config = $this->validator->validate($this->sites->config($site), $this->sites->validateOptions($site, $actor, true));

            // 读表单的身份失效了（比如被换成了没权限的人），发布的人读得到就换过来
            $o = $this->bindings->owner($site, $actor, $config);
            if ($o['owner'] !== (int) $site->owner_user_id) {
                $site->update(['owner_user_id' => $o['owner']]);
            }
            // 线上还没有的数据来源：要有人管得了那张表单，隐藏字段不能放上去（XK）
            $bad = array_values(array_filter($this->bindings->onPublish($site, $actor, $config), static fn (array $p): bool => $p['level'] === 'fail'));
            if ($bad !== []) {
                throw SiteException::invalid($bad, $bad[0]['message']);
            }

            // 发布前检查（S5 内容安全）
            $decision = 'allow';
            $reasons = [];
            foreach (app()->tagged('site.publish_guards') as $guard) {
                if (! $guard instanceof PublishGuard) {
                    continue;
                }
                $r = $guard->check($site, $config, $actor);
                if ($r->decision === 'reject') {
                    SiteAudit::record($actor, 'publish', $site, ['reasons' => array_slice($r->reasons, 0, 10)], 'denied', 2);
                    throw new SiteException(422, 'SITE_PUBLISH_REJECTED', '发布被拒：'.implode('；', array_slice($r->reasons, 0, 5)), ['reasons' => $r->reasons]);
                }
                if ($r->decision === 'review') {
                    $decision = 'review';
                    $reasons = array_merge($reasons, $r->reasons);
                }
            }

            $versionNo = (int) SiteVersion::query()->where('site_id', $site->id)->max('version') + 1;
            $version = SiteVersion::query()->create([
                'site_id' => $site->id,
                'version' => $versionNo,
                'status' => 'building',
                'config' => $config + [SiteVersion::SUBMITTED_ONLY => true],
                'note' => mb_substr(trim($note), 0, 200) ?: null,
                'actor_type' => $actor->type,
                'created_by' => $actor->userId,
            ]);
            $tmp = $this->fs->buildDir($site->id, $versionNo);
            try {
                $r = $this->builder->buildAll($site, $config, $tmp);
                $this->fs->finishBuild($tmp, $site->id, $versionNo);
            } catch (Throwable $e) {
                $this->fs->remove($tmp);
                $version->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
                SiteAudit::record($actor, 'publish', $site, ['version' => $versionNo], 'fail', 2);
                if ($e instanceof SiteException) {
                    throw $e;
                }
                Log::error('site.publish.failed', ['site_id' => $site->id, 'version' => $versionNo, 'error' => $e->getMessage()]);
                throw new SiteException(500, 'SITE_PUBLISH_FAILED', '发布失败，请稍后再试');
            }
            $version->update(['file_count' => $r['files'], 'bytes' => $r['bytes']]);
            $this->saveHashes($site->id, $r['hashes']);

            if ($decision === 'review') {
                $version->update(['status' => 'pending_review', 'error' => mb_substr(implode('；', $reasons), 0, 500)]);
                $site->update(['review_status' => 'pending', 'review_reason' => mb_substr(implode('；', $reasons), 0, 1000)]);
                SiteAudit::record($actor, 'publish_review', $site, ['version' => $versionNo, 'reasons' => array_slice($reasons, 0, 10)], 'success', 2);

                return $version->refresh();
            }

            $this->goLive($site, $version, $actor, 'publish');

            return $version->refresh();
        } finally {
            $lock->release();
        }
    }

    public function rollback(Site $site, int $versionNo, SiteActor $actor): SiteVersion
    {
        $version = SiteVersion::query()->where('site_id', $site->id)->where('version', $versionNo)->first();
        if ($version === null || ! in_array($version->status, ['live', 'superseded'], true)) {
            throw new SiteException(404, 'SITE_VERSION_NOT_FOUND', '只能回滚到发布过的版本');
        }
        if ($site->offline) {
            throw new SiteException(409, 'SITE_OFFLINE', '站点已被平台下线');
        }
        if (! is_dir($this->fs->versionDir($site->id, $version->version))) {
            throw new SiteException(409, 'SITE_VERSION_GONE', '这个版本的文件已清理，请重新发布');
        }
        $this->goLive($site, $version, $actor, 'rollback');

        return $version->refresh();
    }

    /** S5 审核通过：pending_review → 上线 */
    public function activate(SiteVersion $version, SiteActor $actor): SiteVersion
    {
        $site = Site::query()->findOrFail($version->site_id);
        if ($version->status !== 'pending_review') {
            throw new SiteException(409, 'SITE_VERSION_STATE', '这个版本不在审核中');
        }
        $site->update(['review_status' => 'none', 'review_reason' => null]);
        $this->goLive($site->refresh(), $version, $actor, 'review_approve');

        return $version->refresh();
    }

    /** S5 审核驳回 */
    public function rejectReview(SiteVersion $version, SiteActor $actor, string $reason): SiteVersion
    {
        $site = Site::query()->findOrFail($version->site_id);
        if ($version->status !== 'pending_review') {
            throw new SiteException(409, 'SITE_VERSION_STATE', '这个版本不在审核中');
        }
        $version->update(['status' => 'rejected', 'error' => mb_substr($reason, 0, 500)]);
        $site->update(['review_status' => 'rejected', 'review_reason' => mb_substr($reason, 0, 1000)]);
        $this->fs->remove($this->fs->versionDir($site->id, $version->version));
        SiteAudit::record($actor, 'review_reject', $site, ['version' => $version->version], 'success', 2);

        return $version->refresh();
    }

    public function unpublish(Site $site, SiteActor $actor): Site
    {
        $this->fs->unlink($site->slug);
        $site->update(['status' => $site->published_version_id !== null ? 'unpublished' : 'draft']);
        SiteAudit::record($actor, 'unpublish', $site, [], 'success', 2);
        event(new SiteStatusChanged($site, 'unpublish'));

        return $site->refresh();
    }

    private function goLive(Site $site, SiteVersion $version, SiteActor $actor, string $how): void
    {
        $this->fs->setCurrent($site->id, $version->version);
        DB::transaction(function () use ($site, $version): void {
            SiteVersion::query()->where('site_id', $site->id)->where('status', 'live')->where('id', '<>', $version->id)->update(['status' => 'superseded']);
            $version->update(['status' => 'live', 'published_at' => now()]);
            $site->update([
                'status' => 'published',
                'published_version_id' => $version->id,
                'published_at' => now(),
                'review_status' => $site->review_status === 'rejected' ? 'none' : $site->review_status,
            ]);
        });
        $site->refresh();
        if ($site->isLive()) {
            $this->fs->link($site->slug, $site->id);
        }
        if ($how === 'rollback') {
            // 回滚后按这个版本的配置重算内容源基线，下一轮 5 分钟检测会补上新数据
            DB::table('site_source_state')->where('site_id', $site->id)->delete();
        }
        $this->prune($site);
        SiteAudit::record($actor, $how, $site, ['version' => $version->version], 'success', $how === 'publish' ? 1 : 2);
        event(new SitePublished($site, $version, $how));
    }

    /** 只留最近 keep_versions 个版本的文件（current 永远留） */
    private function prune(Site $site): void
    {
        $keep = (int) config('site.keep_versions', 20);
        $old = SiteVersion::query()->where('site_id', $site->id)->where('status', 'superseded')
            ->orderByDesc('version')->skip($keep)->take(100)->get();
        foreach ($old as $v) {
            $this->fs->remove($this->fs->versionDir($site->id, $v->version));
            $v->update(['status' => 'purged']);
        }
    }

    /** @param  array<string, array<string, string>>  $hashes */
    private function saveHashes(int $siteId, array $hashes): void
    {
        DB::table('site_source_state')->where('site_id', $siteId)->delete();
        foreach ($hashes as $pageKey => $secs) {
            foreach ($secs as $sid => $h) {
                DB::table('site_source_state')->insert([
                    'site_id' => $siteId, 'page_key' => $pageKey, 'section_id' => $sid, 'hash' => $h,
                    'checked_at' => now(), 'changed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }
}
