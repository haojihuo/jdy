{{-- 运单 · 新闻：签收记录，一行一条，分类像盖上去的戳 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))))); @endphp
<section @class(['wb-log', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div class="pp">
      @foreach($__list as $__it)
        @php $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null)); $__d = ($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null, 'm.d') : ''; $__pic = ($props['show_image'] ?? true) && $h->img($__it['image'] ?? null) !== null; @endphp
        <article @class(['pic' => $__pic]) data-rv>
          <time>{{ $__d }}</time>
          <div class="tx"><h3>@if($__u)<a href="{{ $__u }}">{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 100) }}</p>@endif</div>
          @if($__pic)<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => '', 'k_sizes' => '180px'])</div>@endif
          @if(($__it['category'] ?? '') !== '')<span class="st">{{ $__it['category'] }}</span>@endif
        </article>
      @endforeach
    </div>
  </div>
</section>
