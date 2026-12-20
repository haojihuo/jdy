{{-- 主题骨架：稳重蓝 steady-blue
     渲染器传入：$site $page $theme $h，$css（主题 css 列表 + 本页用到的区块 style.css，渲染器拼好），
     $header（导航区块 HTML）、$content（正文区块 HTML）、$footer（页脚区块 HTML），可选 $canonical、$head_extra（渲染器生成的可信片段，如白名单统计代码） --}}
@php
  $__seo = $page['seo'] ?? [];
  $__isHome = ($page['key'] ?? '') === 'home';
  $__title = ($__seo['title'] ?? '') !== '' ? $__seo['title']
      : ($__isHome ? (($site['seo']['title'] ?? '') !== '' ? $site['seo']['title'] : ($site['name'] ?? ''))
                   : trim(($page['title'] ?? '') . ' - ' . ($site['name'] ?? ''), ' -'));
  $__desc = ($__seo['description'] ?? '') !== '' ? $__seo['description'] : ($site['seo']['description'] ?? '');
  $__kw = ($__seo['keywords'] ?? '') !== '' ? $__seo['keywords'] : ($site['seo']['keywords'] ?? '');
  // 品牌色/字体覆盖：只接受 #RRGGBB 与固定字体枚举，校验后才拼进 <style>
  $__ov = [];
  $__p = $site['brand']['primary'] ?? null; $__a = $site['brand']['accent'] ?? null; $__f = $site['brand']['font'] ?? null;
  if (is_string($__p) && preg_match('/^#[0-9a-fA-F]{6}$/', $__p)) { $__ov[] = '--p:' . $__p; $__ov[] = '--pd:color-mix(in srgb,' . $__p . ' 62%,#000)'; }
  if (is_string($__a) && preg_match('/^#[0-9a-fA-F]{6}$/', $__a)) { $__ov[] = '--a:' . $__a; }
  if ($__f === 'serif') { $__ov[] = '--hf:"Songti SC","STSong","Noto Serif SC","SimSun",serif'; }
  if ($__f === 'sans') { $__ov[] = '--hf:-apple-system,"PingFang SC","Microsoft YaHei",sans-serif'; }
  $__fav = $h->img($site['brand']['favicon'] ?? null);
@endphp
<!DOCTYPE html>
<html lang="{{ ($site['lang'] ?? '') === 'en' ? 'en' : 'zh-CN' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $__title }}</title>
@if($__desc !== '')<meta name="description" content="{{ $__desc }}">@endif
@if($__kw !== '')<meta name="keywords" content="{{ $__kw }}">@endif
@if(!empty($canonical))<link rel="canonical" href="{{ $canonical }}">@endif
<meta property="og:type" content="website">
<meta property="og:title" content="{{ $__title }}">
@if($__desc !== '')<meta property="og:description" content="{{ $__desc }}">@endif
<meta property="og:site_name" content="{{ $site['name'] ?? '' }}">
<meta name="theme-color" content="#1F5FBF">
<meta name="format-detection" content="telephone=no">
@if($__fav)<link rel="icon" href="{{ $__fav['src'] }}">@else<link rel="icon" href="data:,">@endif
<style>{!! $css !!}</style>
@if($__ov)<style>:root{ {!! implode(";", $__ov) !!} }</style>@endif
{!! $head_extra ?? '' !!}
</head>
<body class="t-steady-blue page-{{ $page['key'] ?? 'page' }}">
<a class="skip-link" href="#main">跳到正文</a>
{!! $header ?? '' !!}
<main id="main">
{!! $content ?? '' !!}
</main>
{!! $footer ?? '' !!}
@include('themes::_base.script')
</body>
</html>
