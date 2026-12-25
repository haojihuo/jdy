{{-- 准绳 · 图文：竖幅照片带尺寸线，旁边一根铅垂线随滚动落到标题上 --}}
<section @class(['pl-about', 's-pad', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <figure>
      <i class="dim" data-rv="fade" aria-hidden="true"></i>
      <div class="k-pic" data-rv="img">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $section['variant'] === 'full' ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $section['variant'] === 'full' ? '(max-width:900px) 100vw, 1100px' : '(max-width:900px) 100vw, 520px'])</div>
    </figure>
    <div class="rt">
      <div class="bob" data-prog aria-hidden="true"><i></i><svg viewBox="0 0 24 44"><path d="M9 0h6v7h5v9L12 44 4 16V7h5z"/></svg></div>
      <div class="tx" data-rv>
        @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
        @if(($props['subtitle'] ?? '') !== '')<p class="sb">{{ $props['subtitle'] }}</p>@endif
        <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
        @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
      </div>
    </div>
  </div>
</section>
