{{-- 日轨 · 号召：深绿大地上升起一轮太阳，太阳里是照片 --}}
@php $__pic = $h->img($props['background_image'] ?? null) !== null; @endphp
<section class="st-cta" data-prog>
  <div class="wrap"><div class="tx">
    <h2>{{ $props['title'] ?? '' }}</h2>
    @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
  </div></div>
  <div class="sun" aria-hidden="true">@if($__pic)@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_kind' => 'wide', 'k_alt' => '', 'k_sizes' => '(max-width:768px) 100vw, 1200px'])@endif</div>
</section>
