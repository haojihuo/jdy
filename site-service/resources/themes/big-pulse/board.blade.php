{{-- 起伏 · 新闻：一条一颗长药丸，经过时填色 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4)))));
  $__sd = (bool) ($props['show_date'] ?? true); $__si = (bool) ($props['show_image'] ?? true);
@endphp
<section @class(['bp-board', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    @foreach($__list as $__it)
      <article data-rv>
        @if($__sd && $h->date($__it['date'] ?? null) !== '')<time datetime="{{ $h->date($__it['date']) }}">{{ $h->date($__it['date'], 'm.d') }}</time>@endif
        <div class="tx"><h3>@include('themes::big-pulse._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>@if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 60) }}</p>@endif</div>
        @if(($__it['category'] ?? '') !== '')<em>{{ $__it['category'] }}</em>@endif
        @if($__si && $h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_kind' => 'wide', 'k_alt' => '', 'k_sizes' => '200px'])</div>@endif
      </article>
    @endforeach
  </div>
</section>
