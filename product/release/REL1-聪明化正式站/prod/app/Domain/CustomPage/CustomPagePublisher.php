<?php

namespace App\Domain\CustomPage;

use App\Domain\CapabilityFit\CapabilityFitRecord;
use App\Publish\ImportFailure;
use App\Publish\TenantWriter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 发布时把自定义页面建到系统里（契约 17 · A9）：
 *   建「自定义页面」栏目（挂到需求点指定的分组下）→ 发布栏目（全员可看）→ 把需求书交给 page-service 的页面 AI（异步）。
 *
 * 生成失败不阻断系统发布：这里任何一步出错只把那一行标成 failed（界面上是「待生成」，可重试），不抛、不记进导入的错误清单。
 * 企业不在页面 AI 名单里：栏目不建，只留需求书，状态 not_enabled（界面提示联系平台开通）。
 */
class CustomPagePublisher
{
    public function __construct(private readonly PageServiceClient $pages) {}

    /**
     * 导入器在看板、聚合页之后调。
     *
     * @param  array<string, int>  $columnIds  蓝图栏目 key → 平台 column_id
     * @return array{total: int, started: int, failed: int, not_enabled: int}
     */
    public function publishForImport(TenantWriter $writer, int $appId, int $sessionId, int $companyId, array $columnIds): array
    {
        $summary = ['total' => 0, 'started' => 0, 'failed' => 0, 'not_enabled' => 0];
        $rows = self::publishable($sessionId, $companyId);
        if ($rows === []) {
            return $summary;
        }
        $userId = $writer->operatorId();
        $capability = $this->pages->capability($companyId, $userId);

        foreach ($rows as $page) {
            $summary['total']++;
            if (! $capability['enabled']) {
                $page->update([
                    'status' => CustomPage::NOT_ENABLED,
                    'system_app_id' => $appId,
                    'error' => (string) ($capability['reason'] ?? '这家企业还没有开通页面 AI，需求书已保存，请联系平台开通后再生成。'),
                ]);
                $summary['not_enabled']++;

                continue;
            }
            $parentId = $page->parent_key !== null ? (int) ($columnIds[$page->parent_key] ?? 0) : 0;
            $this->publishOne($writer, $appId, $page, $parentId > 0 ? $parentId : null) ? $summary['started']++ : $summary['failed']++;
        }

        return $summary;
    }

    /**
     * 建栏目（已经建过就跳过）+ 交需求书。成功回 true；失败把这一行标成 failed 回 false。
     */
    public function publishOne(TenantWriter $writer, int $appId, CustomPage $page, ?int $parentId): bool
    {
        $userId = $writer->operatorId();
        try {
            $columnId = (int) $page->column_id;
            if ($columnId <= 0 || (int) $page->system_app_id !== $appId) {
                $columnId = $writer->createColumn($appId, 'custom_page', mb_substr($page->name, 0, 100), $parentId, $page->columnKey());
                $page->update(['column_id' => $columnId, 'system_app_id' => $appId]);
                $writer->publishCustomPageColumn($appId, $columnId, $page->columnKey());
            }
            $text = (string) ($page->spec_text ?? '');
            if (trim($text) === '') {
                $text = SpecWriter::fallback($page, SpecWriter::fitItem((int) $page->session_id, $page->point_key));
            }
            $started = $this->pages->start((int) $page->company_id, $userId, [
                'system_id' => $appId,
                'column_id' => $columnId,
                'name' => $page->name,
                'spec_text' => $text,
                'spec' => $page->spec ?? (object) [],
                'auto_publish' => true,
                'ref' => 'ai-session:'.$page->session_id.':'.$page->point_key,
            ]);
            $page->update([
                'status' => CustomPage::GENERATING,
                'page_id' => $started['page_id'] ?: null,
                'run_id' => $started['run_id'] ?: null,
                'attempts' => $page->attempts + 1,
                'error' => null,
            ]);

            return true;
        } catch (ImportFailure $e) {
            $page->update(['status' => CustomPage::FAILED, 'attempts' => $page->attempts + 1, 'error' => '建栏目没成功：'.mb_substr($e->getMessage(), 0, 400)]);
        } catch (Throwable $e) {
            Log::warning('ai.custom_page.publish_failed', ['page' => $page->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            $page->update(['status' => CustomPage::FAILED, 'attempts' => $page->attempts + 1, 'error' => mb_substr($e->getMessage(), 0, 450)]);
        }

        return false;
    }

    /**
     * 系统回滚（删应用）之后：栏目随应用一起没了，把指向这个应用的行退回「需求书已写好、待发布」，
     * 再发布时按新应用重新建栏目、重新生成（AIK 集成补：原来这些行停在 generating / ready，publishable() 不再挑它们，
     * 重新发布后自定义页面就永远建不出来）。page-service 那边的旧页面记录不动（它挂在已删除的栏目上，不会再被打开）。
     *
     * @return int 退回了几行
     */
    public static function resetAfterRollback(int $companyId, int $appId): int
    {
        if ($companyId <= 0 || $appId <= 0) {
            return 0;
        }
        $n = 0;
        foreach (CustomPage::query()->where('company_id', $companyId)->where('system_app_id', $appId)->get() as $page) {
            $page->update([
                'status' => trim((string) $page->spec_text) !== '' ? CustomPage::SPEC_READY : CustomPage::SPEC_PENDING,
                'system_app_id' => null,
                'column_id' => null,
                'page_id' => null,
                'run_id' => null,
                'error' => '系统已回滚，重新发布时会重新建栏目并生成页面。',
            ]);
            $n++;
        }

        return $n;
    }

    /**
     * 差异同步（已发布系统再改）之后：把这次新判成自定义页面、还没建进系统的补建进去（AIK 集成补）。
     * 已经建过 / 在做 / 做好的不碰；同步本身的栏目增删只认蓝图 columns，自定义页面栏目不在蓝图里，不会被同步误删。
     * 任何异常只记日志，不影响同步结果。
     *
     * @param  array<string, int>  $columnIds  蓝图栏目 key → 平台 column_id（同步后的地址簿）
     * @return array{total: int, started: int, failed: int, not_enabled: int}|null
     */
    public function publishAfterSync(TenantWriter $writer, int $appId, int $sessionId, array $columnIds): ?array
    {
        if ($appId <= 0 || $sessionId <= 0) {
            return null;
        }
        try {
            return $this->publishForImport($writer, $appId, $sessionId, $writer->companyId(), $columnIds);
        } catch (Throwable $e) {
            Log::warning('ai.custom_page.sync_publish_failed', ['session_id' => $sessionId, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return null;
        }
    }

    /**
     * 这个会话里发布时要处理的页面：匹配表里仍判为 custom_page、还没交给页面 AI 的（含上次失败的）。
     *
     * @return list<CustomPage>
     */
    public static function publishable(int $sessionId, int $companyId): array
    {
        $record = CapabilityFitRecord::query()->where('session_id', $sessionId)->where('company_id', $companyId)->first();
        $wanted = [];
        foreach ((array) ($record?->items ?? []) as $item) {
            if (($item['solution'] ?? '') === 'custom_page') {
                $wanted[(string) $item['point_key']] = true;
            }
        }

        return CustomPage::query()
            ->where('session_id', $sessionId)
            ->where('company_id', $companyId)
            ->whereIn('status', [CustomPage::SPEC_PENDING, CustomPage::SPEC_READY, CustomPage::FAILED, CustomPage::NOT_ENABLED])
            ->orderBy('id')->get()
            ->filter(fn (CustomPage $p): bool => isset($wanted[$p->point_key]))
            ->values()->all();
    }
}
