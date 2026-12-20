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
use Illuminate\Support\Facades\DB;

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

        // 死链只告警（E09 P1-1），单独给出来，不算进 ok
        return $this->ok(['ok' => $errors === [], 'errors' => $errors, 'warnings' => $validator->deadLinks((array) $request->input('config'))]);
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

    public function themes(ThemeRegistry $themes): JsonResponse
    {
        return $this->ok(['items' => $themes->catalog()]);
    }

    public function sections(SectionRegistry $sections): JsonResponse
    {
        return $this->ok(['items' => $sections->catalog()]);
    }

    public function overview(Request $request, VisitService $visits): JsonResponse
    {
        $site = $this->site($request);
        $s = $visits->summary($site, 7);

        // E09 P1-2：概览页要每日明细（柱状图）和累计留言；visits_7d 保持 {pv, uv} 对象（老调用方 / 测试按此读）
        $leadsTotal = DB::table('site_leads_log')->where('site_id', $site->id)->whereIn('status', ['ok', 'pending'])->count();

        return $this->ok([
            'site' => self::present($site),
            'visits_7d' => ['pv' => $s['pv'], 'uv' => $s['uv']],
            'visits' => $s['days'],
            'leads_7d' => $s['leads'],
            'leads_total' => $leadsTotal,
        ]);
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
            'url' => SiteUrls::publicUrl($site->slug),
            'url_mode' => SiteUrls::mode(),
            'updated_at' => $site->updated_at?->toIso8601String(),
        ];
    }
}
