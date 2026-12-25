{{-- 进站 · 图文：深色底，照片斜切贴边，标题压进照片 --}}
<section @class(['ps-pit', 'v-' . $section['variant']])>
  <div class="k-pic" data-rv="{{ $section['variant'] === 'right' ? 'right' : 'left' }}">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => 'wide', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $section['variant'] === 'full' ? '100vw' : '(max-width:900px) 100vw, 1200px'])</div>
  <div class="wrap"><div class="tx" data-rv>
    @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
    @if(($props['subtitle'] ?? '') !== '')<p class="sb">{{ $props['subtitle'] }}</p>@endif
    <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
    @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
  </div></div>
</section>
