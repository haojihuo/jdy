{{-- 清样 · 新闻：报刊式竖栏，栏间一根细线 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))))); $__n = count($__list); @endphp
<section @class(['cs-news', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="gd c{{ $__n <= 4 ? $__n : ($__n % 3 === 0 ? 3 : 4) }}">
      @foreach($__list as $__it)
        @php $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); $__d = ($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null, 'Y 年 n 月 j 日') : ''; $__pic = ($props['show_image'] ?? true) && $h->img($__it['image'] ?? null) !== null; @endphp
        <article class="k-zoom" data-rv="fade">
          @if($__d !== '')<time>{{ $__d }}</time>@endif
          <h3>@if($__u)<a href="{{ $__u }}">{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
          @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => '', 'k_sizes' => '(max-width:768px) 92vw, 300px'])</div>@endif
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 100) }}</p>@endif
          @if(($__it['category'] ?? '') !== '')<small>{{ $__it['category'] }}</small>@endif
        </article>
      @endforeach
    </div>
  </div>
</section>
