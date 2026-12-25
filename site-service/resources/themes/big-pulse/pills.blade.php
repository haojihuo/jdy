{{-- 起伏 · 案例 / 场地：长短不一的药丸照片，一行行排满 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))))); $__n = count($__list); @endphp
<section @class(['bp-pills', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="gd">
      @foreach($__list as $__i => $__it)
        @php $__m = implode('，', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== '')); $__w = in_array($__i % 5, [0, 3, 4], true) && $__i % 5 !== 4 || $__n < 3; @endphp
        <article @class(['k-zoom', 'w' => $__w]) data-rv="zoom">
          <div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_kind' => $__w ? 'wide' : 'card', 'k_alt' => '', 'k_sizes' => $__w ? '(max-width:768px) 92vw, 50vw' : '(max-width:768px) 50vw, 26vw', 'k_n' => $__i])</div>
          <h3>@include('themes::big-pulse._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
          @include('themes::big-pulse._g', ['a_it' => $__it])
          @if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif
        </article>
      @endforeach
    </div>
  </div>
</section>
