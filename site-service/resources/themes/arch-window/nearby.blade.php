{{-- 窗景 · 案例 / 周边：一排高矮不齐的照片，左右滑 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))))); @endphp
<section @class(['aw-near', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap" data-hs>
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="hs-track" tabindex="0" aria-label="{{ $props['title'] ?? '照片' }}">
      @foreach($__list as $__i => $__it)
        @php $__m = implode('，', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== '')); $__w = $__i % 3 === 0; @endphp
        <article @class(['k-zoom', 'w' => $__w])>
          <div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_kind' => $__w ? 'wide' : 'card', 'k_alt' => '', 'k_sizes' => $__w ? '(max-width:768px) 80vw, 680px' : '(max-width:768px) 62vw, 400px', 'k_n' => $__i])</div>
          <h3>@include('themes::arch-window._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
          @include('themes::arch-window._g', ['a_it' => $__it])
          @if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif
        </article>
      @endforeach
    </div>
    @if(count($__list) > 2)<div class="ctl"><button class="hs-btn prev" type="button" aria-label="往前">←</button><button class="hs-btn next" type="button" aria-label="往后">→</button></div>@endif
  </div>
</section>
