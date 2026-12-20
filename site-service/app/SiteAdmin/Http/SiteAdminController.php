<?php

namespace App\SiteAdmin\Http;

use App\Site\Models\Site;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use App\SiteAdmin\Assist\AssistService;
use App\SiteAdmin\Library\LibraryReader;
use App\SiteAdmin\Sites\SiteDirectory;
use App\SiteAdmin\Status\StatusChanges;
use App\SiteAdmin\Support\AdminJson;
use App\SiteAdmin\Support\OpsStepUp;
use App\SiteAdmin\Support\SiteBridge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * 平台后台 · 企业官网（/api/v1/website-admin/*，中间件 site.platform：网关口令 + X-Platform-Admin: 1 + 平台企业）。
 * 细分权限点由网关 Jdy2OpsPerm 按路径判（config/jdy2_ops_perm.php），这里再做 L3 的 2FA 与双人规则（直连也绕不过）。
 */
final class SiteAdminController
{
    public function __construct(
        private readonly SiteDirectory $dir,
        private readonly StatusChanges $changes,
        private readonly AssistService $assist,
        private readonly LibraryReader $library,
        private readonly SiteBridge $bridge,
    ) {}

    public static function actor(Request $request): SiteActor
    {
        $a = SiteActor::fromRequest($request);
        if ($a->userId <= 0) {
            throw new SiteException(401, 'SITE_UNAUTHENTICATED', '缺少登录身份');
        }

        return new SiteActor('platform', $a->userId, $a->companyId, $a->staffId, null, $a->ip, $a->requestId);
    }

    // ---- 站点 ----

    public function overview(): JsonResponse
    {
        return AdminJson::ok($this->dir->overview());
    }

    public function sites(Request $request): JsonResponse
    {
        return AdminJson::ok($this->dir->list(
            is_string($request->query('q')) ? $request->query('q') : null,
            is_string($request->query('status')) ? $request->query('status') : null,
            (int) $request->query('page', 1),
            (int) $request->query('size', 20),
        ));
    }

    public function show(int $site): JsonResponse
    {
        return AdminJson::ok($this->dir->detail($this->site($site)));
    }

