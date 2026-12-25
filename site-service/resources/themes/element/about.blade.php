{{-- 元素 · 图文：照片格和文字格咬在一起，角上搭两块小色格 --}}
<section @class(['el-mix', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $section['variant'] === 'full' ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $section['variant'] === 'full' ? '100vw' : '(max-width:900px) 100vw, 720px'])</div>
  <div class="tx">
    <i data-rv="zoom" aria-hidden="true"></i><i data-rv="zoom" aria-hidden="true"></i>
    <div data-rv>
      @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
      @if(($props['subtitle'] ?? '') !== '')<p class="sb">{{ $props['subtitle'] }}</p>@endif
      <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
      @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
    </div>
  </div>
</section>
