{{-- S1 兜底骨架：主题没有 layout.blade.php 时用（这时 $head_extra = 整段 head）。变量见 S1-接口 §4.2 --}}
<!DOCTYPE html>
<html lang="zh-CN">
<head>{!! $head_extra !!}</head>
<body class="site theme-{{ $theme['key'] }} page-{{ $page['key'] }}">
{!! $header !!}
<main class="site-main">{!! $content !!}</main>
{!! $footer !!}
@if (($site['info']['icp'] ?? '') !== '' && $footer === '')
<footer class="site-wrap site-fallback-footer"><a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener noreferrer">{{ $site['info']['icp'] }}</a></footer>
@endif
</body>
</html>
