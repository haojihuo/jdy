{{-- 公示 · 活动照片：一张大的带几张小的，字都在图下面 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6)))));
  $__hs = $section['variant'] === 'scroll'; $__c = count($__list);
@endphp
<section @class(['nb-photos', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div @class(['hs' => $__hs]) @if($__hs) data-hs @endif>
    <div @class(['hs-track' => $__hs, 'grid' => !$__hs, 'r' . (($__c + 1) % 4) => !$__hs, 'n' . min($__c, 4) => !$__hs]) @if($__hs) tabindex="0" aria-label="{{ $props['title'] ?? '' }}" @endif>
      @foreach($__list as $__i => $__it)
        <article>
          <div class="k-pic k-zoom">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => '', 'k_sizes' => $__i ? '(max-width:768px) 100vw, 320px' : '(max-width:768px) 100vw, 660px', 'k_n' => $__i])</div>
          @include('themes::notice-board._l', ['l_it' => $__it])
          <h3>@include('themes::notice-board._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
          @php $__m = implode('　', array_filter([(string) ($__it['client'] ?? ''), ($props['show_tag'] ?? true) ? (string) ($__it['tag'] ?? '') : '', (string) ($__it['year'] ?? '')], fn ($x) => $x !== '')); @endphp
          @if($__m !== '')<p>{{ $__m }}</p>@endif
        </article>
      @endforeach
    </div>
    @if($__hs)<button class="hs-btn prev" type="button" aria-label="向左滚动">←</button><button class="hs-btn next" type="button" aria-label="向右滚动">→</button>@endif
    </div>
  </div>
</section>
