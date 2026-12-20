<?php

namespace App\Domain\CustomPage;

use App\Models\AiGenImportRun;
use App\Models\AiGenSession;
use App\Publish\TenantWriter;
use InvalidArgumentException;

/**
 * 工作台里「自定义页面」卡片背后的操作：列表（顺手把在做的同步一下进度）、改需求书、重写需求书、重新生成。
 */
class CustomPageService
{
    /** 一次列表最多去 page-service 问几个页面的进度 */
    private const MAX_REFRESH = 8;

    public function __construct(
        private readonly PageServiceClient $pages,
        private readonly CustomPagePublisher $publisher,
        private readonly SpecWriter $writer,
    ) {}

    /** @return array<string, mixed> */
    public function view(AiGenSession $session, int $userId): array
    {
        $rows = CustomPage::query()->where('session_id', $session->id)->where('company_id', $session->company_id)->orderBy('id')->get();
        $refreshed = 0;
        foreach ($rows as $page) {
            if ($page->status === CustomPage::GENERATING && (int) $page->page_id > 0 && $refreshed < self::MAX_REFRESH) {
                $refreshed++;
                $this->refresh($page, $userId);
            }
        }

        return [
            'items' => $rows->map(fn (CustomPage $p): array => $p->present())->values()->all(),
            'page_ai' => $rows->isEmpty() ? null : $this->pages->capability((int) $session->company_id, $userId),
            'published' => (int) $session->target_system_app_id > 0,
        ];
    }

    /** 问 page-service 这一页做到哪了，落到本地状态上 */
    public function refresh(CustomPage $page, int $userId): CustomPage
    {
        $s = $this->pages->status((int) $page->company_id, $userId, (int) $page->page_id);
        if ($s === null) {
            return $page;
        }
        $run = (string) ($s['run_status'] ?? '');
        if ($run === 'done' && (bool) ($s['published'] ?? false)) {
            $page->update(['status' => CustomPage::READY, 'error' => null]);
        } elseif ($run === 'done') {
            // 跑完了但没有编译通过的版本可发布：当失败，人可以重试
            $page->update(['status' => CustomPage::FAILED, 'error' => (string) ($s['error'] ?? '页面 AI 做完了，但没有可以发布的版本。')]);
        } elseif (in_array($run, ['failed', 'stopped'], true)) {
            $page->update(['status' => CustomPage::FAILED, 'error' => mb_substr((string) ($s['error'] ?? '页面 AI 这一轮没做完。'), 0, 450)]);
        }

        return $page->refresh();
    }

    /** @throws InvalidArgumentException */
    public function updateSpec(CustomPage $page, string $specText, ?string $name): CustomPage
    {
        if ($page->status === CustomPage::GENERATING) {
            throw new InvalidArgumentException('页面 AI 正在按这份需求书做页面，做完再改。');
        }
        $specText = trim($specText);
        if ($specText === '' || mb_strlen($specText) > SpecWriter::MAX_SPEC_TEXT) {
            throw new InvalidArgumentException('需求书不能为空，也不能超过 '.SpecWriter::MAX_SPEC_TEXT.' 个字。');
        }
        $attrs = ['spec_text' => $specText, 'error' => null];
        if (in_array($page->status, [CustomPage::SPEC_PENDING], true)) {
            $attrs['status'] = CustomPage::SPEC_READY;
        }
        if ($name !== null && trim($name) !== '' && ! $page->materialized()) {
            $attrs['name'] = mb_substr(trim($name), 0, 100);
        }
        $page->update($attrs);

        return $page->refresh();
    }

    /** 让 AI 重写需求书（模型调用） */
    public function rewriteSpec(AiGenSession $session, CustomPage $page): CustomPage
    {
        if ($page->status === CustomPage::GENERATING) {
            throw new InvalidArgumentException('页面 AI 正在按这份需求书做页面，做完再改。');
        }
        $keep = $page->status;
        $page = $this->writer->write($session, $page);
        // 已经落到平台上的（失败 / 未开通 / 已生成）保持原状态，只换需求书
        if (! in_array($keep, [CustomPage::SPEC_PENDING, CustomPage::SPEC_READY], true)) {
            $page->update(['status' => $keep]);
        }

        return $page->refresh();
    }

    /**
     * 系统已发布后重新生成（失败重试 / 开通后补生成 / 已生成的按新需求书重做）。
     *
     * @throws InvalidArgumentException
     */
    public function regenerate(AiGenSession $session, CustomPage $page, int $userId): CustomPage
    {
        $appId = (int) $session->target_system_app_id;
        if ($appId <= 0) {
            throw new InvalidArgumentException('系统还没发布：发布时会一起生成自定义页面。');
        }
        if ($page->status === CustomPage::GENERATING) {
            throw new InvalidArgumentException('页面 AI 正在做这个页面。');
        }
        $this->pages->forgetCapability((int) $session->company_id);
        $capability = $this->pages->capability((int) $session->company_id, $userId);
        if (! $capability['enabled']) {
            $page->update(['status' => CustomPage::NOT_ENABLED, 'error' => (string) ($capability['reason'] ?? '这家企业还没有开通页面 AI。')]);

            throw new InvalidArgumentException((string) ($capability['reason'] ?? '这家企业还没有开通页面 AI，请联系平台开通。'));
        }
        $columns = $this->columnIds($session);
        $parentId = $page->parent_key !== null ? (int) ($columns[$page->parent_key] ?? 0) : 0;
        $this->publisher->publishOne(new TenantWriter((int) $session->company_id, $userId), $appId, $page, $parentId > 0 ? $parentId : null);

        return $page->refresh();
    }

    /** @return array<string, int> 最近一次发布 / 同步记下的栏目 key → column_id */
    private function columnIds(AiGenSession $session): array
    {
        $runs = AiGenImportRun::query()->where('session_id', $session->id)->orderByDesc('id')->limit(10)->get();
        foreach ($runs as $run) {
            $columns = $run->id_map_json['columns'] ?? null;
            if (is_array($columns) && $columns !== []) {
                return array_map('intval', $columns);
            }
        }

        return [];
    }
}
