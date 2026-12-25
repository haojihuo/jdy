{{-- 准绳 · 案例：照片高低不一，站在同一条地平线上 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))))); @endphp
<section @class(['pl-sky', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="st c{{ min(4, max(1, count($__list) % 3 === 0 && count($__list) !== 12 ? 3 : count($__list))) }}">
      @foreach($__list as $__i => $__it)
        @php
          $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null));
          $__m = implode('，', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== ''));
        @endphp
        <article class="k-zoom">
          <div class="bx"><div class="k-pic" data-rv="img">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => '', 'k_sizes' => '(max-width:768px) 100vw, 380px', 'k_n' => $__i])@php $__lg = ($props['show_logo'] ?? false) ? $h->img($__it['logo'] ?? null) : null; @endphp @if($__lg)<img class="lg" src="{{ $__lg['src'] }}" alt="{{ $__it['client'] ?? '' }}" loading="lazy" height="28">@endif</div></div>
          <div class="tx"><h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
          @if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif</div>
        </article>
      @endforeach
    </div>
  </div>
</section>
