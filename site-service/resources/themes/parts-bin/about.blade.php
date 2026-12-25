{{-- 零件柜 · 图文：一页说明书，图四角有套准线，正文分两栏 --}}
<section @class(['pb-man', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <figure data-rv="fade"><div class="k-pic pb-duo">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $section['variant'] === 'full' ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $section['variant'] === 'full' ? '(max-width:900px) 100vw, 1240px' : '(max-width:900px) 100vw, 480px'])</div></figure>
    <div class="tx" data-rv>
      @if(($props['subtitle'] ?? '') !== '')<p class="sb">{{ $props['subtitle'] }}</p>@endif
      @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
      <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
      @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
    </div>
  </div>
</section>
