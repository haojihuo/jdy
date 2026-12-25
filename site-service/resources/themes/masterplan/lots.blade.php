{{-- 总图 · 案例：像地块图，大小不一拼成一整片，中间只留窄缝 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6)))));
  $__hs = $section['variant'] === 'scroll'; $__c = count($__list);
@endphp
<section @class(['mp-lots', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div @class(['hs' => $__hs]) @if($__hs) data-hs @endif>
    <div @class(['hs-track' => $__hs, 'grid' => !$__hs, 'r' . ($__c % 5) => !$__hs]) @if($__hs) tabindex="0" aria-label="{{ $props['title'] ?? '' }}" @endif>
      @foreach($__list as $__i => $__it)
        <article data-rv="fade">
          <div class="k-pic k-zoom">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => '', 'k_sizes' => '(max-width:768px) 100vw, 800px', 'k_n' => $__i])</div>
          <div class="cp">@include('themes::masterplan._l', ['l_it' => $__it])<h3>@include('themes::masterplan._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
          @php $__m = implode('　', array_filter([(string) ($__it['client'] ?? ''), ($props['show_tag'] ?? true) ? (string) ($__it['tag'] ?? '') : '', (string) ($__it['year'] ?? '')], fn ($x) => $x !== '')); @endphp
          @if($__m !== '')<p>{{ $__m }}</p>@endif</div>
        </article>
      @endforeach
    </div>
    @if($__hs)<button class="hs-btn prev" type="button" aria-label="向左滚动">←</button><button class="hs-btn next" type="button" aria-label="向右滚动">→</button>@endif
    </div>
  </div>
</section>
