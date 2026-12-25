{{-- 零件柜 · 号召：一张待填的询价单，沿虚线撕下 --}}
@php $__pic = $h->img($props['background_image'] ?? null) !== null; @endphp
<section class="pb-cta">
  <div class="wrap">
    <div class="bx" data-rv>
      <div class="tx">
        <h2>{{ $props['title'] ?? '' }}</h2>
        @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif
        @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
      </div>
      @if($__pic)<div class="k-pic pb-duo">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_alt' => '', 'k_sizes' => '(max-width:768px) 88vw, 440px'])</div>
      @else<svg class="fm" viewBox="0 0 320 200" aria-hidden="true"><path d="M1 1h318v198H1zM1 41h318M1 81h318M1 121h318M1 161h318M60 1v198M210 1v198M262 1v198"/><path class="w" d="M74 63q14-12 24 0t26-2 22 3M74 103q18-10 34-1t38 0M222 63h22M222 103h16M18 63l6-6v14M17 99q8-6 10 1t-10 12h11"/></svg>@endif
    </div>
  </div>
</section>
