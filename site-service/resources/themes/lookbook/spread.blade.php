{{-- 画册 · 案例：跨页，一张通栏，再两张一宽一窄，中间不留缝 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))))); $__n = count($__list); @endphp
<section @class(['lk-spr', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">@include('themes::_kit._title', ['k_more' => $props['more'] ?? []])</div>
  <div class="gd">
    @foreach($__list as $__i => $__it)
      @php
        $__m = implode('，', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== ''));
        $__p = $__i % 5; $__w = $__p === 0 || ($__i === $__n - 1 && in_array($__p, [1, 3], true));
      @endphp
      <article @class(['k-zoom', 'w' => $__w, 'q' . $__p => !$__w])>
        <div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_kind' => $__w ? 'wide' : 'card', 'k_alt' => '', 'k_sizes' => $__w ? '100vw' : '(max-width:768px) 100vw, 58vw', 'k_n' => $__i])</div>
        <div class="tx" data-rv="fade"><h3>@include('themes::lookbook._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>@include('themes::lookbook._g', ['a_it' => $__it])@if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif</div>
      </article>
    @endforeach
  </div>
</section>
