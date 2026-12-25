{{-- 发布 · 号召：和首屏同一片渐变，右下角探出半个窗口 --}}
@php $__ph = $site['contact']['phone'] ?? ''; $__tel = $h->tel($__ph); @endphp
<section class="rn-cta">
  <div class="wrap">
    <div class="tx"><h2>{{ $props['title'] ?? '' }}</h2>@if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif
    <div class="ct">@include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])@if($__tel)<a class="num" href="{{ $__tel }}">{{ $__ph }}</a>@endif</div></div>
    <div class="win">@if($h->img($props['background_image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_n' => 1, 'k_sizes' => '(max-width:768px) 100vw, 640px'])</div>@else @include('themes::release-note._ui', ['ui_k' => 1])@endif</div>
  </div>
</section>
