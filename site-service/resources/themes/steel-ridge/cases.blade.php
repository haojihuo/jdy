{{-- 钢脊 · 案例：深色底，横向滑动的大卡片（网格变体则平铺） --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6)))));
  $__hs = $section['variant'] === 'scroll';
@endphp
<section class="sr-cases s-pad">
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div @class(['hs' => $__hs]) @if($__hs) data-hs @endif>
      <div @class(['hs-track' => $__hs, 'grid' => !$__hs, 'two' => in_array(count($__list), [2, 4], true)]) @if($__hs) tabindex="0" aria-label="{{ $props['title'] ?? '案例' }}" @endif>
        @foreach($__list as $__i => $__it)
          @php
            $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null));
            $__m = implode(' / ', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== ''));
          @endphp
          <article data-rv>
            <div class="k-pic k-zoom">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => '', 'k_sizes' => '(max-width:768px) 80vw, 480px', 'k_n' => $__i])</div>
            <h3>@if($__u)<a href="{{ $__u }}" @if($h->isExternal($__u)) target="_blank" rel="noopener" @endif>{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
            @if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif
          </article>
        @endforeach
      </div>
      @if($__hs)<div class="ctl"><button class="hs-btn prev" type="button" aria-label="向左滚动">←</button><button class="hs-btn next" type="button" aria-label="向右滚动">→</button></div>@endif
    </div>
  </div>
</section>
