{{-- 长桌 · 新闻：印成小票，一张张夹着 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4)))));
  $__sd = (bool) ($props['show_date'] ?? true);
@endphp
<section class="lt-slips s-pad">
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="gd">
      @foreach($__list as $__it)
        <article data-rv>
          <div class="pp">
            @if($__sd && $h->date($__it['date'] ?? null) !== '')<time datetime="{{ $h->date($__it['date']) }}">{{ $h->date($__it['date'], 'Y.m.d') }}</time>@endif
            @if(($props['show_image'] ?? true) && $h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => '', 'k_sizes' => '280px'])</div>@endif
            <h3>@include('themes::long-table._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
            @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 80) }}</p>@endif
            @if(($__it['category'] ?? '') !== '')<em>{{ $__it['category'] }}</em>@endif
          </div>
        </article>
      @endforeach
    </div>
  </div>
</section>
