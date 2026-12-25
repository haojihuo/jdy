{{-- 账页 · 案例：一行一笔的明细，年份、事项、客户、类别、图 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(24, (int) ($props['limit'] ?? 6)))));
  $__hs = $section['variant'] === 'scroll';
@endphp
<section @class(['lg-ent', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div @class(['hs' => $__hs]) @if($__hs) data-hs @endif>
    <div @class(['hs-track' => $__hs, 'rows' => !$__hs]) @if($__hs) tabindex="0" aria-label="{{ $props['title'] ?? '' }}" @endif>
      @foreach($__list as $__i => $__it)
        <article data-rv="fade">
          <time>{{ $__it['year'] ?? '' }}</time>
          <div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_alt' => '', 'k_sizes' => '(max-width:768px) 100vw, 260px', 'k_n' => $__i])</div>
          <h3>@include('themes::ledger._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
          <p>@include('themes::ledger._l', ['l_it' => $__it]){{ $__it['client'] ?? '' }}</p>
          <em>@if($props['show_tag'] ?? true){{ $__it['tag'] ?? '' }}@endif</em>
        </article>
      @endforeach
    </div>
    @if($__hs)<button class="hs-btn prev" type="button" aria-label="向左滚动">←</button><button class="hs-btn next" type="button" aria-label="向右滚动">→</button>@endif
    </div>
  </div>
</section>
