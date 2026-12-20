<?php

namespace App\Page\Build;

use App\Models\Page;
use App\Models\PageVersion;
use App\Page\Access\DataScope;
use App\Page\Manifest\ManifestValidator;
use App\Support\Billing\BillingClient;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 存一版页面：查清单 → 存 → 编译 → 记下结果。
 * 清单不对的不存（回错误清单）；清单对、源码自检或编译没过的照样存下来（build_status = failed，带错误清单），
 * 这样改了几回、每回错在哪都留着，只是发布不了。
 *
 * 套餐（契约 §3）：存一版 / 重新编译算一次「页面编译」（page_builds，FLOW，先预留、编译完提交、编译程序挂了释放）；
 * 存新版本前按存储（storage_mb，STOCK）查一次。不够回 billing 原文 402（BillingDenied），只查不存（check）不计。
 */
class VersionBuilder
{
    public function __construct(
        private readonly ManifestValidator $validator,
        private readonly Compiler $compiler,
        private readonly BundleStore $bundles,
        private readonly BillingClient $billing,
    ) {}

    /**
     * 只查不存。
     *
     * @return array{manifest_errors: list<array{path: string, message: string}>, build_errors: list<array<string, mixed>>, sources: list<array<string, mixed>>}
     */
    public function check(mixed $manifest, string $source, int $systemId, int $userId): array
    {
        $checked = $this->validator->validate($manifest, $systemId, $userId);
        $keys = $this->sourceKeys($manifest);
        // 清单有错也接着查源码：一次把两边的问题都给出来（数据源的名字按清单里写的算）
        $built = $this->compiler->compile($source, $keys);

        return [
            'manifest_errors' => $checked['errors'],
            'build_errors' => $built['errors'],
            'sources' => $checked['resolved']['sources'],
        ];
    }

    /**
     * @param  bool  $choosable  清单里的 data_scope 算不算数：人在设计器里存的算，页面助手和模板的不算（跟着上一版）
     * @return array{version: PageVersion|null, manifest_errors: list<array{path: string, message: string}>}
     */
    public function save(Page $page, mixed $manifest, string $source, int $userId, string $note = '', string $origin = 'manual', bool $choosable = true): array
    {
        $last = PageVersion::query()->where('page_id', $page->id)->find((int) $page->current_version_id)
            ?? PageVersion::query()->where('page_id', $page->id)->orderByDesc('version_no')->first();
        $manifest = DataScope::onSave($manifest, $last === null, $last?->manifest, $choosable);
        $checked = $this->validator->validate($manifest, $page->system_id, $userId);
        if ($checked['errors'] !== []) {
            return ['version' => null, 'manifest_errors' => $checked['errors']];
        }
        $this->billing->check((int) $page->company_id, 'storage_mb', BillingClient::mb(strlen($source)), null, $userId);

        return $this->billing->metered((int) $page->company_id, 'page_builds', 1.0, 'build:'.$page->id.':'.bin2hex(random_bytes(8)),
            fn (): array => $this->saveBuilt($page, $manifest, $source, $userId, $note, $origin, $checked),
            false, $userId, ['ref_type' => 'pg_page', 'ref_id' => $page->id]);
    }

    /**
     * @param  array{errors: list<array{path: string, message: string}>, resolved: array<string, mixed>}  $checked
     * @return array{version: PageVersion|null, manifest_errors: list<array{path: string, message: string}>}
     */
    private function saveBuilt(Page $page, mixed $manifest, string $source, int $userId, string $note, string $origin, array $checked): array
    {
        $version = $this->insert($page, [
            'manifest' => $manifest,
            'resolved' => $checked['resolved'],
            'source' => $source,
            'source_digest' => hash('sha256', $source),
            'build_status' => PageVersion::PENDING,
            'origin' => $origin,
            'note' => $note !== '' ? mb_substr($note, 0, 200) : null,
            'created_by' => $userId,
        ]);
        $this->build($version);

        $page->current_version_id = $version->id;
        $page->updated_by = $userId;
        $page->save();
        $this->prune($page);

        return ['version' => $version, 'manifest_errors' => []];
    }

