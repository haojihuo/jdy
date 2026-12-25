{{-- 晨诊 · 图文：照片切一个大圆角 --}}
<section @class(['mc-about', 's-pad', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="k-pic" data-rv="img">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $section['variant'] === 'full' ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $section['variant'] === 'full' ? '(max-width:768px) 100vw, 1200px' : '(max-width:900px) 100vw, 620px'])</div>
    <div class="tx" data-rv>
      @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
      @if(($props['subtitle'] ?? '') !== '')<p class="st">{{ $props['subtitle'] }}</p>@endif
      <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
      @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
    </div>
  </div>
</section>
