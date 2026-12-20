<?php

namespace App\SitePartnerKit;

use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use App\SitePartnerKit\Models\KitPackage;
use App\SitePartnerKit\Models\KitVersion;
use App\SitePartnerKit\Package\ImageSniffer;
use App\SitePartnerKit\Package\KitBuild;
use App\SitePartnerKit\Package\KitBuilder;
use App\SitePartnerKit\Package\KitIssues;
use App\SitePartnerKit\Package\PackageReader;
use App\SitePartnerKit\Render\KitInstaller;
use App\SitePartnerKit\Render\KitPaths;
use App\SitePartnerKit\Render\KitPreview;
use App\SitePartnerKit\Support\MarketClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Q2 业务：校验 / 预览 / 工作台草稿 / 提交冻结 / 审核结果回写与安装。钱一律不在这里（J8）；审计走 log-service（SiteAudit）。
 */
class KitService
{
    public const STATUSES = ['submitted', 'review', 'listed', 'rejected', 'offline', 'withdrawn'];

    public function __construct(private readonly MarketClient $market) {}

    // ------------------------------------------------------------------ 校验 / 预览

    /**
     * 文件表 → 完整校验报告（Q2-包格式 §7.1 data）。
     *
     * @param  array<string, string>|null  $files
     */
    public function report(?array $files, KitIssues $issues, int $partnerId = 0, bool $render = true, int $seq = 0): array
    {
        $b = $files === null ? new KitBuild : KitBuilder::build($files, $issues, $partnerId, $seq, 'preview');
        $renderResult = null;
        if ($render && $files !== null && $issues->ok()) {
            $renderResult = KitPreview::check($b);
            foreach ($renderResult as $theme => $r) {
                if (! $r['ok']) {
                    $issues->error($r['code'] ?? 'RENDER_FAILED', '用示例参数在「'.$theme.'」下渲染失败'.(isset($r['error']) ? '：'.$r['error'] : ''));
                }
            }
        }

        return [
            'ok' => $issues->ok(),
            'kind' => $b->kind,
            'key' => $b->key,
            'version' => $b->manifest['version'] ?? null,
            'sha256' => $b->sha256 !== '' ? $b->sha256 : null,
            'bytes' => $b->bytes,
            'file_count' => count($b->files),
            'installed_key' => $b->kind === null ? null
                : ($seq > 0 ? $b->installedKey() : ($b->kind === 'theme' ? 'pk'.$partnerId.'-'.$b->key.'-<n>' : 'pk'.$partnerId.'_'.$b->key.'_<n>')),
            'errors' => $issues->errors,
            'warnings' => $issues->warnings,
            'manifest' => $b->manifest,
            'meta' => $b->manifest !== null ? $b->meta() : null,
            'render' => $renderResult,
        ];
    }

    /**
     * 请求体（package base64 zip 或 files 文件表）→ 文件表。
     *
     * @return array<string, string>|null
     */
    public function filesFromPayload(array $body, KitIssues $issues): ?array
    {
        if (isset($body['package']) && is_string($body['package'])) {
            $zip = base64_decode($body['package'], true);
            if ($zip === false) {
                $issues->error('KIT_ZIP_INVALID', 'package 不是合法的 base64');

                return null;
            }

            return PackageReader::fromZip($zip, $issues);
        }
        if (isset($body['files']) && is_array($body['files'])) {
            return PackageReader::fromFileMap($body['files'], $issues);
        }
        throw SiteException::invalid([['path' => 'package', 'code' => 'required', 'message' => '要给 package（zip 的 base64）或 files（文件表）']]);
    }

