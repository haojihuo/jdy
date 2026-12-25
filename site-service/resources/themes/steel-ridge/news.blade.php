{{-- 钢脊 · 新闻：日期放大，一行一条 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))))); @endphp
<section @class(['sr-news', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <ul>
      @foreach($__list as $__it)
        @php
          $__u = $h->url($__it['url'] ?? ($__it['link'] ?? null));
          $__d = ($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null) : '';
        @endphp
        <li data-rv>
          @if($__d !== '')<time datetime="{{ $__d }}"><b>{{ $h->date($__it['date'], 'm.d') }}</b>{{ $h->date($__it['date'], 'Y') }}</time>@endif
          <div><h3>@if($__u)<a href="{{ $__u }}">{{ $__it['title'] ?? '' }}</a>@else{{ $__it['title'] ?? '' }}@endif</h3>
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 100) }}</p>@endif</div>
          @if(($__it['category'] ?? '') !== '')<em>{{ $__it['category'] }}</em>@endif
        </li>
      @endforeach
    </ul>
  </div>
</section>
