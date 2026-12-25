{{-- 画册 · 图文：图占一侧，字压在另一侧的底边，中间空着 --}}
@php $__full = $section['variant'] === 'full'; @endphp
<section @class(['lk-let', 's-pad', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="tx">
      @if(($props['title'] ?? '') !== '')<h2 data-rv>{{ $props['title'] }}</h2>@endif
      <div class="bd" data-rv>
        @if(($props['subtitle'] ?? '') !== '')<p class="sb">{{ $props['subtitle'] }}</p>@endif
        <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
        @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
      </div>
    </div>
    <div class="k-pic" data-rv="img">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $__full ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $__full ? '100vw' : '(max-width:900px) 100vw, 52vw', 'k_n' => 1])</div>
  </div>
</section>
