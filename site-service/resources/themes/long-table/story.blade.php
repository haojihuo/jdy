{{-- 长桌 · 图文：大图占一边，短标题竖着写在图边上 --}}
@php $__t = (string) ($props['title'] ?? ''); $__full = $section['variant'] === 'full'; $__vert = !$__full && $__t !== '' && mb_strlen($__t) <= 12 && preg_match('/[A-Za-z0-9]{2,}/', $__t) !== 1; @endphp
<section @class(['lt-story', 's-pad', 'v-' . $section['variant'], 'vert' => $__vert, 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="k-pic" data-rv="img">@include('themes::_kit._img', ['k_src' => $props['image'] ?? null, 'k_kind' => $__full ? 'wide' : 'card', 'k_alt' => $props['image_alt'] ?? '', 'k_sizes' => $__full ? '(max-width:1360px) 100vw, 1280px' : '(max-width:900px) 100vw, 640px'])</div>
    @if($__t !== '')<h2 data-rv="fade">{{ $__t }}</h2>@endif
    <div class="tx" data-rv>
      @if(($props['subtitle'] ?? '') !== '')<p class="sb">{{ $props['subtitle'] }}</p>@endif
      <div class="rich">{!! $h->rich($props['body'] ?? '') !!}</div>
      @include('themes::_kit._btn', ['k_btn' => $props['button'] ?? [], 'k_cls' => 'k-link'])
    </div>
  </div>
</section>
