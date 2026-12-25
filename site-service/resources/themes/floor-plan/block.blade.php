{{-- 户型 · 号召：一张蓝图，右下角是图签 --}}
@php $__im = $h->img($props['background_image'] ?? null) !== null; @endphp
<section @class(['fp-block', 'im' => $__im])>
  <div class="wrap">
    <div class="tx"><h2 data-rv>{{ $props['title'] ?? '' }}</h2>@if(($props['subtitle'] ?? '') !== '')<p data-rv>{{ $props['subtitle'] }}</p>@endif
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])</div>
    @if($__im)<div class="k-pic" data-rv="img">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_alt' => '', 'k_sizes' => '(max-width:900px) 100vw, 40vw'])</div>@endif
  </div>
</section>