    /** 草稿预览（HTML；前端放进 sandbox="" 的 iframe srcdoc，不执行脚本） */
    public function preview(Request $request, int $site): Response
    {
        $s = $this->site($site);
        $page = is_string($request->query('page')) && $request->query('page') !== '' ? (string) $request->query('page') : 'home';
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,40}$/', $page) !== 1) {
            throw new SiteException(404, 'SITE_PAGE_NOT_FOUND', '页面不存在');
        }
        $html = $this->bridge->renderPreview($s, $this->bridge->draftConfig($s), $page);

        return self::html($html);
    }

    // ---- 下线 / 恢复（双审） ----

    public function submitStatus(Request $request, int $site): JsonResponse
    {
        $actor = self::actor($request);
        $v = OpsStepUp::verify($request, $actor->userId);

        return AdminJson::ok($this->changes->submit(
            $this->site($site),
            (string) $request->input('action', ''),
            (string) $request->input('reason', ''),
            $actor,
            AdminJson::userName($request),
            $v['staff_id'],
        ), 201);
    }

    public function statusChanges(Request $request): JsonResponse
    {
        $actor = self::actor($request);
        $status = in_array($request->query('status'), ['pending', 'history', 'all'], true) ? (string) $request->query('status') : 'pending';
        $sid = $request->query('site_id') ?? $request->query('subject_id');
        $siteId = is_scalar($sid) && (string) $sid !== '' ? (int) $sid : null;

        return AdminJson::ok($this->changes->list($status, (int) $request->query('limit', 50), $siteId, $actor->userId, $actor->staffId));
    }

    public function approveStatus(Request $request, int $change): JsonResponse
    {
        $actor = self::actor($request);
        $v = OpsStepUp::verify($request, $actor->userId);

        return AdminJson::ok($this->changes->approve($change, $actor, AdminJson::userName($request), $v['staff_id'] ?? $actor->staffId, (string) $request->input('note', '')));
    }

    public function rejectStatus(Request $request, int $change): JsonResponse
    {
        $actor = self::actor($request);
        $v = OpsStepUp::verify($request, $actor->userId);

        return AdminJson::ok($this->changes->reject($change, $actor, AdminJson::userName($request), $v['staff_id'] ?? $actor->staffId, (string) $request->input('reason', '')));
    }

    public function withdrawStatus(Request $request, int $change): JsonResponse
    {
        $actor = self::actor($request);

        return AdminJson::ok($this->changes->withdraw($change, $actor, $actor->staffId, (string) $request->input('reason', '')));
    }

    // ---- 代客调整 ----

    public function assistInfo(Request $request, int $site): JsonResponse
    {
        return AdminJson::ok($this->assist->info($this->site($site), self::actor($request)));
    }

    /** 读整份草稿也是看客户数据：要求客户给平台的有效官网授权 + 本次 2FA（FD7：平台员工入口 = 平台身份 + 2FA），记审计与访问记录 */
    public function assistConfig(Request $request, int $site): JsonResponse
    {
        $actor = self::actor($request);
        $s = $this->site($site);
        $g = $this->assist->requireGrant($s, $actor);
        try {
            $v = OpsStepUp::verify($request, $actor->userId);
        } catch (SiteException $e) {
            AssistService::logAccess($g, $actor, 'GET', 'admin/assist/config', $e->status, $e->errorCode);
            throw $e;
        }
        $actor = self::stepped($actor, $v);
        SiteAudit::record($actor, 'admin.assist.view', $s, ['grant_no' => $g['active']['grant_no'] ?? null], 'success', 2);
        AssistService::logAccess($g, $actor, 'GET', 'admin/assist/config', 200, null);

        return AdminJson::ok($this->assist->config($s));
    }

    public function assistSave(Request $request, int $site): JsonResponse
    {
        $actor = self::actor($request);
        $s = $this->site($site);
        $g = $this->assist->requireGrant($s, $actor);
        try {
            $v = OpsStepUp::verify($request, $actor->userId);
            $actor = self::stepped($actor, $v);
            $config = $request->input('config');
            if (! is_array($config) || array_is_list($config)) {
                throw new SiteException(422, 'SITE_INVALID', '配置必须是一个对象', ['errors' => [['path' => 'config', 'code' => 'type', 'message' => '配置必须是一个对象']]]);
            }
            $out = $this->assist->save($s, $config, (string) $request->input('reason', ''), (string) $request->input('base_hash', ''), $actor, AdminJson::userName($request));
        } catch (SiteException $e) {
            AssistService::logAccess($g, $actor, 'PUT', 'admin/assist/config', $e->status, $e->errorCode);
            throw $e;
        }
        AssistService::logAccess($g, $actor, 'PUT', 'admin/assist/config', 200, null);

        return AdminJson::ok($out);
    }

    /** @param  array{staff_id: ?int, via: string}  $v */
    private static function stepped(SiteActor $actor, array $v): SiteActor
    {
        return new SiteActor('platform', $actor->userId, $actor->companyId, $v['staff_id'] ?? $actor->staffId, null, $actor->ip, $actor->requestId);
    }

    // ---- 主题 / 区块 / 行业模板 ----

    public function themes(): JsonResponse
    {
        return AdminJson::ok(['items' => $this->library->themes()]);
    }

    public function sections(): JsonResponse
    {
        return AdminJson::ok(['items' => $this->library->sections()]);
    }

    public function section(string $type): JsonResponse
    {
        return AdminJson::ok($this->library->section($type));
    }

    public function libraryPreview(Request $request): Response
    {
        $type = (string) $request->query('section', '');
        $variant = (string) $request->query('variant', '');
        $theme = (string) $request->query('theme', '');
        $this->library->section($type); // 404 校验
        if ($variant === '' || ! $this->library->hasVariant($type, $variant)) {
            throw new SiteException(404, 'SECTION_VARIANT_NOT_FOUND', '没有这个变体');
        }
        if ($theme === '' || ! $this->library->hasTheme($theme)) {
            throw new SiteException(404, 'THEME_NOT_FOUND', '没有这个主题');
        }

        return self::html($this->bridge->renderSection($type, $variant, $theme, $this->library->fixtureProps($type)));
    }

    public function industries(): JsonResponse
    {
        return AdminJson::ok(['items' => $this->library->industries()]);
    }

    public function industry(string $code): JsonResponse
    {
        return AdminJson::ok($this->library->industry($code));
    }

    private function site(int $id): Site
    {
        $s = Site::query()->find($id);
        if ($s === null) {
            throw new SiteException(404, 'SITE_NOT_FOUND', '没有这个站点');
        }

        return $s;
    }

    /** 预览 HTML：前端只放进 sandbox iframe；这里再加 CSP 兜底（不跑脚本、不提交表单） */
    public static function html(string $html): Response
    {
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; img-src * data: blob:; style-src 'unsafe-inline' *; font-src * data:; frame-ancestors 'self'; form-action 'none'; base-uri 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }
}
