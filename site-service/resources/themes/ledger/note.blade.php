{{-- 账页 · 图文：三格，标题、正文、图，竖线分开 --}}
<section @class(['lg-note', 's-pad', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="box">
      <div class="hd" data-rv="fade">@if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])</div>
      <div class="rich" data-rv="fade">{!! $h->rich($props['body'] ?? '') !!}</div>
      <div class="k-pic" data-rv="img">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $section['variant'] === 'full' ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $section['variant'] === 'full' ? '(max-width:768px) 100vw, 1280px' : '(max-width:1100px) 100vw, 460px', 'k_n' => 1])</div>
    </div>
  </div>
</section>
