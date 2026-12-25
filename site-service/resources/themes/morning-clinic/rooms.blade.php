{{-- 晨诊 · 环境：一大几小的圆角照片 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6)))));
  $__hs = $section['variant'] === 'scroll';
@endphp
<section @class(['mc-rooms', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div @class(['hs' => $__hs]) @if($__hs) data-hs @endif>
    <div @class(['hs-track' => $__hs, 'grid' => !$__hs, 'c' . min(5, count($__list)) => !$__hs])  @if($__hs) tabindex="0" aria-label="{{ $props['title'] ?? '' }}" @endif>
      @foreach($__list as $__i => $__it)
        <article data-rv>
          <div class="k-pic k-zoom">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => '', 'k_sizes' => '(max-width:768px) 100vw, 640px', 'k_n' => $__i])</div>
          <div class="cp">@include('themes::morning-clinic._l', ['l_it' => $__it])<h3>@include('themes::morning-clinic._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
          @php $__m = implode(' · ', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== '')); @endphp
          @if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif</div>
        </article>
      @endforeach
    </div>
    @if($__hs)<button class="hs-btn prev" type="button" aria-label="向左滚动">←</button><button class="hs-btn next" type="button" aria-label="向右滚动">→</button>@endif
    </div>
  </div>
</section>
