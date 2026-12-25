{{-- 元素 · 新闻：日期是一枚色格，两列往下排 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))))); @endphp
<section @class(['el-news', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div @class(['gd', 'one' => count($__list) === 1])>
      @foreach($__list as $__i => $__it)
        @php $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); $__sd = ($props['show_date'] ?? true) && ($__it['date'] ?? '') !== ''; $__pic = ($props['show_image'] ?? true) && $h->img($__it['image'] ?? null) !== null; @endphp
        <article class="m{{ $__i % 6 }}" data-rv>
          <div class="dt">@if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => '', 'k_sizes' => '160px'])</div>@endif @if($__sd)<time><small>{{ $h->date($__it['date'], 'n 月') }}</small>{{ $h->date($__it['date'], 'd') }}</time>@endif</div>
          <div class="tx"><h3>@if($__u)<a href="{{ $__u }}">{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 90) }}</p>@endif
          @if(($__it['category'] ?? '') !== '')<small>{{ $__it['category'] }}</small>@endif</div>
        </article>
      @endforeach
    </div>
  </div>
</section>
