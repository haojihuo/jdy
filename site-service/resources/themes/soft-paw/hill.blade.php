{{-- 圆乎乎 · 号召：一座圆圆的小山坡 --}}
@php $__im = $h->img($props['background_image'] ?? null) !== null; @endphp
<section class="sp-hill">
  <div class="hl">
    @if($__im)<div class="k-pic" data-rv="zoom">@include('themes::_kit._img', ['k_src' => $props['background_image'], 'k_alt' => '', 'k_sizes' => '260px'])</div>@endif
    <h2 data-rv>{{ $props['title'] ?? '' }}</h2>
    @if(($props['subtitle'] ?? '') !== '')<p data-rv>{{ $props['subtitle'] }}</p>@endif
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
  </div>
</section>