    /**
     * 重新查清单、重新编译一个已有的版本（表单改了字段、运行库升级以后用）。清单现在不对了的，回错误清单，版本不动。
     *
     * @return list<array{path: string, message: string}>
     */
    public function rebuild(Page $page, PageVersion $version, int $userId): array
    {
        $checked = $this->validator->validate($version->manifest, $page->system_id, $userId);
        if ($checked['errors'] !== []) {
            return $checked['errors'];
        }
        $version->resolved = $checked['resolved'];
        $this->billing->metered((int) $page->company_id, 'page_builds', 1.0, 'rebuild:'.$version->id.':'.bin2hex(random_bytes(8)),
            fn () => $this->build($version), false, $userId, ['ref_type' => 'pg_version', 'ref_id' => $version->id]);

        return [];
    }

    /**
     * 发布前把清单按现在的平台再对一遍（表单可能重新发布过、字段可能删了），对得上就把取数用的那份更新掉。
     *
     * @return list<array{path: string, message: string}>
     */
    public function refresh(Page $page, PageVersion $version, int $userId): array
    {
        $checked = $this->validator->validate($version->manifest, $page->system_id, $userId);
        if ($checked['errors'] !== []) {
            return $checked['errors'];
        }
        $version->resolved = $checked['resolved'];
        $version->save();

        return [];
    }

    private function build(PageVersion $version): void
    {
        $keys = array_column($version->resolved['sources'] ?? [], 'key');
        $old = $version->bundle_key;
        try {
            $built = $this->compiler->compile($version->source, $keys);
        } catch (BuildUnavailable $e) {
            // 编译程序的事，不是源码的事：这一版留着（pending），以后可以重新编译
            $version->build_status = PageVersion::PENDING;
            $version->build_errors = null;
            $version->save();
            throw $e;
        }
        if ($built['ok']) {
            $stored = $this->bundles->put((string) $built['js'], (string) $built['css']);
            $version->build_status = PageVersion::OK;
            $version->build_errors = null;
            $version->bundle_key = $stored['key'];
            $version->bundle_digest = $stored['digest'];
            $version->bundle_bytes = $stored['bytes'];
            $version->runtime_version = $this->compiler->runtimeVersion();
        } else {
            $version->build_status = PageVersion::FAILED;
            $version->build_errors = $built['errors'];
            $version->bundle_key = null;
            $version->bundle_digest = null;
            $version->bundle_bytes = 0;
        }
        $version->save();
        if ($old !== null && $old !== $version->bundle_key) {
            $this->bundles->delete($old);
        }
    }

    /** @param  array<string, mixed>  $attributes */
    private function insert(Page $page, array $attributes): PageVersion
    {
        // 版本号 = 这个页面现有的最大号 + 1；两个人同时存撞了号（唯一索引拦住）就再取一次
        for ($try = 0; ; $try++) {
            $no = (int) PageVersion::query()->where('page_id', $page->id)->max('version_no') + 1;
            try {
                return DB::transaction(fn (): PageVersion => PageVersion::query()->create($attributes + ['page_id' => $page->id, 'version_no' => $no]));
            } catch (QueryException $e) {
                if ($try >= 3) {
                    throw $e;
                }
            }
        }
    }

    /** 版本太多了：删最早的，正在用的（当前的、发布着的）不删。 */
    private function prune(Page $page): void
    {
        $max = (int) config('page.max_versions_per_page');
        $count = PageVersion::query()->where('page_id', $page->id)->count();
        if ($count <= $max) {
            return;
        }
        $keep = array_filter([(int) $page->current_version_id, (int) $page->published_version_id]);
        $old = PageVersion::query()->where('page_id', $page->id)->whereNotIn('id', $keep)
            ->orderBy('version_no')->limit($count - $max)->get();
        foreach ($old as $version) {
            $this->bundles->delete($version->bundle_key);
            $version->delete();
        }
    }

    /** @return list<string> */
    private function sourceKeys(mixed $manifest): array
    {
        $keys = [];
        if (is_array($manifest) && is_array($manifest['sources'] ?? null)) {
            foreach ($manifest['sources'] as $s) {
                if (is_array($s) && is_string($s['key'] ?? null)) {
                    $keys[] = $s['key'];
                }
            }
        }

        return $keys;
    }
}
