<?php

namespace App\Http\Controllers;

use App\Site\Catalog\SectionRegistry;
use App\Site\Content\ContentReader;
use App\Site\Leads\LeadService;
use App\Site\Models\Site;
use App\Site\Models\SiteVersion;
use App\Site\Render\SiteUrls;
use App\Site\Stats\VisitService;
use App\Site\Support\SiteException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * 公开接口（不登录；S1-接口 §5）：留言、访问统计、加载更多、nginx 兜底。
 * 站点只按 public_key（20 位随机）或 slug 找；只认「公开可见」的站点。
 */
class PublicController extends Controller
{
    public function lead(Request $request, string $key, LeadService $leads): Response
    {
        $site = $this->liveSite($key);
        $input = [
            'page' => $request->input('page'),
            'section' => $request->input('section'),
            'fields' => $request->input('fields'),
            'hp' => $request->input('hp', $request->input('website', '')),
            't' => $request->input('t'),
        ];
        $plain = ! $request->expectsJson() && ! $request->isJson();
        try {
            $r = $leads->submit($site, $input, (string) $request->ip());
        } catch (SiteException $e) {
            if (! $plain) {
                throw $e;   // 有脚本：{code, message, data}，422 带逐项 errors，424 = 没写进表单
            }
            // 没脚本时浏览器普通 POST：失败也回一个看得懂的页，不给访客看 JSON
            $msg = $e->status === 422 ? $e->getMessage().'，请返回修改后再提交。' : $e->getMessage();

            return response(view('site.status', ['title' => '提交没成功', 'message' => $msg])->render(), $e->status, ['Content-Type' => 'text/html; charset=utf-8']);
        }
        if ($plain) {
            // 没脚本时浏览器普通 POST：回一个简单页
            return response(view('site.status', ['title' => '提交成功', 'message' => '我们会尽快与您联系。'])->render(), 200, ['Content-Type' => 'text/html; charset=utf-8']);
        }

        return $this->ok(['status' => $r['status'] === 'spam' ? 'ok' : $r['status']]);
    }

    public function visit(Request $request, string $key, VisitService $visits): Response
    {
        $site = Site::query()->where('public_key', $key)->first();
        if ($site !== null && $site->isLive()) {
            $p = $request->input('p');
            if (! is_string($p)) {
                $raw = json_decode((string) $request->getContent(), true);
                $p = is_array($raw) && is_string($raw['p'] ?? null) ? $raw['p'] : 'home';
            }
            $visits->hit($site, $p, (string) $request->ip());
        }

        return response('', 204);
    }

    public function items(Request $request, string $key, ContentReader $reader, SectionRegistry $sections): JsonResponse
    {
        $site = $this->liveSite($key);
        $pageKey = (string) $request->query('page', '');
        $sid = (string) $request->query('section', '');
        $n = max(2, min(50, (int) $request->query('n', 2)));
        $config = $this->liveConfig($site);
        $sec = null;
        foreach ((array) ($config['pages'] ?? []) as $p) {
            if ($p['key'] === $pageKey && ($p['visible'] ?? true)) {
                foreach ($p['sections'] as $s) {
                    if ($s['id'] === $sid && ($s['visible'] ?? true) && isset($s['source'])) {
                        $sec = $s;
                    }
                }
            }
        }
        $def = $sec !== null ? $sections->get($sec['type']) : null;
        if ($sec === null || $def === null || ! $def['collection']) {
            throw new SiteException(404, 'NOT_FOUND', '没有这个区块');
        }
        $slots = array_filter($def['slots'], fn ($s) => $s['type'] !== 'richtext');
        $r = $reader->read($site, $sec['source'], $slots, $n, max(1, min(50, (int) ($sec['source']['limit'] ?? 6))));

        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $r + ['next' => count($r['items']) > 0 ? $n + 1 : null]], 200, ['Cache-Control' => 'public, max-age=60'], JSON_UNESCAPED_UNICODE);
    }

    /** nginx @site_fallback：GET /site-api/v1/fallback?slug=&path= */
    public function fallback(Request $request): Response
    {
        $slug = strtolower((string) $request->query('slug', ''));
        $path = (string) $request->query('path', '');
        if (preg_match('/^[a-z0-9-]{3,32}$/', $slug) !== 1) {
            return $this->status(404, '页面不存在', '您访问的网站或页面不存在。');
        }
        $site = Site::query()->where('slug', $slug)->first();
        if ($site === null) {
            $hist = DB::table('site_slug_history')->where('slug', $slug)->where('redirect_until', '>', now())->first();
            $to = $hist !== null ? Site::query()->find($hist->site_id) : null;
            if ($to !== null && $to->isLive()) {
                $rest = preg_match('#^[A-Za-z0-9_\-/.]{0,200}$#', $path) === 1 && ! str_contains($path, '..') ? ltrim($path, '/') : '';

                return redirect()->away(SiteUrls::publicUrl($to->slug).$rest, 301);
            }

            return $this->status(404, '页面不存在', '您访问的网站或页面不存在。');
        }
        if ($site->offline) {
            return $this->status(404, '网站已关闭', '该网站暂时无法访问。');
        }
        if ($site->maintenance) {
            return $this->status(503, '网站维护中', '网站正在维护，请稍后再来。', ['Retry-After' => '3600']);
        }
        if ($site->status !== 'published') {
            return $this->status(404, '网站未发布', '该网站还没有发布。');
        }

        return $this->status(404, '页面不存在', '您访问的页面不存在，可以回到首页看看。');
    }

    private function status(int $code, string $title, string $message, array $headers = []): Response
    {
        return response(view('site.status', ['title' => $title, 'message' => $message])->render(), $code, $headers + [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'",
        ]);
    }

    private function liveSite(string $key): Site
    {
        $site = preg_match('/^[a-z0-9]{20}$/', $key) === 1 ? Site::query()->where('public_key', $key)->first() : null;
        if ($site === null || ! $site->isLive()) {
            throw new SiteException(404, 'NOT_FOUND', '站点不存在');
        }

        return $site;
    }

    private function liveConfig(Site $site): array
    {
        $v = $site->published_version_id !== null ? SiteVersion::query()->find($site->published_version_id) : null;

        return $v !== null ? (array) $v->config : [];
    }
}
