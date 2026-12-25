{{-- 长桌 · 号召：朱红底，一句大字，图在右边 --}}
@php $__im = $h->img($props['background_image'] ?? null) !== null; @endphp
<section @class(['lt-call', 'im' => $__im])>
  <div class="tx">
    <h2 data-rv>{{ $props['title'] ?? '' }}</h2>
    @if(($props['subtitle'] ?? '') !== '')<p data-rv>{{ $props['subtitle'] }}</p>@endif
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
  </div>
  @if($__im)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_alt' => '', 'k_sizes' => '(max-width:900px) 100vw, 45vw'])</div>@endif
</section>
