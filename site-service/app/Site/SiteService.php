<?php

namespace App\Site;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Config\ConfigValidator;
use App\Site\Events\SiteCreated;
use App\Site\Events\SiteStatusChanged;
use App\Site\Models\Site;
use App\Site\Models\SiteAsset;
use App\Site\Models\SitePage;
use App\Site\Publish\PublishFs;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 站点：开通（一家一个，H4）、整份配置读写（保存即校验，H7）、站点级设置、slug（H1）。
 * 所有写方法都收 SiteActor：企业管理员、平台员工、被授权服务商用同一套方法（H10）。
 */
class SiteService
{
    public const SLUG_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{1,30})[a-z0-9]$/';

    public function __construct(
        private readonly ConfigValidator $validator,
        private readonly ThemeRegistry $themes,
        private readonly SectionRegistry $sections,
        private readonly PublishFs $fs,
    ) {}

    public function forCompany(int $companyId): ?Site
    {
        return $companyId > 0 ? Site::query()->where('company_id', $companyId)->first() : null;
    }

    public function forCompanyOrFail(int $companyId): Site
    {
        return $this->forCompany($companyId) ?? throw SiteException::notFound();
    }

    /** 整份配置（站点级 settings + 页面） */
    public function config(Site $site): array
    {
        $settings = (array) $site->settings;
        $pages = [];
        foreach (SitePage::query()->where('site_id', $site->id)->orderBy('sort')->orderBy('id')->get() as $p) {
            $pages[] = [
                'key' => $p->key,
                'title' => $p->title,
                'path' => $p->path,
                'template' => (string) ($p->seo['_template'] ?? 'single'),
                'visible' => (bool) $p->visible,
                'seo' => array_diff_key((array) $p->seo, ['_template' => true, '_banner' => true]),
                'banner' => (array) ($p->seo['_banner'] ?? []),
                'sections' => (array) $p->sections,
            ];
        }

        return ['schema' => 1, 'theme' => $site->theme] + $settings + ['pages' => $pages];
    }

    /** 校验选项：素材必须是本站的；custom_css 只有平台 / 服务商能改 */
    public function validateOptions(?Site $site, SiteActor $actor, bool $publish = false): array
    {
        return [
            'publish' => $publish,
            'operator' => $actor->isOperator() || $actor->type === 'system',
            'keep_css' => $site !== null ? (string) (($site->settings ?? [])['custom_css'] ?? '') : '',
            'asset' => $site === null ? static fn (int $id): bool => false
                : static fn (int $id): bool => SiteAsset::query()->where('site_id', $site->id)->whereKey($id)->exists(),
        ];
    }

    /**
     * 开通。$input：slug?、theme?、config?（整份，S4 起稿选定后用）。
     */
    public function create(SiteActor $actor, int $companyId, array $input): Site
    {
        if ($companyId <= 0) {
            throw SiteException::forbidden('SITE_NO_COMPANY', '缺少企业');
        }
        if ($this->forCompany($companyId) !== null) {
            throw new SiteException(409, 'SITE_EXISTS', '这家企业已经有官网了（一家一个）');
        }
        $slug = isset($input['slug']) && $input['slug'] !== '' ? strtolower(trim((string) $input['slug'])) : $this->autoSlug($companyId);
        if (($problem = $this->slugProblem($slug, null)) !== null) {
            throw new SiteException(422, 'SITE_SLUG_INVALID', $problem, ['errors' => [['path' => 'slug', 'code' => 'bad_slug', 'message' => $problem]]]);
        }
        $config = is_array($input['config'] ?? null) ? $input['config'] : $this->skeleton((string) ($input['theme'] ?? ''), (string) ($input['name'] ?? ''));
        if (isset($input['theme']) && is_string($input['theme']) && $input['theme'] !== '' && ! is_array($input['config'] ?? null)) {
            $config['theme'] = $input['theme'];
        }
        // AI 起稿方案（S4 向导新站直接 POST {config}）只有正文、不带导航栏 / 页脚：按主题骨架补上，
        // 否则发布出来没有导航、没有页脚，也显示不了备案号（SITE1 2026-12-18）。显式给了的（含 null）不动。
        $filled = [];
        if (is_array($input['config'] ?? null)) {
            $skel = $this->skeleton(is_string($config['theme'] ?? null) ? $config['theme'] : '', '');
            foreach (['header', 'footer'] as $slot) {
                if (! array_key_exists($slot, $config) && isset($skel[$slot])) {
                    $config[$slot] = $skel[$slot];
                    $filled[] = $slot;
                }
            }
            if ($filled !== [] && $this->validator->errors($config, $this->validateOptions(null, $actor)) !== []) {
                foreach ($filled as $slot) {
                    $config[$slot]['props'] = (array) ($this->sections->get((string) $config[$slot]['type'])['fixture']['props'] ?? []);
                }
                if ($this->validator->errors($config, $this->validateOptions(null, $actor)) !== []) {
                    foreach ($filled as $slot) {
                        $config[$slot]['props'] = [];
                    }
                }
                if ($this->validator->errors($config, $this->validateOptions(null, $actor)) !== []) {
                    // 还不行就不补，保持原样（报原来的错）
                    foreach ($filled as $slot) {
                        unset($config[$slot]);
                    }
                }
            }
        }
        // 新站还没有素材：带 asset: 的引用一律不认
        if (! is_array($input['config'] ?? null) && $this->validator->errors($config, $this->validateOptions(null, $actor)) !== []) {
            // 骨架里导航 / 页脚的示例参数不合规（比如变体参数链到还没有的「联系我们」页）：先退回 fixture.props，再不行退回空参数（按 schema default 补）
            foreach (['header', 'footer'] as $slot) {
                if (isset($config[$slot])) {
                    $config[$slot]['props'] = (array) ($this->sections->get((string) $config[$slot]['type'])['fixture']['props'] ?? []);
                }
            }
            if ($this->validator->errors($config, $this->validateOptions(null, $actor)) !== []) {
                foreach (['header', 'footer'] as $slot) {
                    if (isset($config[$slot])) {
                        $config[$slot]['props'] = [];
                    }
                }
            }
        }
        $clean = $this->validator->validate($config, $this->validateOptions(null, $actor));
        try {
            $site = DB::transaction(function () use ($actor, $companyId, $slug, $clean): Site {
                $site = new Site([
                    'company_id' => $companyId,
                    'slug' => $slug,
                    'public_key' => Str::lower(Str::random(20)),
                    'theme' => $clean['theme'],
                    'settings' => $this->settingsOf($clean),
                    'revision' => 1,
                    'status' => 'draft',
                    'owner_user_id' => $actor->isTenant() ? $actor->userId : 0,
                    'built_by' => $actor->builtBy(),
                    'theme_source' => $this->themeSource($clean['theme']),
                    'created_by' => $actor->userId,
                    'updated_by' => $actor->userId,
                ]);
                $site->save();
                $this->writePages($site, $clean['pages']);

                return $site;
            });
        } catch (QueryException $e) {
            // 并发开通撞上唯一键
            if ($this->forCompany($companyId) !== null) {
                throw new SiteException(409, 'SITE_EXISTS', '这家企业已经有官网了（一家一个）');
            }
            throw new SiteException(409, 'SITE_SLUG_TAKEN', '这个地址已被占用');
        }
        SiteAudit::record($actor, 'create', $site, ['slug' => $slug, 'theme' => $clean['theme']]);
        event(new SiteCreated($site, $actor));

        return $site;
    }

    /**
     * 整份替换（编辑器整存、AI 起稿应用、代客调整）。带 revision 时做乐观锁。
     */
    public function saveConfig(Site $site, SiteActor $actor, array $config, ?int $revision = null): Site
    {
        return DB::transaction(function () use ($site, $actor, $config, $revision): Site {
            /** @var Site $locked */
            $locked = Site::query()->lockForUpdate()->findOrFail($site->id);
            if ($revision !== null && $revision !== (int) $locked->revision) {
                throw SiteException::conflict((int) $locked->revision);
            }
            $clean = $this->validator->validate($config, $this->validateOptions($locked, $actor));
            $before = $this->config($locked);
            $locked->theme = $clean['theme'];
            $locked->settings = $this->settingsOf($clean);
            $locked->revision = (int) $locked->revision + 1;
            $locked->updated_by = $actor->userId;
            $locked->theme_source = $this->themeSource($clean['theme']);
            if ($actor->isTenant() && $actor->userId > 0 && (($before['lead_form'] ?? null) != ($clean['lead_form'] ?? null) || $locked->owner_user_id <= 0 || $this->sourcesChanged($before, $clean))) {
                // 读表单 / 写留言用的身份 = 最后一次绑定数据源的企业管理员（有这个系统的设计权限）
                $locked->owner_user_id = $actor->userId;
            }
            if ($actor->isOperator() && $locked->built_by === 'self') {
                $locked->built_by = $actor->builtBy();
            }
            $locked->save();
            $this->writePages($locked, $clean['pages']);
            if ($actor->isOperator()) {
                SiteAudit::record($actor, 'assist_edit', $locked, ['revision' => $locked->revision]);
            }

            return $locked;
        });
    }

    /** 部分改站点级段（theme brand nav header footer info seo analytics lead_form custom_css） */
    public function updateSettings(Site $site, SiteActor $actor, array $patch, ?int $revision = null): Site
    {
        $allowed = ['theme', 'brand', 'nav', 'header', 'footer', 'info', 'seo', 'analytics', 'lead_form', 'custom_css'];
        $unknown = array_diff(array_keys($patch), $allowed);
        if ($unknown !== []) {
            throw SiteException::invalid(array_map(fn ($k) => ['path' => (string) $k, 'code' => 'unknown_key', 'message' => '不认识的配置项'], array_values($unknown)));
        }
        $config = $this->config($site);
        foreach ($patch as $k => $v) {
            if ($v === null && in_array($k, ['analytics', 'lead_form', 'header', 'footer', 'custom_css'], true)) {
                unset($config[$k]);
            } else {
                $config[$k] = $v;
            }
        }

        return $this->saveConfig($site, $actor, $config, $revision);
    }

    // ------------------------------------------------------------------ slug

    public function slugProblem(string $slug, ?int $siteId): ?string
    {
        if (preg_match(self::SLUG_PATTERN, $slug) !== 1 || str_contains($slug, '--')) {
            return '地址只能用小写字母、数字和 -，3–32 位，不能以 - 开头或结尾';
        }
        if (in_array($slug, (array) config('site.slug_reserved', []), true) || str_starts_with($slug, 'xn--')) {
            return '这个地址是平台保留的，换一个';
        }
        $owner = Site::query()->where('slug', $slug)->value('id');
        if ($owner !== null && (int) $owner !== (int) $siteId) {
            return '这个地址已被占用';
        }
        $hist = DB::table('site_slug_history')->where('slug', $slug)->first();
        if ($hist !== null && (int) $hist->site_id !== (int) $siteId && now()->lt($hist->redirect_until)) {
            return '这个地址刚被别的站点用过，'.(int) config('site.slug_redirect_days', 30).' 天内不能使用';
        }

        return null;
    }

    public function changeSlug(Site $site, SiteActor $actor, string $slug): Site
    {
        $slug = strtolower(trim($slug));
        if ($slug === $site->slug) {
            return $site;
        }
        if (($problem = $this->slugProblem($slug, $site->id)) !== null) {
            throw new SiteException(422, 'SITE_SLUG_INVALID', $problem, ['errors' => [['path' => 'slug', 'code' => 'bad_slug', 'message' => $problem]]]);
        }
        $old = $site->slug;
        try {
            DB::transaction(function () use ($site, $slug, $old, $actor): void {
                DB::table('site_slug_history')->where('slug', $slug)->delete();   // 自己改回旧名 / 过期的历史
                DB::table('site_slug_history')->insert([
                    'site_id' => $site->id, 'slug' => $old,
                    'redirect_until' => now()->addDays((int) config('site.slug_redirect_days', 30)),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $site->slug = $slug;
                $site->updated_by = $actor->userId;
                $site->save();
            });
        } catch (QueryException) {
            throw new SiteException(409, 'SITE_SLUG_TAKEN', '这个地址已被占用');
        }
        // 公开可见的站点：新名字立即可访问，旧名字交给 fallback 301（一个月）
        if ($site->isLive()) {
            $this->fs->link($slug, $site->id);
        }
        $this->fs->unlink($old);
        SiteAudit::record($actor, 'slug_change', $site, ['from' => $old, 'to' => $slug], 'success', 2);
        event(new SiteStatusChanged($site, 'slug'));

        return $site;
    }

    // ------------------------------------------------------------------ 内部

    /** @param  list<array<string, mixed>>  $pages */
    private function writePages(Site $site, array $pages): void
    {
        SitePage::query()->where('site_id', $site->id)->delete();
        foreach ($pages as $i => $p) {
            SitePage::query()->create([
                'site_id' => $site->id,
                'key' => $p['key'],
                'path' => $p['path'],
                'title' => $p['title'],
                'sort' => $i,
                'visible' => (bool) $p['visible'],
                'seo' => ((array) $p['seo']) + (($p['template'] ?? 'single') !== 'single' ? ['_template' => $p['template']] : [])
                    + (($p['banner'] ?? []) !== [] ? ['_banner' => $p['banner']] : []),
                'sections' => $p['sections'],
            ]);
        }
    }

    private function settingsOf(array $clean): array
    {
        return array_diff_key($clean, ['schema' => true, 'theme' => true, 'pages' => true]);
    }

    private function themeSource(string $theme): string
    {
        $owner = (string) ($this->themes->get($theme)['owner'] ?? 'platform');

        return preg_match('/^(platform|partner:\d+)$/', $owner) === 1 ? $owner : 'custom';
    }

    private function sourcesChanged(array $before, array $after): bool
    {
        $collect = static function (array $c): array {
            $out = [];
            foreach ((array) ($c['pages'] ?? []) as $p) {
                foreach ((array) ($p['sections'] ?? []) as $s) {
                    if (isset($s['source'])) {
                        $out[] = [$s['source']['system_id'] ?? 0, $s['source']['column_id'] ?? 0];
                    }
                }
            }
            sort($out);

            return $out;
        };

        return $collect($before) !== $collect($after);
    }

    private function autoSlug(int $companyId): string
    {
        $base = 'site'.$companyId;
        if ($this->slugProblem($base, null) === null) {
            return $base;
        }
        for ($i = 0; $i < 5; $i++) {
            $s = 'site'.$companyId.'-'.strtolower(Str::random(4));
            if ($this->slugProblem($s, null) === null) {
                return $s;
            }
        }

        throw new SiteException(409, 'SITE_SLUG_TAKEN', '自动分配地址失败，请自己填一个');
    }

    /** 新站骨架：默认主题 + 首页（导航栏、页脚按主题 defaults 选变体；区块目录里没有就不放） */
    public function skeleton(string $theme = '', string $name = ''): array
    {
        $theme = $theme !== '' && $this->themes->usable($theme) ? $theme : $this->themes->defaultKey();
        $def = $this->themes->get($theme);
        $cfg = [
            'theme' => $theme,
            'brand' => $name !== '' ? ['name' => mb_substr($name, 0, 40)] : [],
            'nav' => [['title' => '首页', 'link' => 'page:home']],
            'info' => [],
            'seo' => [],
            'pages' => [['key' => 'home', 'title' => '首页', 'path' => '', 'sections' => []]],
        ];
        foreach (['header' => 'nav', 'footer' => 'footer'] as $slot => $defKey) {
            $sec = null;
            foreach ($this->sections->all() as $d) {
                if (($d['slot'] ?? 'main') === $slot && $d['meta']['status'] !== 'offline') {
                    $sec = $d;
                    break;
                }
            }
            if ($sec === null) {
                continue;
            }
            $type = $sec['type'];
            $variant = (string) ($def['defaults'][$defKey] ?? '');
            $variant = in_array($variant, $sec['variants'], true) ? $variant : $sec['variants'][0];
            $cfg[$slot] = ['type' => $type, 'variant' => $variant, 'props' => \App\Site\Catalog\SectionRegistry::initialProps($sec, $variant)];
        }

        return $cfg;
    }
}
