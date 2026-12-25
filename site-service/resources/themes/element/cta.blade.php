{{-- 元素 · 号召：芥黄大格配一片随滚动点亮的小格 --}}
@php $__pic = $h->img($props['background_image'] ?? null) !== null; @endphp
<section class="el-cta" data-prog>
  <div class="tx"><h2>{{ $props['title'] ?? '' }}</h2>@if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif
  @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])</div>
  <div @class(['mo', 'pic' => $__pic]) aria-hidden="true">@if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_kind' => 'wide', 'k_alt' => '', 'k_sizes' => '(max-width:768px) 100vw, 900px'])</div>@endif @for($__j = 0; $__j < 12; $__j++)<i style="--j:{{ ($__j * 5) % 12 }}"></i>@endfor</div>
</section>
