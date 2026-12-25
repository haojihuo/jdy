{{-- 圆乎乎 · 图文：圆图旁边一个大大的对话框 --}}
@php $__full = $section['variant'] === 'full'; @endphp
<section @class(['sp-talk', 's-pad', 'v-' . $section['variant'], 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="k-pic" data-rv="zoom">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $__full ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $__full ? '(max-width:1320px) 100vw, 1240px' : '(max-width:900px) 92vw, 540px'])</div>
    <div class="tx" data-rv>
      @if(($props['title'] ?? '') !== '')<h2>{{ $props['title'] }}</h2>@endif
      @if(($props['subtitle'] ?? '') !== '')<p class="sb">{{ $props['subtitle'] }}</p>@endif
      <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
      @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'btn'])
    </div>
  </div>
</section>
