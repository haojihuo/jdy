{{-- 胶片 · 图文：奶白底，一张洗出来的照片，微微歪着 --}}
@php $__full = $section['variant'] === 'full'; @endphp
<section class="fs-print s-pad v-{{ $section['variant'] }}">
  <div class="wrap">
    <div class="ph" data-rv="zoom"><div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => 'wide', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $__full ? '(max-width:1400px) 100vw, 1320px' : '(max-width:900px) 100vw, 56vw'])</div>@if(($props['image_alt'] ?? '') !== '')<p>{{ $props['image_alt'] }}</p>@endif</div>
    <div class="tx">
      @if(($props['title'] ?? '') !== '')<h2 data-rv>{{ $props['title'] }}</h2>@endif
      <div data-rv>
        @if(($props['subtitle'] ?? '') !== '')<p class="sb">{{ $props['subtitle'] }}</p>@endif
        <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
        @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
      </div>
    </div>
  </div>
</section>
