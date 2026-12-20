<?php

namespace App\SiteMarket\Http;

use App\SiteMarket\Catalog\Ownership;
use App\SiteMarket\Market\LicenseBook;
use App\SiteMarket\Support\SiteCore;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * J4：编辑器侧的授权闸门（挂在 S1 的 site.tenant 组末尾，SiteMarketServiceProvider::boot 推入；不改 S1 文件）。
 *
 *   GET  /api/v1/website/catalog/sections          「添加区块」列表：官方免费照常；需要授权的服务商区块——
 *                                                 授权可用 → 保留并带 market_license{state, expires_at, usable:true}；
 *                                                 授权不可用但草稿里正在用 → 保留并标 usable:false（前端显示「授权已过期」）；
 *                                                 其余（没买 / 已过期且没在用）→ 不显示。
 *   POST /api/v1/website/pages/{key}/sections      新增需要授权的区块而授权不可用 → 403 SITE_MARKET_LICENSE_REQUIRED（带 product_code）。
 *
 * 授权按键匹配 Q1 site-licenses（每个过审版本的 installed_key 各一行），Q1 没这个键时由 KitKeyMap 用 Q2 已安装键 → 市场商品兜底。
 * 发布时还有 LicensePublishGuard 再拦一道。出错不放行（fail-closed 由 LicenseBook 负责）。
 */
class EditorGate
{
    public function __construct(private readonly LicenseBook $licenses, private readonly Ownership $ownership, private readonly SiteCore $core) {}

    public function handle(Request $request, Closure $next): Response
    {
        $path = trim($request->path(), '/');
        $cid = (int) $request->attributes->get('company_id', 0);
        if ($cid > 0 && $request->isMethod('POST') && preg_match('#^api/v1/website/pages/[a-z][a-z0-9-]{0,31}/sections$#', $path) === 1) {
            $type = (string) $request->input('type', '');
            if ($type !== '' && $this->ownership->requiresLicense('section', $type)) {
                $c = $this->licenses->check($cid, 'section', $type);
                if (! $c['ok']) {
                    return response()->json(['code' => 'SITE_MARKET_LICENSE_REQUIRED', 'message' => '这个区块需要先在市场购买或领取，授权有效后才能添加',
                        'data' => ['kind' => 'section', 'key' => $type, 'state' => $c['state'], 'product_code' => $c['product_code']]], 403);
                }
            }
        }

        $response = $next($request);

        if ($cid > 0 && $request->isMethod('GET') && $path === 'api/v1/website/catalog/sections' && $response instanceof JsonResponse && $response->getStatusCode() === 200) {
            $body = $response->getData(true);
            if (is_array($body) && is_array($body['data']['items'] ?? null)) {
                $body['data']['items'] = $this->filter($cid, $body['data']['items']);
                $response->setData($body);
            }
        }

        return $response;
    }

    /** @param  list<mixed>  $items  @return list<mixed> */
    public function filter(int $cid, array $items): array
    {
        $used = null;
        $out = [];
        foreach ($items as $s) {
            $type = is_array($s) ? (string) ($s['type'] ?? $s['key'] ?? '') : '';
            if ($type === '' || ! $this->ownership->requiresLicense('section', $type)) {
                $out[] = $s;

                continue;
            }
            $c = $this->licenses->check($cid, 'section', $type);
            if (! $c['ok']) {
                $used ??= $this->usedTypes($cid);
                if (! in_array($type, $used, true)) {
                    continue;
                }
            }
            $s['market_license'] = ['state' => $c['state'], 'expires_at' => $c['expires_at'], 'usable' => $c['ok'], 'product_code' => $c['product_code']];
            $out[] = $s;
        }

        return array_values($out);
    }

    /** @return list<string> */
    private function usedTypes(int $cid): array
    {
        try {
            $site = $this->core->siteOf($cid);

            return $site !== null ? SiteCore::usedSectionTypes($this->core->draftConfig($site)) : [];
        } catch (Throwable) {
            return [];
        }
    }
}
