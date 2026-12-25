{{-- 日轨 · 图文：半边圆照片贴着屏幕边，像太阳从地平线升起 --}}
<section @class(['st-about', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="k-pic" data-rv="{{ $section['variant'] === 'right' ? 'right' : ($section['variant'] === 'full' ? 'zoom' : 'left') }}">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => 'wide', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $section['variant'] === 'full' ? '(max-width:900px) 100vw, 1320px' : '(max-width:900px) 100vw, 1300px'])</div>
  <div class="wrap"><div class="tx" data-rv>
    @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
    @if(($props['subtitle'] ?? '') !== '')<p class="sb">{{ $props['subtitle'] }}</p>@endif
    <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
  </div></div>
</section>