    /** @return array<string, string> 主题键 => HTML */
    public function previewHtml(array $files, int $partnerId, ?string $theme, KitIssues $issues): array
    {
        $b = KitBuilder::build($files, $issues, $partnerId, 0, 'preview');
        if ($b->manifest === null || $b->css === null || ($b->kind === 'section' && count($b->templates) !== count($b->manifest['variants']))) {
            return [];
        }
        $themes = $b->kind === 'theme' ? ['theme'] : (array) $b->manifest['themes'];
        if ($theme !== null && $b->kind === 'section') {
            $themes = in_array($theme, $themes, true) ? [$theme] : [];
            if ($themes === []) {
                $issues->error('KIT_MANIFEST_INVALID', '这个区块没有声明适配主题 '.$theme);
            }
        }
        $out = [];
        foreach ($themes as $t) {
            try {
                $out[$t] = KitPreview::render($b, $t);
            } catch (Throwable $e) {
                $issues->error($e instanceof Template\KitRenderBudget ? 'RENDER_BUDGET' : 'RENDER_FAILED', '在「'.$t.'」下渲染失败');
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ 草稿

    public function createPackage(int $partnerId, int $companyId, int $userId, string $kind, string $key, string $name, string $from): KitPackage
    {
        $kinds = ['section', 'theme'];
        $keyRe = $kind === 'theme' ? '/^[a-z][a-z0-9-]{1,19}$/' : '/^[a-z][a-z0-9_]{1,19}$/';
        $errors = [];
        if (! in_array($kind, $kinds, true)) {
            $errors[] = ['path' => 'kind', 'code' => 'invalid', 'message' => 'kind 只能是 section / theme'];
        }
        if (preg_match($keyRe, $key) !== 1) {
            $errors[] = ['path' => 'key', 'code' => 'invalid', 'message' => 'key：小写字母开头 2–20 位'];
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 20 || preg_match('/[\x00-\x1F\x7F<>]/', $name) === 1) {
            $errors[] = ['path' => 'name', 'code' => 'invalid', 'message' => '名称 1–20 字'];
        }
        if ($errors !== []) {
            throw SiteException::invalid($errors);
        }
        if (KitPackage::query()->where('partner_id', $partnerId)->count() >= (int) config('site_kit.max_packages_per_partner', 100)) {
            throw new SiteException(422, 'KIT_TOO_MANY', '素材包数量已达上限');
        }
        if (KitPackage::withTrashed()->where(['partner_id' => $partnerId, 'kind' => $kind, 'key' => $key])->exists()) {
            throw new SiteException(409, 'KIT_KEY_EXISTS', '已经有同名（key）的素材包了');
        }
        $files = StarterKit::files($kind, $key, $name, $from === 'example');

        return KitPackage::query()->create([
            'partner_id' => $partnerId, 'company_id' => $companyId, 'kind' => $kind, 'key' => $key, 'name' => $name,
            'files' => PackageReader::toFileMap($files), 'revision' => 1, 'status' => 'draft', 'created_by' => $userId, 'updated_by' => $userId,
        ]);
    }

    public function find(int $partnerId, int $id): KitPackage
    {
        $p = KitPackage::query()->where('partner_id', $partnerId)->find($id);
        if ($p === null) {
            throw new SiteException(404, 'KIT_NOT_FOUND', '素材包不存在');
        }

        return $p;
    }

    /**
     * 改文件：{path: 内容 | null(删除)}；带 revision 做乐观锁。路径 / 大小规则同包格式（改完的整体必须仍是合法的「文件表」）。
     *
     * @param  array<string, mixed>  $changes
     */
    public function putFiles(KitPackage $p, array $changes, ?int $revision, int $userId): KitPackage
    {
        return DB::transaction(function () use ($p, $changes, $revision, $userId): KitPackage {
            /** @var KitPackage $locked */
            $locked = KitPackage::query()->lockForUpdate()->findOrFail($p->id);
            if ($revision !== null && $revision !== $locked->revision) {
                throw new SiteException(409, 'KIT_REVISION_CONFLICT', '素材包已被修改，请刷新', ['revision' => $locked->revision]);
            }
            $files = (array) $locked->files;
            foreach ($changes as $path => $content) {
                if (! is_string($path)) {
                    continue;
                }
                if ($content === null) {
                    unset($files[$path]);

                    continue;
                }
                if (! is_string($content)) {
                    throw SiteException::invalid([['path' => 'files.'.$path, 'code' => 'invalid', 'message' => '文件内容必须是字符串']]);
                }
                $files[$path] = $content;
            }
            $issues = new KitIssues;
            if (PackageReader::fromFileMap($files, $issues) === null || array_filter($issues->errors, static fn (array $e): bool => in_array($e['code'], ['KIT_PATH_INVALID', 'KIT_FILE_UNEXPECTED', 'KIT_FILE_TOO_LARGE', 'KIT_TOO_LARGE', 'KIT_IMAGE_INVALID'], true)) !== []) {
                throw new SiteException(422, 'SITE_INVALID', $issues->errors[0]['message'] ?? '文件不合法', ['errors' => $issues->errors]);
            }
            $locked->files = $files;
            $locked->revision++;
            $locked->updated_by = $userId;
            $locked->save();

            return $locked;
        });
    }

    /** 文件表（解码后的字节） @return array<string, string> */
    public function decodedFiles(KitPackage $p, KitIssues $issues): array
    {
        return PackageReader::fromFileMap((array) $p->files, $issues) ?? [];
    }

    // ------------------------------------------------------------------ 提交

    public function submit(KitPackage $p, SiteActor $actor, int $partnerId, string $note): KitVersion
    {
        $issues = new KitIssues;
        $files = $this->decodedFiles($p, $issues);
        $report = $this->report($files, $issues, $partnerId, true);
        $p->last_check = ['ok' => $report['ok'], 'errors' => count($issues->errors), 'warnings' => count($issues->warnings), 'at' => now()->toIso8601String()];
        $p->save();
        if (! $issues->ok()) {
            throw new SiteException(422, 'KIT_CHECK_FAILED', '自动检查没通过：'.($issues->errors[0]['message'] ?? ''), ['errors' => $issues->errors, 'warnings' => $issues->warnings]);
        }
        if ($report['kind'] !== $p->kind || $report['key'] !== $p->key) {
            throw new SiteException(422, 'KIT_KEY_MISMATCH', 'manifest 里的 kind / key 必须和素材包一致（'.$p->kind.' / '.$p->key.'）');
        }

        $version = DB::transaction(function () use ($p, $actor, $partnerId, $note, $files, $report): KitVersion {
            KitPackage::query()->lockForUpdate()->findOrFail($p->id);
            if (KitVersion::query()->where('package_id', $p->id)->whereIn('status', ['submitted', 'review'])->exists()) {
                throw new SiteException(409, 'KIT_IN_REVIEW', '上一个版本还在审核中');
            }
            $last = KitVersion::query()->where('package_id', $p->id)->orderByDesc('seq')->first();
            if ($last !== null && version_compare((string) $report['version'], $last->version, '<=')) {
                throw new SiteException(422, 'KIT_VERSION_NOT_NEWER', '版本号必须大于上一次提交的 '.$last->version);
            }
            $seq = (int) ($last?->seq ?? 0) + 1;
            $build = KitBuilder::build($files, new KitIssues, $partnerId, $seq, 'install');
            $v = KitVersion::query()->create([
                'package_id' => $p->id, 'partner_id' => $partnerId, 'company_id' => $p->company_id, 'kind' => $p->kind, 'key' => $p->key,
                'seq' => $seq, 'version' => (string) $report['version'], 'installed_key' => $build->installedKey(),
                'sha256' => $build->sha256, 'bytes' => $build->bytes, 'manifest' => $build->manifest, 'meta' => $build->meta(),
                'status' => 'submitted', 'note' => mb_substr($note, 0, 500) ?: null, 'submitted_by' => $actor->userId,
            ]);
            KitPaths::ensure(dirname(KitPaths::versionZip($v->id)));
            if (file_put_contents(KitPaths::versionZip($v->id), PackageReader::toZip($files)) === false) {
                throw new SiteException(500, 'KIT_STORAGE_FAILED', '保存版本包失败');
            }
            $p->status = 'submitted';
            $p->latest_version_id = $v->id;
            $p->save();

            return $v;
        });

        $res = $this->sendToMarket($p, $version, $actor->userId);
        $this->audit($actor, 'kit.submit', ['package_id' => $p->id, 'version_id' => $version->id, 'version' => $version->version, 'sha256' => $version->sha256, 'market' => $res !== null ? 'sent' : 'pending']);

        return $version;
    }

    /** 发给 Q1 并按回包推进本地状态；Q1 不通 → null（版本停在 submitted，可「重新发送」） */
    private function sendToMarket(KitPackage $p, KitVersion $version, int $userId): ?array
    {
        $m = $version->manifest;
        $res = $this->market->submit([
            'partner_id' => $version->partner_id, 'company_id' => $p->company_id, 'user_id' => $userId, 'kit_version_id' => $version->id,
            'kind' => $version->kind, 'key' => $version->key, 'installed_key' => $version->installed_key, 'version' => $version->version,
            'name' => $m['name'] ?? '', 'description' => $m['description'] ?? '', 'category' => $m['category'] ?? null, 'tags' => $m['tags'] ?? [],
            'sha256' => $version->sha256, 'bytes' => $version->bytes, 'meta' => $version->meta, 'note' => $version->note,
        ]);
        if ($res !== null) {
            // Q1 可能在 submit 处理过程中就回写了 7.2 status（如重复提交已过审）：以回写为准，这里只在还停在 submitted 时推进
            $version->refresh();
            $version->market = $res + ['checked_at' => now()->toIso8601String()];
            $version->market_product_id = $version->market_product_id ?: ($res['product_id'] ?? null);
            $version->market_version_id = $version->market_version_id ?: ($res['version_id'] ?? null);
            if ($version->status === 'submitted') {
                // NEEDS_LISTING：新商品还没截图 / 规格 / 价格，伙伴中心补齐后自己提审 → 本地仍是 submitted，工作台提示去补
                $next = match ($res['status'] ?? 'IN_REVIEW') {
                    'NEEDS_LISTING' => 'submitted',
                    'REJECTED' => 'rejected',
                    default => 'review',   // IN_REVIEW；RELEASED 等 Q1 回写 listed 时再安装
                };
                $version->status = $next;
                if ($next === 'rejected') {
                    $version->reason = $res['reason'] ?? '市场审核未通过';
                    $version->reviewed_at = now();
                }
                $p->status = $next;
                $p->save();
            }
            $version->save();
        }

        return $res;
    }

    public function resend(KitPackage $p, KitVersion $v, SiteActor $actor): KitVersion
    {
        if ($v->status !== 'submitted' || $v->market !== null) {
            throw new SiteException(409, 'KIT_ALREADY_SENT', '这个版本已经送到应用市场了');
        }
        $res = $this->sendToMarket($p, $v, $actor->userId);
        if ($res === null) {
            throw new SiteException(503, 'KIT_MARKET_UNAVAILABLE', '应用市场暂时不通，请稍后再试');
        }
        $this->audit($actor, 'kit.resend', ['package_id' => $p->id, 'version_id' => $v->id]);

        return $v;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    public function marketStatus(array $ids): array
    {
        return $ids === [] ? [] : $this->market->status($ids);
    }

    // ------------------------------------------------------------------ 审核结果回写（Q1）

    public function setStatus(KitVersion $v, string $status, array $extra, string $caller): KitVersion
    {
        if (! in_array($status, ['review', 'listed', 'rejected', 'offline'], true)) {
            throw SiteException::invalid([['path' => 'status', 'code' => 'invalid', 'message' => 'status 只能是 review / listed / rejected / offline']]);
        }
        $priceMode = in_array($extra['price_mode'] ?? null, ['free', 'paid'], true) ? $extra['price_mode'] : ($v->price_mode ?? 'paid');
        if ($status === 'listed') {
            $issues = new KitIssues;
            $zip = @file_get_contents(KitPaths::versionZip($v->id));
            $files = is_string($zip) ? PackageReader::fromZip($zip, $issues) : null;
            $build = $files !== null ? KitBuilder::build($files, $issues, $v->partner_id, $v->seq, 'install') : null;
            if ($build === null || ! $issues->ok() || $build->sha256 !== $v->sha256) {
                Log::error('site_kit.install_rejected', ['version_id' => $v->id, 'errors' => array_slice($issues->codes(), 0, 5)]);
                throw new SiteException(422, 'KIT_INSTALL_FAILED', '版本包校验不通过，不能上架', ['errors' => $issues->errors]);
            }
            KitInstaller::install($build, KitPaths::sections(), KitPaths::themes(), [
                'price_mode' => $priceMode, 'status' => 'listed', 'package_id' => $v->package_id, 'version_id' => $v->id,
            ]);
            $v->installed_at = now();
        } elseif ($status === 'offline' || $status === 'rejected') {
            KitInstaller::uninstall($v->kind, $v->installed_key);
            $v->installed_at = null;
        }
        $v->status = $status;
        $v->price_mode = $priceMode;
        $v->reason = isset($extra['reason']) && is_string($extra['reason']) ? mb_substr($extra['reason'], 0, 500) : $v->reason;
        foreach (['market_product_id', 'market_version_id'] as $k) {
            if (isset($extra[$k]) && is_numeric($extra[$k]) && (int) $extra[$k] > 0) {
                $v->{$k} = (int) $extra[$k];
            }
        }
        if ($status !== 'review') {
            $v->reviewed_at = now();
        }
        $v->save();
        $p = KitPackage::withTrashed()->find($v->package_id);
        if ($p !== null && (int) $p->latest_version_id === $v->id) {
            $p->status = $status;
            $p->save();
        }
        $this->audit(new SiteActor('system', 0, 0), 'kit.status', ['version_id' => $v->id, 'installed_key' => $v->installed_key, 'status' => $status, 'caller' => $caller]);

        return $v;
    }

    public function screenshots(KitVersion $v): array
    {
        $zip = @file_get_contents(KitPaths::versionZip($v->id));
        $files = is_string($zip) ? PackageReader::fromZip($zip, new KitIssues) : null;
        $out = [];
        foreach ((array) $files as $p => $d) {
            if (str_starts_with($p, 'screenshots/')) {
                $out[pathinfo($p, PATHINFO_FILENAME)] = ImageSniffer::dataUri($d);
            }
        }

        return $out;
    }

    private function audit(SiteActor $actor, string $action, array $detail): void
    {
        try {
            SiteAudit::record($actor, $action, null, $detail, 'success', 2);
        } catch (Throwable) {
            // 审计不阻断业务（log-client 只写本地 outbox）
        }
    }
}
