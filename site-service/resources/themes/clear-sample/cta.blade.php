{{-- 清样 · 号召：一支平放的试管，随滚动慢慢注满 --}}
@php $__pic = $h->img($props['background_image'] ?? null) !== null; @endphp
<section class="cs-cta">
  <div class="wrap">
    <div @class(['tb', 'pic' => $__pic]) data-prog>
      <i aria-hidden="true"></i>
      <div class="tx"><h2>{{ $props['title'] ?? '' }}</h2>@if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif
      @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])</div>
      @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_alt' => '', 'k_sizes' => '(max-width:768px) 60vw, 380px'])</div>@endif
    </div>
  </div>
</section>
