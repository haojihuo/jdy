<?php

namespace App\SiteDelegate\Services;

use App\SiteDelegate\Models\DelegateGrant;

/**
 * 代建身份在 /api/v1/website/* 里能做什么（J5「只操作官网模块」再收一层）：默认拒绝，按第一段放行（config site_delegate.allow_segments），
 * 下面几条写死，不随配置放开：
 *   delegate/**               授权管理本身（不能给自己续期、改「允许直接发布」、看别家授权）→ 403
 *   unpublish                 撤回站点 → 403（客户自己的决定）
 *   site/slug                 改访问地址 → 403（客户的对外地址，改了旧地址只保留一个月）
 *   POST publish              允许直接发布 → 放行；否则转成「待客户确认」申请（返回 publish）
 *   POST versions/{v}/rollback 等同发布：允许直接发布才放行，否则 403
 *   ai/**                     扣客户 AI 点：默认 403（allow_ai 打开才放）
 *   POST sources/**           试读表单数据：403（数据来源只能企业自己选；写请求里的新来源由 SourceLock 拦）
 * 返回 ['allow'] / ['publish'] / ['deny', code, message]。$rel = website/ 之后的路径（已规整，无前后斜杠）。
 */
final class PathPolicy
{
    private const ALL = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /** @return array{0: string, 1?: string, 2?: string} */
    public static function decide(string $method, string $rel, DelegateGrant $grant): array
    {
        $method = strtoupper($method);
        if (! in_array($method, self::ALL, true)) {
            return ['deny', 'SITE_DELEGATE_SCOPE', '不支持的请求方式'];
        }
        $rel = trim((string) preg_replace('#/{2,}#', '/', $rel), '/');
        if ($rel === '' || str_contains($rel, '..') || str_contains($rel, '\\') || str_contains($rel, '%') || preg_match('/[\x00-\x1f\x7f]/', $rel) === 1) {
            return ['deny', 'SITE_DELEGATE_SCOPE', '代建授权不包含这个操作'];
        }
        $seg = explode('/', strtolower($rel));
        $first = $seg[0];

        if ($first === 'delegate' || $first === 'internal') {
            return ['deny', 'SITE_DELEGATE_SCOPE', '代建身份不能管理授权'];
        }
        if ($first === 'unpublish') {
            return ['deny', 'SITE_DELEGATE_SCOPE', '撤回站点只能由企业自己操作'];
        }
        if ($first === 'site' && ($seg[1] ?? '') === 'slug') {
            return ['deny', 'SITE_DELEGATE_SCOPE', '修改访问地址只能由企业自己操作'];
        }
        if ($first === 'sources' && $method !== 'GET') {
            return ['deny', 'SITE_DELEGATE_SOURCE_FORBIDDEN', '试读数据来源只能由企业自己操作（代建不能读企业表单数据）'];
        }
        if ($first === 'ai') {
            return (bool) config('site_delegate.allow_ai', false)
                ? ['allow']
                : ['deny', 'SITE_DELEGATE_SCOPE', 'AI 起稿 / 改写会扣企业的 AI 点，请企业在官网后台自己使用'];
        }

        $allowed = self::allowedMethods($first);
        if ($allowed === [] || ! in_array($method === 'HEAD' ? 'GET' : $method, $allowed, true)) {
            return ['deny', 'SITE_DELEGATE_SCOPE', '代建授权不包含这个操作'];
        }

        if ($first === 'publish' && $method === 'POST' && count($seg) === 1) {
            return $grant->allow_direct_publish ? ['allow'] : ['publish'];
        }
        if ($first === 'versions' && $method === 'POST' && ($seg[2] ?? '') === 'rollback') {
            return $grant->allow_direct_publish
                ? ['allow']
                : ['deny', 'SITE_DELEGATE_PUBLISH_NEEDS_CONFIRM', '企业没有允许服务商直接发布，回滚请联系企业操作'];
        }

        return ['allow'];
    }

    /** @return list<string> */
    private static function allowedMethods(string $first): array
    {
        $map = (array) config('site_delegate.allow_segments', []);
        foreach (array_filter(array_map('trim', explode(',', (string) config('site_delegate.extra_segments', '')))) as $item) {
            [$k, $m] = array_pad(explode(':', $item, 2), 2, 'GET');
            $k = strtolower(trim($k));
            if (preg_match('/^[a-z0-9][a-z0-9_-]{0,40}$/', $k) === 1 && ! in_array($k, ['delegate', 'internal', 'unpublish', 'ai'], true)) {
                $map[$k] = $m;
            }
        }
        $spec = $map[$first] ?? null;
        if ($spec === null) {
            return [];
        }
        if ($spec === '*') {
            return ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
        }

        return array_values(array_intersect(self::ALL, array_map('strtoupper', array_map('trim', explode('|', (string) $spec)))));
    }
}
