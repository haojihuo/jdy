{{-- 守夜 · 图文：画面带取景框四角 --}}
<section @class(['nw-feat', 's-pad', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="nw-frame" data-rv><div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $section['variant'] === 'full' ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $section['variant'] === 'full' ? '(max-width:1240px) 100vw, 1160px' : '(max-width:900px) 100vw, 560px'])</div></div>
    <div class="tx" data-rv>
      @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
      @if(($props['subtitle'] ?? '') !== '')<p class="sb">{{ $props['subtitle'] }}</p>@endif
      <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
      @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
    </div>
  </div>
</section>
