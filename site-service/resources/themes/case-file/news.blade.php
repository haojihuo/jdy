{{-- 卷宗 · 文章：报纸分栏，栏间一条细线 --}}
@php $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4))))); @endphp
<section @class(['cf-news', 'cf-wide', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <ul class="n{{ count($__list) % 3 === 0 ? 3 : (count($__list) === 1 ? 1 : 2) }}">
      @foreach($__list as $__it)
        @php $__d = ($props['show_date'] ?? true) ? $h->date($__it['date'] ?? null) : ''; @endphp
        <li data-rv="fade">
          @if(($props['show_image'] ?? true) && $h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_sizes' => '(max-width:768px) 100vw, 400px'])</div>@endif
          <p class="mt">@if(($__it['category'] ?? '') !== '')<b>{{ $__it['category'] }}</b>@endif @if($__d !== '')<time datetime="{{ $__d }}">{{ $h->date($__it['date'], 'Y 年 n 月 j 日') }}</time>@endif</p>
          <h3>@include('themes::case-file._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 160) }}</p>@endif
        </li>
      @endforeach
    </ul>
  </div>
</section>
