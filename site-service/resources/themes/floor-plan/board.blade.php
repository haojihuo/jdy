{{-- 户型 · 图文：图后面垫一块木色板，四角有裁切线 --}}
@php $__full = $section['variant'] === 'full'; @endphp
<section @class(['fp-board', 's-pad', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="fr" data-rv="{{ $section['variant'] === 'right' ? 'right' : 'left' }}"><div class="k-pic">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $__full ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $__full ? '(max-width:1400px) 100vw, 1320px' : '(max-width:900px) 100vw, 46vw'])</div></div>
    <div class="tx">
      @if(($props['title'] ?? '') !== '')<h2 data-rv>{{ $props['title'] }}</h2>@endif
      <div data-rv>
        @if(($props['subtitle'] ?? '') !== '')<p class="sb">{{ $props['subtitle'] }}</p>@endif
        <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
        @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
      </div>
    </div>
  </div>
</section>
