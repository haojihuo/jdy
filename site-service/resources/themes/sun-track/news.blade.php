{{-- 日轨 · 新闻：圆形小图开头的一列消息，第一条放大 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))))); @endphp
<section @class(['st-news', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div @class(['gd', 'one' => count($__list) === 1])>
      @foreach($__list as $__i => $__it)
        @php
          $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null));
          $__m = implode('，', array_filter([($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null, 'n 月 j 日') : '', (string) ($__it['category'] ?? '')], fn ($x) => $x !== ''));
          $__pic = ($props['show_image'] ?? true) && $h->img($__it['image'] ?? null) !== null;
        @endphp
        <article class="k-zoom" data-rv>
          <div class="k-pic">@if($__pic)@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => '', 'k_sizes' => $__i === 0 ? '(max-width:768px) 92vw, 560px' : '120px'])@else<div class="k-img k-ph n{{ $__i % 4 }}" aria-hidden="true"></div>@endif</div>
          <div class="tx">
            @if($__m !== '')<small>{{ $__m }}</small>@endif
            <h3>@if($__u)<a href="{{ $__u }}">{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
            @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 90) }}</p>@endif
          </div>
        </article>
      @endforeach
    </div>
  </div>
</section>
