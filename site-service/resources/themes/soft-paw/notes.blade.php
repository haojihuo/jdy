{{-- 圆乎乎 · 新闻：彩色圆角纸片，头一张最大 --}}
@php
  $__list = array_values(array_slice(is_array($items ?? null) ? $items : ($props['items'] ?? []), 0, max(1, min(20, (int) ($props['limit'] ?? 4)))));
  $__sd = (bool) ($props['show_date'] ?? true); $__si = (bool) ($props['show_image'] ?? true); $__n = count($__list);
@endphp
<section @class(['sp-notes', 's-pad', 's-alt' => ($props['background'] ?? '') === 'alt'])>
  <div class="wrap">
    @include('themes::_kit._title', ['k_more' => $props['more'] ?? []])
    <div @class(['gd', 'few' => $__n < 4, 'one' => $__n === 1])>
      @foreach($__list as $__i => $__it)
        <article class="t{{ $__i % 4 }}" data-rv>
          @if($__si && $h->img($__it['image'] ?? null))<div class="k-pic">@include('themes::_kit._img', ['k_src' => $__it['image'], 'k_alt' => '', 'k_kind' => 'wide', 'k_sizes' => '(max-width:768px) 92vw, 600px'])</div>@endif
          <p class="mt">@if($__sd && $h->date($__it['date'] ?? null) !== '')<time datetime="{{ $h->date($__it['date']) }}">{{ $h->date($__it['date'], 'n 月 j 日') }}</time>@endif @if(($__it['category'] ?? '') !== '')<em>{{ $__it['category'] }}</em>@endif</p>
          <h3>@include('themes::soft-paw._a', ['a_it' => $__it, 'a_k' => 'title'])</h3>
          @if(($props['show_summary'] ?? true) && ($__it['summary'] ?? '') !== '')<p>{{ $h->text($__it['summary'], 80) }}</p>@endif
        </article>
      @endforeach
    </div>
  </div>
</section>
