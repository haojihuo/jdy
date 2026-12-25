<?php

namespace App\Http\Controllers;

use App\Site\Access\BindingGuard;
use App\Site\Access\SourceAccess;
use App\Site\Config\ConfigValidator;
use App\Site\Models\Site;
use App\Site\Publish\PublishFs;
use App\Site\Render\PreviewService;
use App\Site\Render\Renderer;
use App\Site\SiteService;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * 预览（S1-接口 §5）：企业端 POST preview → 令牌地址；浏览器 iframe 打开 /site-preview/<token>/<path>/（不经网关鉴权，靠令牌），
 * 回包带 CSP sandbox（不透明源，拿不到平台 cookie / localStorage）+ noindex。
 */
class PreviewController extends Controller
{
    public const CSP = "sandbox allow-scripts allow-popups; default-src 'self'; img-src 'self' https: data:; media-src 'self' https:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; connect-src 'none'; form-action 'none'; frame-ancestors 'self'";

    public function __construct(
        private readonly SiteService $sites,
        private readonly ConfigValidator $validator,
        private readonly PreviewService $previews,
        private readonly Renderer $renderer,
        private readonly SourceAccess $access,
    ) {}

    public function issue(Request $request): JsonResponse
    {
        $request->validate(['page' => 'sometimes|nullable|string|max:32', 'config' => 'sometimes|nullable|array']);
        $site = $this->site($request);
        $actor = $this->actor($request);
        $config = is_array($request->input('config'))
            ? $this->validator->validate((array) $request->input('config'), $this->sites->validateOptions($site, $actor))
            : $this->sites->config($site);
        [$config, $notices] = $this->viewerSources($site, $actor, $config);
        $t = $this->previews->issue($site, $config);
        $pageKey = (string) $request->input('page', 'home');
        $path = '';
        foreach ($config['pages'] as $p) {
            if ($p['key'] === $pageKey) {
                $path = $p['path'];
            }
        }

        return $this->ok(['url' => PreviewService::pageUrl($t['token'], $path), 'token' => $t['token'], 'expires_at' => $t['expires_at'], 'notices' => $notices]);
    }

    /**
     * 草稿和线上都还没有的来源（新选的表单、换的字段、放宽的筛选）：按看预览的人在表单里的权限取（XK）。
     * 已经在用的照旧。服务商 / 平台代客时没有企业表单的权限，这一块没有数据。
     *
     * @return array{0: array<string, mixed>, 1: list<array{page: string, section: string, message: string}>}
     */
    private function viewerSources(Site $site, SiteActor $actor, array $config): array
    {
        $used = array_merge(array_values(SourceAccess::sources($this->sites->config($site))), array_values(SourceAccess::sources(BindingGuard::live($site))));
        $notices = [];
        foreach ((array) $config['pages'] as $i => $p) {
            foreach ((array) $p['sections'] as $j => $s) {
                if (! is_array($s['source'] ?? null) || SourceAccess::coveredBy($used, $s['source'])) {
                    continue;
                }
                $uid = $actor->isTenant() ? $actor->userId : 0;
                $config['pages'][$i]['sections'][$j]['source']['viewer'] = $uid;
                try {
                    $a = $this->access->viewer((int) $site->company_id, $uid, (int) $site->owner_user_id, (int) $s['source']['system_id'], (int) $s['source']['column_id']);
                    $found = SourceAccess::strip($s['source'], $a['fields'])[1];
                    $hidden = array_values(array_unique(array_intersect_key($a['hidden'], array_flip((array) ($s['source']['map'] ?? [])))));
                    if ($hidden !== [] && $a['fields'] === null) {
                        $found[] = '「'.implode('」「', $hidden).'」在表单里设成了隐藏，不能放到官网上公开，保存时会被拒绝';
                    }
                    if ($a['headers'] !== []) {
                        $found[] = '预览里只有你自己看得到的记录。你只能看这张表单的部分数据，不能把它接到官网或放宽筛选（保存时会被拒绝）';
                    }
                } catch (SiteException $e) {
                    $found = [$actor->isTenant() ? $e->getMessage() : '新选的表单数据只有企业自己的管理员能看，这里不显示'];
                }
                foreach ($found as $m) {
                    $notices[] = ['page' => $p['key'], 'section' => $s['id'], 'message' => $m];
                }
            }
        }

        return [$config, $notices];
    }

