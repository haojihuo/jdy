{{-- 进站 · 号召：整块亮红，中间一条流动的车道线 --}}
@php $__pic = $h->img($props['background_image'] ?? null) !== null; @endphp
<section @class(['ps-cta', 'pic' => $__pic])>
  @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_kind' => 'wide', 'k_alt' => '', 'k_sizes' => '(max-width:768px) 100vw, 1000px'])</div>@endif
  <div class="wrap">
    <h2 data-rv="left">{{ $props['title'] ?? '' }}</h2>
    <i class="ld" aria-hidden="true"></i>
    <div class="ft">@if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])</div>
  </div>
</section>
