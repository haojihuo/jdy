{{-- 钢脊 · 图文：图片顶到屏幕边，文字块压住图片一角 --}}
<section @class(['sr-about', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="k-pic" data-rv="img">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $section['variant'] === 'full' ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $section['variant'] === 'full' ? '100vw' : '(max-width:900px) 100vw, 56vw'])</div>
  <div class="tx" data-rv>
    @if(($props['subtitle'] ?? '') !== '')<small>{{ $props['subtitle'] }}</small>@endif
    @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
    <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
  </div>
</section>
