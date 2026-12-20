<?php

namespace App\Page\Assistant;

use App\Models\AssistRun;
use App\Models\Page;
use App\Models\PageVersion;
use App\Page\Build\BundleStore;
use App\Page\Build\VersionBuilder;
use App\Page\Platform\CompanyClient;
use App\Page\Query\AccessGate;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 自动模式（按需求书生成，契约 17 · A9）的一轮做完以后，把这一轮编译通过的版本发布出去。
 * 判断和手动发布（PagesController::publish）一样：发布人此刻仍是企业管理员且有这个系统的设计权限（XA · RA P2-4：一轮可能跑几分钟，
 * 交需求书那一刻的身份不算数，发布前再核一次）、版本编译通过、产物在、按发布人重新核一遍数据清单；任何一条不满足就不发，
 * 把原因记进任务状态（auto_publish_error），内部状态接口会回给 ai-service，界面上是「待生成」可重试。
 */
final class AutoPublisher
{
    public function __construct(
        private readonly VersionBuilder $builder,
        private readonly BundleStore $bundles,
        private readonly AccessGate $gate,
        private readonly CompanyClient $company,
    ) {}

    /** 成功回 null，否则回一句原因 */
    public function publish(AssistRun $run): ?string
    {
        $versionId = (int) ($run->state['built_version_id'] ?? 0);
        if ($versionId <= 0) {
            return '这一轮没有做出编译通过的版本。';
        }
        try {
            $page = Page::query()->find($run->page_id);
            $version = $page !== null ? PageVersion::query()->where('page_id', $page->id)->find($versionId) : null;
            if ($page === null || $version === null) {
                return '页面或版本已经不在了。';
            }
            // 发布人现在还是不是管理员、还有没有这个系统的设计权限（和手动发布走同一道门；问不到按没有）
            $userId = (int) $run->user_id;
            $isAdmin = in_array($this->company->permissionLevel($userId), ['super_admin', 'admin'], true);
            if ($userId <= 0 || ! $this->gate->canDesign($userId, $isAdmin, (int) $page->system_id, (int) $page->column_id)) {
                return '发布人已经不是企业管理员或没有这个系统的设计权限，没有自动发布；请有权限的管理员在页面工作台里发布。';
            }
            if ($version->build_status !== PageVersion::OK || ! $this->bundles->exists($version->bundle_key)) {
                return '这一版没有编译通过，不能发布。';
            }
            $errors = $this->builder->refresh($page, $version, (int) $run->user_id);
            if ($errors !== []) {
                return '数据清单核对没通过：'.mb_substr(implode('；', array_map(fn ($e): string => (string) ($e['message'] ?? ''), array_slice($errors, 0, 3))), 0, 300);
            }
            $page->status = Page::PUBLISHED;
            $page->published_version_id = $version->id;
            $page->published_at = now();
            $page->published_by = (int) $run->user_id;
            $page->updated_by = (int) $run->user_id;
            $page->save();

            return null;
        } catch (Throwable $e) {
            Log::warning('page.assistant.auto_publish_failed', ['run_id' => $run->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return '自动发布出错了，可以重试。';
        }
    }
}
