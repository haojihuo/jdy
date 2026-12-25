{{-- 进站 · 新闻：斜顶照片加红色日期签 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 3))))); $__n = count($__list); @endphp
<section @class(['ps-news', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="gd c{{ $__n < 3 ? $__n : ($__n % 3 === 1 ? 2 : 3) }}">
      @foreach($__list as $__it)
        @php $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); $__d = ($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null, 'm/d') : ''; $__pic = ($props['show_image'] ?? true) && $h->img($__it['image'] ?? null) !== null; @endphp
        <article @class(['k-zoom', 'pic' => $__pic]) data-rv>
          @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => '', 'k_kind' => 'wide', 'k_sizes' => '(max-width:768px) 100vw, 640px'])</div>@endif
          <p class="mt">@if($__d !== '')<time>{{ $__d }}</time>@endif @if(($__it['category'] ?? '') !== '')<span>{{ $__it['category'] }}</span>@endif</p>
          <h3>@if($__u)<a href="{{ $__u }}">{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 100) }}</p>@endif
        </article>
      @endforeach
    </div>
  </div>
</section>
