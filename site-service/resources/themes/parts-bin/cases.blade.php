{{-- 零件柜 · 案例：第一张大图，其余像图版目录一样排在右边，都带图号 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))))); $__n = count($__list); @endphp
<section @class(['pb-fig', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div @class(['gd', 'c' . min(5, $__n)])>
      @foreach($__list as $__i => $__it)
        @php
          $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null));
          $__m = implode('，', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== ''));
        @endphp
        <article data-rv="fade">
          <div class="k-pic pb-duo">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => '', 'k_sizes' => $__i === 0 ? '(max-width:768px) 100vw, 760px' : '(max-width:768px) 40vw, 240px', 'k_n' => $__i])@php $__lg = ($props['show_logo'] ?? false) ? $h->img($__it['logo'] ?? null) : null; @endphp @if($__lg)<img class="lg" src="{{ $__lg['src'] }}" alt="{{ $__it['client'] ?? '' }}" loading="lazy" height="28">@endif</div>
          <div class="tx"><small>图 {{ $__i + 1 }}</small><h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
          @if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif</div>
        </article>
      @endforeach
    </div>
  </div>
</section>
