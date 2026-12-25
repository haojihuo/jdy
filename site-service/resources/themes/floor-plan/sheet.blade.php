{{-- 户型 · 新闻：像图纸目录，一行一条，横竖都有线 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4)))));
  $__sd = (bool) ($props['show_date'] ?? true); $__si = (bool) ($props['show_image'] ?? true);
@endphp
<section @class(['fp-sheet', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="tb">
      @foreach($__list as $__it)
        <article data-rv="fade">
          <div class="c1">@if($__sd && $h->date($__it['date'] ?? null) !== '')<time datetime="{{ $h->date($__it['date']) }}">{{ $h->date($__it['date'], 'Y.m.d') }}</time>@endif @if(($__it['category'] ?? '') !== '')<em>{{ $__it['category'] }}</em>@endif</div>
          <div class="c2"><h3>@include('themes::floor-plan._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>@if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 90) }}</p>@endif</div>
          @if($__si && $h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_kind' => 'wide', 'k_alt' => '', 'k_sizes' => '(max-width:768px) 90vw, 220px'])</div>@endif
        </article>
      @endforeach
    </div>
  </div>
</section>
