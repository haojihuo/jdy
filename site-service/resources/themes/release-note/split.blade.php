{{-- 发布 · 图文：一块圆角底色，图从边上伸出来一截 --}}
<section @class(['rn-split', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap"><div class="box">
    <div class="tx" data-rv>
      @if(($props['subtitle'] ?? '') !== '')<p class="st">{{ $props['subtitle'] }}</p>@endif
      @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
      <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
      @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
    </div>
    <div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $section['variant'] === 'full' ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => '(max-width:768px) 100vw, 720px', 'k_n' => 1])</div>
  </div></div>
</section>
