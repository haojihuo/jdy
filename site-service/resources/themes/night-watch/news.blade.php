{{-- 守夜 · 新闻：三列卡片 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))))); @endphp
@php $__any = ($props['show_image'] ?? true) && array_filter($__list, fn ($x) => $h->img($x['image'] ?? null) !== null) !== []; @endphp
<section @class(['nw-news', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="gd">
      @foreach($__list as $__i => $__it)
        @php
          $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null));
          $__d = ($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null) : '';
        @endphp
        <article class="k-zoom" data-rv>
          @if($__any)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'] ?? null, 'k_n' => $__i, 'k_alt' => '', 'k_sizes' => '(max-width:768px) 100vw, 400px'])</div>@endif
          <h3>@if($__u)<a href="{{ $__u }}">{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 70) }}</p>@endif
          @if($__d !== '')<time datetime="{{ $__d }}">{{ $__d }}</time>@endif
        </article>
      @endforeach
    </div>
  </div>
</section>
