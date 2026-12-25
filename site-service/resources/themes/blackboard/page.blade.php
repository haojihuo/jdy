{{-- 板书 · 图文：摊开的练习本，左页贴照片，右页横线格上写字 --}}
<section @class(['bb-page', 's-pad', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="sheet">
      <div class="l"><div class="ph"><div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $section['variant'] === 'full' ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $section['variant'] === 'full' ? '(max-width:768px) 100vw, 1200px' : '(max-width:900px) 100vw, 560px', 'k_n' => 1])</div></div></div>
      <div class="tx">
        @if(($props['subtitle'] ?? '') !== '')<p class="st">{{ $props['subtitle'] }}</p>@endif
        @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
        <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
        @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
      </div>
    </div>
  </div>
</section>
