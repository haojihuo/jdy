<?php

namespace App\Site\Render;

/**
 * 访问地址（H1）：SITE_BASE_DOMAIN 有值 → https://<slug>.<域名>/；为空 → <SITE_PUBLIC_BASE>/site/<slug>/。
 */
final class SiteUrls
{
    public static function mode(): string
    {
        return (string) config('site.base_domain', '') !== '' ? 'host' : 'path';
    }

    public static function publicUrl(string $slug): string
    {
        $domain = (string) config('site.base_domain', '');
        if ($domain !== '') {
            return 'https://'.$slug.'.'.$domain.'/';
        }
        $base = rtrim((string) config('site.public_base', ''), '/');

        return $base.rtrim((string) config('site.path_prefix', '/site'), '/').'/'.$slug.'/';
    }

    /** 站点根下的相对路径（站内绝对地址，路径模式带 /site/<slug>） */
    public static function basePath(string $slug): string
    {
        return (string) config('site.base_domain', '') !== '' ? '/' : rtrim((string) config('site.path_prefix', '/site'), '/').'/'.$slug.'/';
    }

    public static function previewBase(string $token): string
    {
        return rtrim((string) config('site.preview_prefix', '/site-preview'), '/').'/'.$token.'/';
    }
}
