{{-- 窗景 · 图文：照片贴着页边，一角是半拱 --}}
@php $__full = $section['variant'] === 'full'; @endphp
<section @class(['aw-wall', 's-pad', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="k-pic" data-rv="fade"><div class="in" data-plx>@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $__full ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $__full ? '100vw' : '(max-width:900px) 100vw, 50vw'])</div></div>
  <div class="tx">
    @if(($props['title'] ?? '') !== '')<h2 data-rv>{{ $props['title'] }}</h2>@endif
    @if(($props['subtitle'] ?? '') !== '')<p class="sb" data-rv>{{ $props['subtitle'] }}</p>@endif
    <div class="rich" data-rv>{!! $h->rich($props['body'] ?? '') !!}</div>
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
  </div>
</section>
