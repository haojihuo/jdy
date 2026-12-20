{{-- 子页面模板 · 单页（公司介绍、联系我们等）= 页头横幅 + 若干区块。
     传入：$page、$crumbs、$body（渲染器按页面配置渲染好的区块 HTML，可信） --}}
@include('site-pages::_banner')
<div class="s-single">
{!! $body ?? '' !!}
</div>
