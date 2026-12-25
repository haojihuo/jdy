<?php

namespace App\SiteTemplate\Http;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PreviewController;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Models\Site;
use App\Site\Render\PreviewService;
use App\Site\SiteService;
use App\Site\Support\SiteException;
use App\SiteAi\Draft\DraftStore;
use App\SiteTemplate\DemoSite;
use App\SiteTemplate\TemplateCatalog;
use App\SiteTemplate\TemplateStarter;
use App\SiteTemplate\TemplateSwitcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** 官网模板（契约 74 §7）。站点只按网关给的企业号取，请求里不收站点号、企业号 */
class TemplateController extends Controller
{
    public function __construct(
        private readonly SiteService $sites,
        private readonly TemplateCatalog $catalog,
        private readonly TemplateSwitcher $switcher,
        private readonly PreviewService $previews,
        private readonly ThemeRegistry $themes,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->ok($this->state($this->sites->forCompany((int) $request->attributes->get('company_id'))));
    }

    /** 用我的内容看这套模板：看的是已保存的草稿，不收请求里的配置 */
    public function preview(Request $request, string $key): JsonResponse
    {
        $request->validate(['colors' => ['sometimes', Rule::in(['template', 'mine'])]]);
        $site = $this->site($request);
        $p = $this->switcher->plan($this->sites->config($site), $key, (string) $request->input('colors', 'template'));
        $t = $this->previews->issue($site, $p['config']);

        return $this->ok(['url' => PreviewService::pageUrl($t['token'], ''), 'expires_at' => $t['expires_at'], 'changes' => $p['changes'],
            'keeps' => ['文字和图片', '页面和栏目', '表单和留言', '网址和联系方式'], 'revision' => (int) $site->revision]);
    }

    public function use(Request $request, string $key): JsonResponse
    {
        $request->validate(['colors' => ['sometimes', Rule::in(['template', 'mine'])], 'revision' => 'sometimes|nullable|integer']);

        return $this->ok($this->state($this->switcher->use($this->site($request), $this->actor($request), $key, (string) $request->input('colors', 'template'), $this->revision($request))));
    }

    public function undo(Request $request): JsonResponse
    {
        $request->validate(['revision' => 'sometimes|nullable|integer']);

        return $this->ok($this->state($this->switcher->undo($this->site($request), $this->actor($request), $this->revision($request))));
    }

    /** 没有官网时，用一套现成模板开通（带示例内容） */
    public function start(Request $request, TemplateStarter $starter, string $key): JsonResponse
    {
        $request->validate(['name' => 'required|string|max:40', 'slug' => 'sometimes|nullable|string|max:40']);
        $site = $starter->start($this->actor($request), (int) $request->attributes->get('company_id'), $key, trim((string) $request->input('name')), $request->input('slug'));

        return $this->ok($this->state($site), 201);
    }

    /** AI 方案的真实预览：方案从本企业的起稿结果里取，不收请求里的配置 */
    public function draftPreview(Request $request, DraftStore $drafts, TemplateStarter $starter): JsonResponse
    {
        $request->validate(['draft_id' => 'required|string|size:32', 'plan' => 'required|string|max:32']);
        $companyId = (int) $request->attributes->get('company_id');
        $state = $drafts->get($companyId, (string) $request->input('draft_id'));
        $config = null;
        foreach ((array) ($state['plans'] ?? []) as $p) {
            if ((string) ($p['key'] ?? '') === (string) $request->input('plan') && is_array($p['config'] ?? null)) {
                $config = $p['config'];
            }
        }
        if ($config === null) {
            throw new SiteException(404, 'SITE_AI_DRAFT_NOT_FOUND', '起稿结果已过期或不存在，请重新生成');
        }
        $site = new Site(['company_id' => $companyId, 'slug' => 'draft', 'public_key' => 'draft', 'theme' => (string) ($config['theme'] ?? ''), 'settings' => [], 'status' => 'draft']);
        $t = $this->previews->issue($site, $starter->complete($config));

        return $this->ok(['url' => PreviewService::pageUrl($t['token'], ''), 'expires_at' => $t['expires_at']]);
    }

    /** GET /site-preview/tpl/{key}/{path?}：模板的示例网页，公开，只有平台自己写的内容 */
    public function demo(DemoSite $demo, string $key, string $path = ''): Response
    {
        try {
            $this->catalog->find($key);
            $path = trim($path, '/');
            if (preg_match('/^[a-z0-9-]{0,48}$/', $path) !== 1) {
                throw SiteException::notFound('页面不存在');
            }
            $html = Cache::remember('site:tpl:demo:'.$key.':'.$path.':'.$this->catalog->fingerprint($key), 600, fn () => $demo->page($key, $path, $this->catalog->demoOf($key)));

            return PreviewController::htmlResponse($html);
        } catch (SiteException $e) {
            if ($e->status !== 404) {
                throw $e;
            }

            return PreviewController::htmlResponse(view('site.status', ['title' => '页面不存在', 'message' => '模板可能已经下架'])->render(), 404);
        }
    }

    /** @return array<string, mixed> */
    private function state(?Site $site): array
    {
        $row = $site !== null ? $this->switcher->last($site) : null;

        return [
            'items' => $this->catalog->items(),
            'current' => $site?->theme,
            'current_name' => $site !== null ? (string) ($this->themes->get((string) $site->theme)['name'] ?? $site->theme) : null,
            'undo' => $row !== null ? ['key' => $row->from_theme, 'name' => (string) ($this->themes->get((string) $row->from_theme)['name'] ?? $row->from_theme),
                'switched_at' => \Illuminate\Support\Carbon::parse($row->created_at)->toIso8601String()] : null,
            'revision' => $site !== null ? (int) $site->revision : null,
        ];
    }
}
