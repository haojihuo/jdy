{{-- 清样 · 案例：一片片载玻片，左头磨砂处写标签，中间圆形是样品照片 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))))); @endphp
<section @class(['cs-slide', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="gd c{{ min(2, count($__list)) }}">
      @foreach($__list as $__i => $__it)
        @php
          $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null));
          $__m = array_values(array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== ''));
        @endphp
        <article class="k-zoom" data-rv="{{ $__i % 2 === 0 ? 'left' : 'right' }}">
          <div class="tx"><h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
          @if(($props['show_tag'] ?? true) && $__m)<ul>@foreach($__m as $__x)<li>{{ $__x }}</li>@endforeach</ul>@endif</div>
          <div class="gl"><div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => '', 'k_sizes' => '240px', 'k_n' => $__i])@php $__lg = ($props['show_logo'] ?? false) ? $h->img($__it['logo'] ?? null) : null; @endphp @if($__lg)<img class="lg" src="{{ $__lg['src'] }}" alt="{{ $__it['client'] ?? '' }}" loading="lazy" height="28">@endif</div></div>
        </article>
      @endforeach
    </div>
  </div>
</section>
