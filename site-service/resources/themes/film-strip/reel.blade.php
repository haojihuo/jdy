{{-- 胶片 · 案例：样片接成一长条，左右滑着看 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))))); @endphp
<section class="fs-reel s-pad" data-hs>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    @if(count($__list) > 2)<div class="ctl"><button class="hs-btn prev" type="button" aria-label="往前">←</button><button class="hs-btn next" type="button" aria-label="往后">→</button></div>@endif
  </div>
  <div class="hs-track" tabindex="0" aria-label="{{ $props['title'] ?? '样片' }}">
    @foreach($__list as $__i => $__it)
      @php $__m = implode('，', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== '')); $__w = $__i % 3 !== 1; @endphp
      <article @class(['k-zoom', 'w' => $__w])>
        <div class="cel"><div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_kind' => 'card', 'k_alt' => '', 'k_sizes' => $__w ? '(max-width:768px) 84vw, 780px' : '(max-width:768px) 60vw, 440px', 'k_n' => $__i])</div></div>
        <div class="tx"><h3>@include('themes::film-strip._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>@include('themes::film-strip._g', ['a_it' => $__it])@if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif</div>
      </article>
    @endforeach
  </div>
</section>
