{{-- 准绳 · 新闻：标题在左不动，右边一条条往下排 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))))); @endphp
<section @class(['pl-news', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    <div class="l">@include('themes::_kit._title', ['k_more' => $props['more'] ?? []])</div>
    <div class="r">
      @foreach($__list as $__it)
        @php
          $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null));
          $__m = implode('，', array_filter([(string) ($__it['category'] ?? ''), ($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null, 'Y 年 n 月 j 日') : ''], fn ($x) => $x !== ''));
          $__pic = ($props['show_image'] ?? true) && $h->img($__it['image'] ?? null) !== null;
        @endphp
        <article @class(['pic' => $__pic, 'k-zoom']) data-rv>
          <div>
            @if($__m !== '')<small>{{ $__m }}</small>@endif
            <h3>@if($__u)<a href="{{ $__u }}">{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
            @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 100) }}</p>@endif
          </div>
          @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => '', 'k_sizes' => '(max-width:768px) 40vw, 220px'])</div>@endif
        </article>
      @endforeach
    </div>
  </div>
</section>
