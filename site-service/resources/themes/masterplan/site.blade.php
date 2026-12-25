{{-- 总图 · 图文：大图铺开，文字板压在图的一角 --}}
<section @class(['mp-site', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="k-pic"><div class="mv" data-plx>@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => 'wide', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => '100vw', 'k_n' => 1])</div></div>
  <div class="wrap"><div class="tx" data-rv>
    @if(($props['subtitle'] ?? '') !== '')<p class="st">{{ $props['subtitle'] }}</p>@endif
    @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
    <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
  </div></div>
</section>
