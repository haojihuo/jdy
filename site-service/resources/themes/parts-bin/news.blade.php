{{-- 零件柜 · 新闻：挂在抽屉上的纸标签，剪角、打孔 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 3))))); @endphp
<section @class(['pb-tags', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="gd c{{ min(3, count($__list)) }}">
      @foreach($__list as $__it)
        @php
          $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); $__d = ($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null, 'Y.m.d') : '';
          $__pic = ($props['show_image'] ?? true) && $h->img($__it['image'] ?? null) !== null;
        @endphp
        <article data-rv>
          <p class="mt">@if($__d !== '')<time>{{ $__d }}</time>@endif @if(($__it['category'] ?? '') !== '')<span>{{ $__it['category'] }}</span>@endif</p>
          <h3>@if($__u)<a href="{{ $__u }}">{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 100) }}</p>@endif
          @if($__pic)<div class="k-pic pb-duo">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => '', 'k_sizes' => '(max-width:768px) 88vw, 380px'])</div>@endif
        </article>
      @endforeach
    </div>
  </div>
</section>