    /** 企业端直接拿一页 HTML（S3 不想用 iframe 地址时；同样带 sandbox CSP） */
    public function html(Request $request): Response
    {
        $site = $this->site($request);
        $html = $this->renderer->renderPage($site, $this->sites->config($site), (string) $request->query('page', 'home'), ['mode' => 'preview', 'strict' => false]);

        return self::htmlResponse($html);
    }

    /** GET /site-preview/{token}/{path?} */
    public function serve(Request $request, string $token, string $path = ''): Response
    {
        $p = $this->previews->resolve($token);
        $site = match (true) {
            $p === null => null,
            $p['site_id'] > 0 => Site::query()->find($p['site_id']),
            // 还没开通、看 AI 方案（契约 74）：没有站点记录，用一个不落库的
            default => new Site(['company_id' => (int) ($p['company_id'] ?? 0), 'slug' => 'draft', 'public_key' => 'draft', 'theme' => (string) ($p['config']['theme'] ?? ''), 'settings' => [], 'status' => 'draft']),
        };
        if ($p === null || $site === null || $site->offline) {
            return self::htmlResponse(view('site.status', ['title' => '预览已过期', 'message' => '请回到编辑器重新点「预览」'])->render(), 404);
        }
        $path = trim($path, '/');
        // 素材 / 静态图（预览地址下相对路径 _media/、_assets/static/ 落到这里）
        if (preg_match('#(?:^|/)_media/([a-f0-9]{32}(?:-\d{2,4})?\.(?:jpg|png|webp|gif|pdf|docx?|xlsx?))$#', $path, $m) === 1) {
            $file = app(PublishFs::class)->mediaDir((int) $site->id).'/'.$m[1];

            return is_file($file) ? response()->file($file, ['Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]) : response('', 404);
        }
        if (preg_match('#(?:^|/)_assets/static/((?:themes|sections)/[a-z0-9][a-z0-9_-]{0,40}/[A-Za-z0-9_\-/]{1,160}\.(?:png|jpe?g|webp|gif|svg|woff2?|mp4|webm))$#', $path, $m) === 1 && ! str_contains($m[1], '..')) {
            [$kind, $name, $rest] = explode('/', $m[1], 3);
            $roots = $kind === 'themes' ? (array) config('site.theme_paths') : (array) config('site.section_paths');
            foreach ($roots as $root) {
                $file = realpath(rtrim((string) $root, '/').'/'.$name.'/static/'.$rest);
                $base = realpath(rtrim((string) $root, '/').'/'.$name.'/static');
                if ($file !== false && $base !== false && str_starts_with($file, $base.DIRECTORY_SEPARATOR) && is_file($file)) {
                    return response()->file($file, ['Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox"]);
                }
            }

            return response('', 404);
        }
        if (str_contains($path, '_assets/')) {
            return response('', 404);   // site.css / site.js：预览里样式已内联
        }
        $config = (array) $p['config'];
        $pageKey = null;
        foreach ((array) ($config['pages'] ?? []) as $pg) {
            if ($pg['path'] === $path) {
                $pageKey = $pg['key'];
            }
        }
        if ($pageKey === null) {
            return self::htmlResponse(view('site.status', ['title' => '页面不存在', 'message' => '这一页还没建，或者是详情页（发布后才生成）'])->render(), 404);
        }
        $key = 'site:preview:html:'.$token.':'.$pageKey;
        $html = Cache::remember($key, 30, fn () => $this->renderer->renderPage($site, $config, $pageKey, ['mode' => 'preview', 'strict' => false]));

        return self::htmlResponse($html);
    }

    public static function htmlResponse(string $html, int $status = 200): Response
    {
        return response($html, $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => self::CSP,
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
