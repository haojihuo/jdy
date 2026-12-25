{{-- 起伏 · 图文：一颗竖着的大药丸，标题压在上面 --}}
@php $__full = $section['variant'] === 'full'; @endphp
<section @class(['bp-tall', 's-pad', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="k-pic" data-rv="zoom">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $__full ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $__full ? '(max-width:1400px) 100vw, 1320px' : '(max-width:900px) 100vw, 480px'])</div>
    <div class="tx">
      @if(($props['title'] ?? '') !== '')<h2 data-rv="right">{{ $props['title'] }}</h2>@endif
      <div class="bd" data-rv>
        @if(($props['subtitle'] ?? '') !== '')<p class="sb">{{ $props['subtitle'] }}</p>@endif
        <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
        @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
      </div>
    </div>
  </div>
</section>
