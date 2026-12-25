{{-- 田野志 · 新闻：第一条带大图，其余只有标题 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4)))));
  $__sd = (bool) ($props['show_date'] ?? true);
@endphp
<section @class(['fj-news', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="gd">
      @foreach($__list as $__i => $__it)
        @php $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); @endphp
        <article @class(['k-zoom', 'top' => $__i === 0]) data-rv>
          @if($__i === 0 && ($props['show_image'] ?? true))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_kind' => 'wide', 'k_alt' => '', 'k_sizes' => '(max-width:768px) 100vw, 640px'])</div>@endif
          @if($__sd && $h->date($__it['date'] ?? null) !== '')<time datetime="{{ $h->date($__it['date']) }}">{{ $h->date($__it['date'], 'Y 年 n 月 j 日') }}</time>@endif
          <h3>@if($__u)<a href="{{ $__u }}">{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 90) }}</p>@endif
        </article>
      @endforeach
    </div>
  </div>
</section>
