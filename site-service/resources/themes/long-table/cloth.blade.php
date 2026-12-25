{{-- 长桌 · 案例：照片和文字一格隔一格，像格子桌布 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6))))); $__n = count($__list); @endphp
<section @class(['lt-cloth', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">@include('themes::_kit._title', ['k_more' => $props['more'] ?? []])</div>
  <div @class(['gd', 'one' => $__n === 1])>
    @foreach($__list as $__i => $__it)
      @php $__m = implode('，', array_filter([(string) ($__it['client'] ?? ''), (string) ($__it['tag'] ?? ''), (string) ($__it['year'] ?? '')], fn ($x) => $x !== '')); $__pic = ['k_src' => $__it['image'] ?? null, 'k_alt' => '', 'k_sizes' => '(max-width:900px) 50vw, 25vw', 'k_n' => $__i]; @endphp
      <article @class(['k-zoom', 'f' => $__i % 4 > 1, 'fm' => $__i % 2 === 1])>
        <div class="k-pic">@include('themes::_kit._img', $__pic)</div>
        <div class="tx"><h3 @class(['s' => mb_strlen((string) ($__it['title'] ?? '')) > 24])>@include('themes::long-table._a', ['a_it' => $__it, 'a_k' => 'title'])</h3><div>@include('themes::long-table._g', ['a_it' => $__it])@if(($props['show_tag'] ?? true) && $__m !== '')<p>{{ $__m }}</p>@endif</div></div>
      </article>
    @endforeach
  </div>
</section>
