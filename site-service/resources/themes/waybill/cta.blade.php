{{-- 运单 · 号召：回执联，沿撕线分成两半 --}}
@php $__pic = $h->img($props['background_image'] ?? null) !== null; @endphp
<section class="wb-cta">
  <div class="wrap">
    <div class="sp">
      <div class="tx"><h2>{{ $props['title'] ?? '' }}</h2>@if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif</div>
      <div class="rt">
        @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_alt' => '', 'k_sizes' => '(max-width:768px) 100vw, 420px'])</div>@else<div class="bc" aria-hidden="true"></div>@endif
        @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
      </div>
    </div>
  </div>
</section>
