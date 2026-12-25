<?php

namespace App\Http\Controllers;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Config\ConfigValidator;
use App\Site\Models\Site;
use App\Site\Models\SiteVersion;
use App\Site\Render\SiteUrls;
use App\Site\SiteService;
use App\Site\Stats\VisitService;
use App\Site\Support\SiteException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 企业端：站点、整份配置、站点级设置、slug、目录、概览（S1-接口 §8） */
class SiteController extends Controller
{
    public function __construct(private readonly SiteService $sites) {}

    public function show(Request $request): JsonResponse
    {
        $site = $this->sites->forCompany((int) $request->attributes->get('company_id'));
        if ($site === null) {
            throw new SiteException(404, 'SITE_NOT_FOUND', '还没有开通官网', ['can_create' => true]);
        }

        return $this->ok(['site' => self::present($site), 'config' => $this->sites->config($site)]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'slug' => 'sometimes|nullable|string|max:40',
            'theme' => 'sometimes|nullable|string|max:64',
            'name' => 'sometimes|nullable|string|max:40',
            'config' => 'sometimes|nullable|array',
        ]);
        $site = $this->sites->create($this->actor($request), (int) $request->attributes->get('company_id'), $input);

        return $this->ok(['site' => self::present($site), 'config' => $this->sites->config($site)], 201);
    }

    public function putConfig(Request $request): JsonResponse
    {
        $request->validate(['config' => 'required|array', 'revision' => 'sometimes|integer']);
        $site = $this->sites->saveConfig($this->site($request), $this->actor($request), (array) $request->input('config'), $this->revision($request));

        return $this->ok(['site' => self::present($site), 'config' => $this->sites->config($site)]);
    }

    public function patchSettings(Request $request): JsonResponse
    {
        $patch = $request->except(['revision']);
        $site = $this->sites->updateSettings($this->site($request), $this->actor($request), $patch, $this->revision($request));

        return $this->ok(['site' => self::present($site), 'config' => $this->sites->config($site)]);
    }

    public function validateConfig(Request $request, ConfigValidator $validator): JsonResponse
    {
        $request->validate(['config' => 'required|array', 'publish' => 'sometimes|boolean']);
        $site = $this->sites->forCompany((int) $request->attributes->get('company_id'));
        $errors = $validator->errors((array) $request->input('config'), $this->sites->validateOptions($site, $this->actor($request), (bool) $request->input('publish', false)));

        return $this->ok(['ok' => $errors === [], 'errors' => $errors]);
    }

    public function slugCheck(Request $request): JsonResponse
    {
        $slug = strtolower(trim((string) $request->query('slug', '')));
        $site = $this->sites->forCompany((int) $request->attributes->get('company_id'));
        $problem = $this->sites->slugProblem($slug, $site?->id);

        return $this->ok(['slug' => $slug, 'available' => $problem === null, 'message' => $problem, 'url' => $problem === null ? SiteUrls::publicUrl($slug) : null]);
    }

    public function patchSlug(Request $request): JsonResponse
    {
        $request->validate(['slug' => 'required|string|max:40']);
        $site = $this->sites->changeSlug($this->site($request), $this->actor($request), (string) $request->input('slug'));

        return $this->ok(['site' => self::present($site)]);
    }

    /** 官网模板有自己的列表（/templates），这里不列；本企业正在用的那套要带上，页面要显示它的名字 */
    public function themes(Request $request, ThemeRegistry $themes): JsonResponse
    {
        $now = $this->sites->forCompany((int) $request->attributes->get('company_id'))?->theme;

        return $this->ok(['items' => array_values(array_filter($themes->catalog(), static fn (array $t): bool => ($t['template'] ?? false) !== true || $t['key'] === $now))]);
    }

    public function sections(SectionRegistry $sections): JsonResponse
    {
        return $this->ok(['items' => $sections->catalog()]);
    }

    public function overview(Request $request, VisitService $visits): JsonResponse
    {
        $site = $this->site($request);
        $s = $visits->summary($site, 7);

        return $this->ok(['site' => self::present($site), 'visits_7d' => ['pv' => $s['pv'], 'uv' => $s['uv']], 'leads_7d' => $s['leads']]);
    }

    public function stats(Request $request, VisitService $visits): JsonResponse
    {
        return $this->ok($visits->summary($this->site($request), (int) $request->query('days', 7)));
    }

    public static function present(Site $site): array
    {
        $v = $site->published_version_id !== null ? SiteVersion::query()->find($site->published_version_id) : null;

        return [
            'id' => $site->id,
            'slug' => $site->slug,
            'theme' => $site->theme,
            'status' => $site->status,
            'live' => $site->isLive(),
            'offline' => (bool) $site->offline,
            'offline_reason' => $site->offline_reason,
            'maintenance' => (bool) $site->maintenance,
            'review_status' => $site->review_status,
            'review_reason' => $site->review_reason,
            'revision' => (int) $site->revision,
            'published_version' => $v?->version,
            'published_at' => $site->published_at?->toIso8601String(),
            'built_by' => $site->built_by,
            'theme_source' => $site->theme_source,
            'url' => SiteUrls::forSite($site),
            'platform_url' => SiteUrls::publicUrl($site->slug),
            'primary_domain' => $own = \App\SiteDomain\Services\PrimaryDomain::of((int) $site->id),
            'custom_url' => $own !== null ? 'https://'.$own.'/' : null,
            'url_mode' => SiteUrls::mode(),
            'updated_at' => $site->updated_at?->toIso8601String(),
        ];
    }
}
