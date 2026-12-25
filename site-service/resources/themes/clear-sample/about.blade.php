{{-- 清样 · 图文：报告正文页，标题横贯，正文一侧带行距刻度，照片像附页贴在旁边 --}}
<section @class(['cs-page', 's-pad', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="hd" data-rv>@if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif @if(($props['subtitle'] ?? '') !== '')<p>{{ $props['subtitle'] }}</p>@endif</div>
    <figure data-rv="img" class="k-pic">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $section['variant'] === 'full' ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $section['variant'] === 'full' ? '(max-width:900px) 100vw, 1200px' : '(max-width:900px) 100vw, 460px'])</figure>
    <div class="tx" data-rv>
      <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
      @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
    </div>
  </div>
</section>
