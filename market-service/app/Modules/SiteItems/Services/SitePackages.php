<?php

namespace App\Modules\SiteItems\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\ProductEditor;
use App\Modules\SiteItems\Support\SiteTypes;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 官网素材包上传 = 这类商品的「打包」（契约 29 J2 J3；替代 installer package_export）：
 *   本地检查（PackageInspector，永远执行）→ Q2 校验（KitClient，权威；没上线时桩）→ 存包（按 sha）→ 建 DRAFT 版本 + mkl_builds(DONE) + mks_site_packages。
 * 检查不过：不建版本（版本号不被占用），回 422 SITE_PACKAGE_INVALID {errors, warnings}，服务商改完重传。
 * 之后提审走现有 POST /partner/products/{id}/submit（Listings::submit 认最新 DRAFT 版本 + 打包记录 DONE），审核流见 SiteReview。
 */
final class SitePackages
{
    public function __construct(
        private readonly PackageInspector $inspector,
        private readonly KitClient $kit,
        private readonly PackageStore $store,
        private readonly ProductEditor $editor,
        private readonly Catalog $catalog,
    ) {}

    /** 只检查不落库（工作台「自检」） */
    public function check(string $kind, string $bytes): array
    {
        return $this->runChecks($kind, $bytes, false);
    }

