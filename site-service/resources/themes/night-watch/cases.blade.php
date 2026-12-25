{{-- 守夜 · 案例：图上叠字，悬停展开 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))))); @endphp
<section @class(['nw-cases', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div @class(['gd', 'few' => count($__list) <= 4])>
      @foreach($__list as $__i => $__it)
        @php
          $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null));
          $__m = implode(' · ', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== ''));
        @endphp
        <article class="k-pic k-zoom" data-rv>
          @include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => '', 'k_sizes' => '(max-width:768px) 100vw, 580px', 'k_n' => $__i])
          <div class="tx"><h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>@if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif</div>
        </article>
      @endforeach
    </div>
  </div>
</section>