    /**
     * 全部检查：本地 → Q2 校验 → （$withPreview）Q2 预览三套官方主题 × 电脑 / 手机，要求手机断点渲染成功（J3）。
     *
     * @return array{ok: bool, status: string, errors: list<array>, warnings: list<array>, meta: ?array, files: list<string>, sha256: string, kit: string, preview?: array}
     */
    public function runChecks(string $kind, string $bytes, bool $withPreview, ?int $partnerId = null): array
    {
        $local = $this->inspector->inspect($bytes, $kind);
        $out = ['ok' => $local['ok'], 'status' => $local['ok'] ? 'PASSED' : 'FAILED', 'errors' => $local['errors'], 'warnings' => $local['warnings'], 'meta' => $local['meta'],
            'files' => $local['files'], 'sha256' => $local['sha256'] ?: hash('sha256', $bytes), 'kit' => 'skipped'];
        if (! $local['ok']) {
            return $out;
        }
        $remote = $this->kit->validate($kind, $bytes, $partnerId);
        $out['kit'] = $remote['source'];
        $out['errors'] = array_merge($out['errors'], $remote['errors']);
        $out['warnings'] = array_merge($out['warnings'], $remote['warnings']);
        if (! $remote['ok']) {
            $out['ok'] = false;
            $out['status'] = 'FAILED';
            if ($remote['errors'] === []) {
                $out['errors'][] = ['path' => '', 'code' => 'kit_rejected', 'message' => '素材校验没通过'];
            }

            return $out;
        }
        if ($remote['source'] === 'stub') {
            $out['status'] = 'STUB';
        }
        if ($withPreview) {
            $pv = $this->kit->preview($kind, $bytes, (array) config('market_site_items.official_themes', []), ['desktop', 'mobile']);
            $out['preview'] = ['source' => $pv['source'], 'items' => array_map(fn ($i) => array_diff_key($i, ['html' => 1]), $pv['items'])];
            if ($pv['source'] === 'remote') {
                $mobile = array_filter($pv['items'], fn ($i) => $i['device'] === 'mobile');
                $bad = array_filter($pv['items'], fn ($i) => ! $i['ok']);
                if ($mobile === [] || $bad !== []) {
                    $out['ok'] = false;
                    $out['status'] = 'FAILED';
                    foreach ($bad ?: [['theme' => '', 'device' => 'mobile', 'error' => '没有手机断点的渲染结果']] as $b) {
                        $out['errors'][] = ['path' => 'preview.'.$b['theme'].'.'.$b['device'], 'code' => 'render_failed', 'message' => '预览渲染失败（'.$b['theme'].' / '.$b['device'].'）：'.($b['error'] ?? '')];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param  array{kit_version_id?: int, installed_key?: string}  $kit  经 Q2 工作台提交（KitSubmissions）：用 Q2 分配的 installed_key 与版本 id
     */
    public function upload(array $p, array $seller, string $bytes, array $in, int $userId, array $kit = []): array
    {
        if (! SiteTypes::handles($p)) {
            throw MarketException::validation(['product_id' => ['这个商品不是官网主题 / 区块']]);
        }
        if (in_array($p['status'], ['IN_REVIEW', 'FORCE_DELISTED', 'ARCHIVED', 'LOCKED'], true)) {
            throw MarketException::stateConflict((string) $p['status'], ['DRAFT', 'REJECTED', 'APPROVED', 'ON_SALE', 'OFF_SHELF', 'PAUSED'], '商品当前状态不能上传新版本');
        }
        $version = (string) ($in['version'] ?? '');
        if (! preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/', $version)) {
            throw MarketException::validation(['version' => ['版本号格式为 x.y.z']]);
        }
        if (DB::table('mkt_product_versions')->where('product_id', $p['id'])->where('version', $version)->exists()) {
            throw MarketException::duplicate('版本号已存在');
        }
        $last = DB::table('mkt_product_versions')->where('product_id', $p['id'])->whereIn('review_status', ['RELEASED', 'SUPERSEDED'])->orderByDesc('version_no')->value('version');
        if ($last !== null && version_compare($version, (string) $last, '<=')) {
            throw MarketException::validation(['version' => ['新版本号要大于已发布的 '.$last]]);
        }
        $kind = SiteTypes::kindOf((string) $p['template_subtype']);
        $owner = (int) $p['owner_partner_id'];
        $res = $this->runChecks($kind, $bytes, false, $owner > 0 ? $owner : null);
        $meta = $res['meta'];
        $seq = 0;
        $siteKey = '';
        if ($res['ok'] && $meta !== null) {
            // 同一商品的 key / 区块类型不能换（换了等于换了一个商品，已购客户站点里的引用会断）
            $prev = DB::table('mks_site_packages')->where('product_id', $p['id'])->orderByDesc('id')->first();
            if ($prev !== null && ($prev->item_key !== $meta['key'] || ($kind === 'section' && $prev->section_type !== $meta['section_type']))) {
                $res['ok'] = false;
                $res['errors'][] = ['path' => 'manifest.key', 'code' => 'key_changed', 'message' => '同一个商品的 key / section_type 不能改（上一版是 '.$prev->item_key.'）'];
            }
            if (DB::table('mks_site_packages')->where('owner_partner_id', $owner)->where('kind', $kind)->where('item_key', $meta['key'])->where('product_id', '<>', $p['id'])->exists()) {
                $res['ok'] = false;
                $res['errors'][] = ['path' => 'manifest.key', 'code' => 'key_taken', 'message' => '你的另一个商品已经用了这个 key'];
            }
            // 最终键名 = Q2 installed_key：Q2 提交的用 Q2 分配的（校验属于本伙伴 / 本 key）；市场直传的按本素材已有最大序号 + 1
            if (isset($kit['installed_key'])) {
                $seq = (int) SiteTypes::parseInstalledKey($kind, $meta['key'], $owner, (string) $kit['installed_key']);
                if ($seq <= 0) {
                    $res['ok'] = false;
                    $res['errors'][] = ['path' => 'installed_key', 'code' => 'installed_key_mismatch', 'message' => 'Q2 的 installed_key 与伙伴 / manifest key 对不上'];
                }
            } else {
                $seq = 1 + (int) DB::table('mks_site_packages')->where('owner_partner_id', $owner)->where('kind', $kind)->where('item_key', $meta['key'])->max('seq');
            }
            $siteKey = SiteTypes::siteKey($kind, $meta['key'], $owner, $seq);
            if ($owner > 0 && $seq > 0 && DB::table('mks_site_packages')->where('kind', $kind)->where('site_key', $siteKey)->exists()) {
                $res['ok'] = false;
                $res['errors'][] = ['path' => 'installed_key', 'code' => 'site_key_conflict', 'message' => '站点键 '.$siteKey.' 已被占用（同一素材请只用一个渠道提交）'];
            }
            if ($meta['version'] !== $version) {
                $res['warnings'][] = ['path' => 'manifest.version', 'code' => 'version_mismatch', 'message' => 'manifest 里的版本 '.$meta['version'].' 与上传的版本号 '.$version.' 不一致，以上传的为准'];
            }
        }
        if (! $res['ok']) {
            throw new MarketException('SITE_PACKAGE_INVALID', '素材包检查没通过，按提示改完重新上传', 422, ['errors' => $res['errors'], 'warnings' => $res['warnings']]);
        }
        $stored = $this->store->put($bytes);
        $manifest = ['site' => ['kind' => $kind, 'key' => $meta['key'], 'site_key' => $siteKey, 'section_type' => $meta['section_type'], 'variants' => $meta['variants'],
            'themes' => $meta['themes'], 'name' => $meta['name']], 'package' => ['id' => (string) $p['code'], 'name' => (string) $p['title'], 'version' => $version]];
        $vid = DB::transaction(function () use ($p, $seller, $version, $in, $stored, $manifest, $res, $meta, $kind, $siteKey, $userId, $seq, $kit) {
            $vid = $this->editor->createVersion((int) $p['id'], ['version' => $version, 'changelog' => isset($in['changelog']) ? mb_substr((string) $in['changelog'], 0, 2000) : null,
                'package_sha256' => $stored['sha256'], 'package_kind' => SiteTypes::PKG_KIND, 'manifest' => $manifest, 'inventory' => ['site_files' => $res['files']]]);
            // 打包记录：Listings::submit 认「最新打包记录 DONE」才放提审；content_hash = 包 sha（VersionDiff 判「包没变」用）
            $buildId = (int) DB::table('mkl_builds')->insertGetId(['product_id' => (int) $p['id'], 'version_id' => $vid, 'owner_partner_id' => (int) $p['owner_partner_id'],
                'company_id' => (int) ($seller['company_id'] ?? $p['owner_company_id']), 'source_type' => (int) $p['owner_partner_id'] > 0 ? 'own_system' : 'platform',
                'source_ref' => 'site:'.$siteKey, 'status' => 'DONE', 'package_sha256' => $stored['sha256'], 'content_hash' => $stored['sha256'],
                'report' => Clock::json(['site_check' => array_diff_key($res, ['files' => 1, 'meta' => 1])]), 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('mkt_product_versions')->where('id', $vid)->update(['build_id' => $buildId, 'updated_at' => now()]);
            DB::table('mks_site_packages')->insert(['product_id' => (int) $p['id'], 'version_id' => $vid, 'owner_partner_id' => (int) $p['owner_partner_id'], 'kind' => $kind,
                'item_key' => $meta['key'], 'site_key' => $siteKey, 'section_type' => $meta['section_type'], 'variants' => Clock::json($meta['variants']), 'themes' => Clock::json($meta['themes']),
                'screenshots' => Clock::json($meta['screenshots']), 'builtin' => '0', 'disk' => $stored['disk'], 'path' => $stored['path'], 'sha256' => $stored['sha256'],
                'bytes' => $stored['bytes'], 'manifest' => Clock::json($meta), 'check_status' => $res['status'], 'check_report' => Clock::json(array_diff_key($res, ['files' => 1, 'meta' => 1])),
                'checked_at' => now(), 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
                'seq' => $seq, 'kit_version_id' => isset($kit['kit_version_id']) ? (int) $kit['kit_version_id'] : null]);

            return $vid;
        });

        return $this->shape((int) DB::table('mks_site_packages')->where('version_id', $vid)->value('id'));
    }

    public function forVersion(int $versionId): ?object
    {
        return DB::table('mks_site_packages')->where('version_id', $versionId)->first();
    }

    /** 当前上架版本（current_version_id）的包；没有就取最新一个过审版本 */
    public function current(array $p): ?object
    {
        $row = ! empty($p['current_version_id']) ? $this->forVersion((int) $p['current_version_id']) : null;

        return $row ?? DB::table('mks_site_packages as s')->join('mkt_product_versions as v', 'v.id', '=', 's.version_id')->where('s.product_id', (int) $p['id'])
            ->whereIn('v.review_status', ['RELEASED', 'SUPERSEDED'])->orderByDesc('v.version_no')->select('s.*')->first();
    }

    public function bytes(object $row): string
    {
        if ($row->builtin === '1' || ! $row->sha256) {
            throw MarketException::notFound('平台内置主题没有素材包');
        }

        return $this->store->get((string) $row->sha256, $row->disk, $row->path);
    }

    /** 截图（第 n 张，0 起）：只认 manifest 截图清单里的路径；返回 [mime, bytes] */
    public function screenshot(object $row, int $n): array
    {
        $shots = Clock::decode($row->screenshots);
        $name = $shots[$n] ?? null;
        if (! is_string($name) || $row->builtin === '1') {
            throw MarketException::notFound('截图不存在');
        }
        $data = $this->store->entry($this->bytes($row), $name);
        $mime = $data !== null ? PackageInspector::imageMime($data) : null;
        if ($mime === null) {
            throw MarketException::notFound('截图不存在');
        }

        return [$mime, $data];
    }

    public function shape(int $id, bool $internal = true): array
    {
        $r = DB::table('mks_site_packages')->where('id', $id)->first() ?? throw MarketException::notFound('素材包不存在');
        $v = DB::table('mkt_product_versions')->where('id', $r->version_id)->first(['version', 'review_status', 'changelog', 'released_at']);
        $out = ['id' => (int) $r->id, 'product_id' => (int) $r->product_id, 'version_id' => (int) $r->version_id, 'version' => $v->version ?? null, 'review_status' => $v->review_status ?? null,
            'kind' => $r->kind, 'item_key' => $r->item_key, 'site_key' => $r->site_key, 'section_type' => $r->section_type, 'variants' => Clock::decode($r->variants),
            'themes' => Clock::decode($r->themes), 'screenshot_count' => count(Clock::decode($r->screenshots)), 'builtin' => $r->builtin === '1', 'sha256' => $r->sha256,
            'bytes' => (int) $r->bytes, 'owner' => SiteTypes::owner((int) $r->owner_partner_id), 'released_at' => $v->released_at ?? null, 'changelog' => $v->changelog ?? null];
        if ($internal) {
            $out['check_status'] = $r->check_status;
            $out['check'] = Clock::decode($r->check_report);
            $out['checked_at'] = $r->checked_at;
            $out['seq'] = (int) ($r->seq ?? 0);
            $out['kit_version_id'] = isset($r->kit_version_id) ? (int) $r->kit_version_id : null;
            $out['kit_status'] = $r->kit_status ?? null;
            $out['kit_synced_at'] = $r->kit_synced_at ?? null;
        }

        return $out;
    }
}
